<?php

namespace App\Services;

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Services\Pollinations\PollinationsClient;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class RagService
{
    /**
     * Nombre de passages utilisés pour une question ciblée.
     */
    private const TARGETED_TOP_K = 8;

    /**
     * Nombre maximum de passages utilisés pour une question complexe.
     */
    private const COMPLEX_TOP_K = 8;

    /**
     * Nombre maximum de chunks utilisés pour une analyse globale.
     *
     * Le document actuel possède environ 38 chunks réellement textuels.
     * Cette limite permet donc de couvrir pratiquement tout son contenu.
     */
    private const GLOBAL_MAX_CHUNKS = 40;

    /**
     * Seuil minimal de similarité hybride.
     */
    private const MIN_SIMILARITY = 0.25;

    /**
     * Nombre maximum de caractères utilisé pour un contexte.
     *
     * Cette limite évite d'envoyer un contexte excessivement grand
     * à Gemini si un document devient beaucoup plus volumineux.
     */
    private const MAX_CONTEXT_CHARS = 50000;

    /**
     * Phrase exacte utilisée quand l'information n'est pas dans le document.
     */
    public const NOT_FOUND = "Je ne trouve pas cette information dans le document consulté.";

    /**
     * Phrase exacte utilisée quand la question n'a aucun rapport avec le document en lecture :
     * l'assistant de lecture ne répond qu'au sujet de ce document.
     */
    public const OUT_OF_DOCUMENT = "Je ne sais pas : je suis l'assistant de lecture de ce document et je réponds uniquement aux questions sur son contenu.";

    /**
     * Page actuellement consultée par l'utilisateur (contexte facultatif).
     */
    private ?int $focusPage = null;

    /**
     * Vrai si le calcul d'embedding de la question a échoué (panne réseau
     * ou API) : "aucun passage trouvé" ne doit alors pas être présenté
     * comme "absent du document".
     */
    private bool $embeddingFailed = false;

    public function __construct(
        private readonly GeminiClient $gemini,
        private readonly PollinationsClient $pollinations,
    ) {
    }

    /**
     * Point d'entrée principal du RAG (réponse complète, sans flux).
     *
     * $options : history (tours précédents question/answer),
     *            current_page (page ouverte dans le lecteur).
     */
    public function answer(
        Document $document,
        string $question,
        array $options = []
    ): array {
        return $this->run($document, $question, $options, null);
    }

    /**
     * Même chose, mais $onDelta reçoit la réponse au fil de sa génération.
     */
    public function stream(
        Document $document,
        string $question,
        array $options,
        callable $onDelta
    ): array {
        return $this->run($document, $question, $options, $onDelta);
    }

    private function run(
        Document $document,
        string $question,
        array $options,
        ?callable $onDelta
    ): array {
        // Échéance commune (calcul d'embedding compris), sous la limite PHP de 180 s.
        $deadline = microtime(true) + 150;

        $plan = $this->prepare($document, $question, $options);

        if (isset($plan['final'])) {
            return $plan['final'];
        }

        if (isset($plan['image'])) {
            return $this->generateImageAnswer($plan['image']);
        }

        $generate = $plan['generate'];

        /*
         * En flux, on n'affiche jamais une page qui n'existe pas dans le
         * contexte : les citations sont validées au fil de l'eau et toute
         * citation encore incomplète est retenue jusqu'au fragment suivant.
         * La réponse finale (finalize) reste la référence.
         */
        $raw = '';
        $emitted = '';
        $safeDelta = $onDelta
            ? function (string $delta) use (&$raw, &$emitted, $onDelta, $generate) {
                $raw .= $delta;

                [$clean] = $this->sanitizeCitations(
                    $this->withoutOpenCitation($raw),
                    $generate['allowed_pages']
                );

                if (
                    strlen($clean) > strlen($emitted)
                    && str_starts_with($clean, $emitted)
                ) {
                    $onDelta(substr($clean, strlen($emitted)));
                    $emitted = $clean;
                }
            }
            : null;

        // thinking_level : abaisse la réflexion des modèles Flash complets, qui « réfléchissent »
        // longuement par défaut. Les modèles « lite », eux, ne réfléchissent pas d'eux-mêmes : leur
        // imposer « low » l'active et double le délai avant le premier mot (≈ 4 s au lieu de ≈ 1,8 s
        // mesurés). On ne l'envoie donc qu'aux modèles non lite.
        $model = $generate['model'] ?: config('services.gemini.model');
        $options = [
            'temperature' => 0.2,
            'model' => $generate['model'],
            'timeout' => $generate['timeout'],
            'thinking_level' => str_contains(strtolower((string) $model), 'lite') ? null : config('services.gemini.thinking_level'),
            'deadline' => $deadline,
        ];

        try {
            $result = $onDelta
                ? $this->gemini->streamContents($generate['contents'], $safeDelta, $options)
                : $this->gemini->generateContents($generate['contents'], $options);
        } catch (\Throwable $e) {
            report($e);

            if ($e instanceof GeminiException && $e->blocked()) {
                return $this->errorResult(
                    $e,
                    "Je ne peux pas générer un résumé complet de ce document : Gemini a bloqué la réponse "
                    . "(contenu potentiellement protégé ou sensible). Essaie de demander un résumé par "
                    . "section, ou pose une question plus précise sur une partie du document.",
                    false
                );
            }

            return $this->errorResult(
                $e,
                "Le service IA est momentanément indisponible. Réessaie dans un instant."
            );
        }

        $text = trim($result['text']);

        if ($text === '') {
            report(new \RuntimeException(
                'Réponse Gemini vide sans blocage détecté (modèle '
                . ($result['model'] ?? '?') . ', finishReason='
                . ($result['finish_reason'] ?? 'null') . ')'
            ));

            return $this->errorResult(
                null,
                "Je n'ai pas pu générer une réponse à partir des passages trouvés."
            );
        }

        return $this->finalize($generate, $text, $result['model']);
    }

    /**
     * Prépare la réponse : sélectionne le contexte et décide s'il faut
     * appeler Gemini (clé 'generate'), générer une image (clé 'image') ou
     * répondre directement (clé 'final').
     */
    public function prepare(
        Document $document,
        string $question,
        array $options = []
    ): array {
        $question = trim($question);

        $page = (int) ($options['current_page'] ?? 0);
        $this->focusPage = $page > 0 ? $page : null;
        $this->embeddingFailed = false;

        $history = $this->cleanHistory($options['history'] ?? []);

        if ($question === '') {
            return ['final' => [
                'answer' => 'Veuillez poser une question sur ce document.',
                'sources' => [],
            ]];
        }

        // Simple salutation ou remerciement : réponse immédiate, sans appel à Gemini.
        if ($smallTalk = $this->smallTalkKind($question)) {
            $offer = "Posez-moi une question sur son contenu : un résumé, une définition, une page, une formule, un passage à expliquer…";

            return ['final' => [
                'answer' => match ($smallTalk) {
                    'merci' => "Avec plaisir ! Je reste disponible pour toute autre question sur « {$document->title} ».",
                    'au_revoir' => "Au revoir, et bonne lecture de « {$document->title} » !",
                    default => "Bonjour ! Je suis l'assistant de lecture du document « {$document->title} ». {$offer}",
                },
                'sources' => [],
            ]];
        }

        // « Qui est l'auteur de ce livre ? », « En quelle année est-il paru ? » : réponse directe depuis
        // la fiche enregistrée, sans appel à Gemini. Si la fiche ne renseigne pas l'information, on
        // continue : Gemini la cherchera dans le texte (page de titre…), fiche comprise dans le prompt.
        if ($metadata = $this->metadataAnswer($document, $question)) {
            return ['final' => $metadata];
        }

        /*
         * ---------------------------------------------------------
         * 1. CHARGEMENT DES CHUNKS
         * ---------------------------------------------------------
         *
         * Tous les chunks du document sont chargés une seule fois.
         *
         * Pour le document actuel, le volume est très faible.
         */
        $chunks = $document->chunks()
            ->whereNotNull('content')
            ->orderBy('page_number')
            ->orderBy('chunk_index')
            ->get();

        $this->repairMissingEmbeddings($document, $chunks);

        /*
         * Demande explicite de génération d'image : fonction distincte
         * de l'analyse d'une image du document.
         */
        if ($this->isImageRequest($question)) {
            // Contexte extrait du document pour le secours Pollinations : passages pertinents
            // + dernière réponse de Gemini de l'historique (ex. "Convertis en schéma" ← ce résumé).
            $relevantContext = '';
            try {
                $usable = $chunks->filter(fn (DocumentChunk $chunk) => $this->isMeaningfulChunk($chunk))->values();
                if ($usable->isNotEmpty()) {
                    $relevantContext = Str::limit(
                        $this->buildContext($this->retrieveRelevantChunks(
                            $usable,
                            $this->contextualQuery($question, $history),
                            3
                        )),
                        1500,
                        '…'
                    );
                }
            } catch (\Throwable $e) {
                report($e);
            }

            $lastAnswer = '';
            if (!empty($history)) {
                $lastAnswer = (string) ($history[array_key_last($history)]['answer'] ?? '');
            }

            return ['image' => [
                'question' => $question,
                'prompt' => $this->imagePrompt($document, $question, $relevantContext),
                // Secours Pollinations : contexte réel du document + question + réponse précédente.
                'fallback' => [
                    'title' => (string) $document->title,
                    'question' => $question,
                    'document_context' => $relevantContext,
                    'previous_answer' => Str::limit($lastAnswer, 1500, '…'),
                ],
            ]];
        }

        if ($chunks->isEmpty()) {
            return ['final' => [
                'answer' =>
                    "Le contenu de ce document n'est pas encore indexé pour l'assistant IA.",
                'sources' => [],
            ]];
        }

        /*
         * ---------------------------------------------------------
         * 2. QUESTION SUR UNE PAGE PRÉCISE
         * ---------------------------------------------------------
         */
        $lastPage = (int) $chunks->max('page_number');
        $pageNumber = $this->extractPageNumber($question)
            // « la dernière page »
            ?? ($this->isLastPageReference($question) && $lastPage > 0 ? $lastPage : null)
            // « Quel est le contenu de cette page ? » : la page ouverte dans le lecteur.
            ?? ($this->focusPage !== null && $this->isCurrentPageReference($question) ? $this->focusPage : null);

        if ($pageNumber !== null) {
            $pageChunks = $chunks
                ->filter(
                    fn (DocumentChunk $chunk) =>
                        (int) $chunk->page_number === $pageNumber
                )
                ->sortBy('chunk_index')
                ->values();

            if ($pageNumber < 1 || ($pageChunks->isEmpty() && $pageNumber > $lastPage)) {
                return ['final' => [
                    'answer' => "La page {$pageNumber} n'existe pas dans ce document : le texte indexé va de la page 1 à la page {$lastPage}.",
                    'sources' => [],
                ]];
            }

            if ($pageChunks->isEmpty()) {
                return ['final' => [
                    'answer' =>
                        "Je n'ai trouvé aucun texte indexé correspondant à la page {$pageNumber} de ce document. "
                        . "Cette page peut être vide, composée uniquement d'une image ou ne pas avoir pu être extraite du PDF.",
                    'sources' => [],
                ]];
            }

            /*
             * Si la page ne contient qu'un numéro, il n'y a pas
             * réellement de contenu textuel exploitable.
             */
            $meaningfulPageChunks = $pageChunks
                ->filter(
                    fn (DocumentChunk $chunk) =>
                        $this->isMeaningfulChunk($chunk)
                )
                ->values();

            if ($meaningfulPageChunks->isEmpty()) {
                /*
                 * Page sans texte exploitable : si la question porte sur un
                 * élément visuel, on laisse le modèle regarder le PDF.
                 */
                if ($this->isVisualQuestion($question)) {
                    return $this->planGeneration(
                        $document,
                        $question,
                        $pageChunks,
                        'page',
                        $history,
                        $pageNumber,
                        true
                    );
                }

                return ['final' => [
                    'answer' =>
                        "La page {$pageNumber} est bien présente dans le document, "
                        . "mais aucun texte exploitable n'a été extrait de cette page. "
                        . "Elle peut contenir principalement une image, une formule ou un tableau.",
                    'sources' => $this->sourcesFor($pageChunks),
                ]];
            }

            /*
             * Demande de contenu brut.
             *
             * Gemini n'est pas appelé inutilement.
             */
            if (
                $this->isContentRequest($question)
                && !$this->isVisualQuestion($question)
            ) {
                return ['final' => [
                    'answer' =>
                        "### Contenu disponible — page {$pageNumber}\n\n"
                        . $this->mergeChunks($meaningfulPageChunks),
                    'sources' => $this->sourcesFor($meaningfulPageChunks),
                ]];
            }

            /*
             * Question concernant uniquement cette page.
             */
            return $this->planGeneration(
                $document,
                $question,
                $meaningfulPageChunks,
                'page',
                $history,
                $pageNumber,
                $this->isVisualQuestion($question)
            );
        }

        /*
         * ---------------------------------------------------------
         * 3. CLASSIFICATION DE LA QUESTION
         * ---------------------------------------------------------
         */
        $questionType = $this->classifyQuestion($question);

        /*
         * ---------------------------------------------------------
         * 4. SÉLECTION DU CONTEXTE
         * ---------------------------------------------------------
         */
        if ($questionType === 'global') {
            /*
             * Une question globale doit couvrir l'ensemble
             * du texte disponible.
             */
            $relevant = $this->selectGlobalContext($chunks);
        } else {
            /*
             * Question ciblée ou complexe.
             */
            $topK = $questionType === 'complex'
                ? self::COMPLEX_TOP_K
                : self::TARGETED_TOP_K;

            $relevant = $this->retrieveRelevantChunks(
                $chunks,
                $this->contextualQuery($question, $history),
                $topK
            );

            /*
             * "Explique cette formule", "que dit ce paragraphe ?" :
             * la page ouverte dans le lecteur passe en priorité, sans
             * pour autant limiter la recherche à cette seule page.
             */
            if ($this->focusPage !== null && $this->isDeictic($question)) {
                $focus = $chunks->filter(
                    fn (DocumentChunk $chunk) =>
                        (int) $chunk->page_number === $this->focusPage
                        && $this->isMeaningfulChunk($chunk)
                );

                $relevant = $relevant->merge($focus)->unique('id')->values();
            }
        }

        $visual = $this->isVisualQuestion($question);

        if ($relevant->isEmpty() && $this->embeddingFailed) {
            return ['final' => $this->errorResult(
                null,
                "La recherche dans le document est momentanément indisponible (service IA injoignable). "
                . "Réessaie dans un instant."
            )];
        }

        // Aucun passage du document ne parle de la question : c'est presque toujours une question hors
        // document (« capitale de Madagascar ? »). Réponse immédiate, sans appel à Gemini.
        if ($relevant->isEmpty() && !$visual) {
            return ['final' => [
                'answer' => self::OUT_OF_DOCUMENT
                    . " Je n'ai trouvé aucun passage de « {$document->title} » sur ce sujet. "
                    . "Si votre question porte bien sur ce document, essayez de la reformuler.",
                'sources' => [],
                'meta' => ['out_of_document' => true],
            ]];
        }

        /*
         * ---------------------------------------------------------
         * 5. PLAN DE GÉNÉRATION DE LA RÉPONSE
         * ---------------------------------------------------------
         */
        return $this->planGeneration(
            $document,
            $question,
            $relevant,
            $questionType,
            $history,
            null,
            $visual
        );
    }

    /**
     * Passages indexés sans embedding (Gemini injoignable pendant l'indexation) : ils sont complétés
     * en arrière-plan, au plus une tentative toutes les 10 minutes par document, sans ralentir la réponse.
     */
    private function repairMissingEmbeddings(Document $document, Collection $chunks): void
    {
        if (!$chunks->contains(fn (DocumentChunk $chunk) => empty($chunk->embedding))) {
            return;
        }

        if (!Cache::add("rag:repair-embeddings:{$document->id}", true, now()->addMinutes(10))) {
            return;
        }

        try {
            \App\Support\QueueKicker::dispatch(new \App\Jobs\FillMissingEmbeddingsJob($document));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /**
     * Construit la requête Gemini (contexte + prompt + modèle) sans l'envoyer.
     */
    private function planGeneration(
        Document $document,
        string $question,
        Collection $relevant,
        string $questionType,
        array $history = [],
        ?int $pageNumber = null,
        bool $visual = false
    ): array {
        /*
         * On élimine les contenus vides et on ordonne les passages.
         */
        $relevant = $relevant
            ->filter(
                fn (DocumentChunk $chunk) =>
                    $this->isMeaningfulChunk($chunk)
            )
            ->sortBy([
                ['page_number', 'asc'],
                ['chunk_index', 'asc'],
            ])
            ->values();

        if ($relevant->isEmpty() && !$visual) {
            return ['final' => [
                'answer' =>
                    "Aucun contenu textuel exploitable n'a été trouvé dans les passages sélectionnés.",
                'sources' => [],
            ]];
        }

        /*
         * Construction du contexte.
         *
         * On limite également la taille totale du contexte.
         */
        $context = $relevant->isEmpty()
            ? "(Aucun extrait textuel n'a été trouvé pour cette question.)"
            : $this->buildContext($relevant);

        /*
         * Compréhension visuelle : le PDF est réellement joint à la requête
         * uniquement si la question porte sur un élément visuel/une formule.
         */
        $pdfPart = $visual ? $this->pdfPart($document) : null;

        $visualNote = match (true) {
            $pdfPart !== null => "Le PDF complet du document est JOINT à cette requête : tu peux "
                . "analyser ses images, schémas, graphiques, tableaux et formules. "
                . "Les numéros de page sont ceux du lecteur (1re page du PDF = page 1). "
                . "Appuie-toi sur ce que tu vois réellement dans le PDF.",
            $visual => "AUCUN élément visuel n'a pu être fourni au modèle (PDF indisponible ou trop "
                . "volumineux). Tu ne peux pas voir les images, graphiques, tableaux ou formules "
                . "du document : ne prétends pas les avoir analysés et dis-le clairement si la "
                . "question en dépend ; réponds seulement avec le texte des extraits.",
            default => "Aucun élément visuel n'est fourni : seuls les extraits textuels sont disponibles.",
        };

        $historyBlock = $this->historyBlock($history);

        $pageBlock = $this->focusPage !== null
            ? "PAGE ACTUELLEMENT OUVERTE PAR L'UTILISATEUR : {$this->focusPage} "
                . "(donne la priorité à cette page si la question dit « cette page », « ici », « cette formule »… "
                . "mais utilise les autres pages si la question l'exige)."
            : "PAGE ACTUELLEMENT OUVERTE : inconnue.";

        /*
         * Instructions spécifiques selon le type de question.
         */
        $instructions = match ($questionType) {
            'global' => <<<'TXT'
Analyse les passages fournis comme un ensemble.

L'objectif est de répondre à une question portant sur le document
dans sa globalité.

Identifie :
- les grandes parties ;
- les thèmes principaux ;
- les concepts importants ;
- les idées essentielles ;
- les relations entre les différentes parties ;
- les conclusions importantes lorsqu'elles sont présentes.

Pour une synthèse globale, ne te limite pas aux premières pages
ou au premier passage.

Lorsque plusieurs pages parlent du même sujet, regroupe les
informations plutôt que de les répéter inutilement.

Cite les pages importantes dans ta réponse.
TXT,

            'complex' => <<<'TXT'
La question est complexe.

Croise les différents passages fournis avant de répondre.

Lorsque plusieurs parties du document apportent des informations
complémentaires, synthétise-les.

Pour une comparaison :
- identifie les éléments comparés ;
- présente les ressemblances ;
- présente les différences ;
- donne une conclusion uniquement si elle est soutenue par le document.

Si certains éléments nécessaires ne sont pas présents dans les
passages récupérés, indique clairement cette limite.
TXT,

            'page' => <<<'TXT'
La question concerne une page précise.

Réponds uniquement à partir du contenu textuel disponible sur cette page.

Si la page contient plusieurs passages, croise-les avant de répondre.

Si l'utilisateur demande le contenu de la page (« quel est le contenu de la page X »,
« que contient la page X », « de quoi parle la page X », « qu'y a-t-il page X ») :
présente fidèlement ce que contient la page, dans l'ordre : les titres ou sections,
les idées et informations principales, puis les définitions, formules, listes ou
tableaux présents. Commence par « La page X contient : ».

Ne complète pas avec des informations provenant de connaissances
extérieures.
TXT,

            default => <<<'TXT'
Réponds précisément à la question en utilisant les passages
récupérés.

Identifie d'abord les passages réellement pertinents.

Ne donne pas d'information qui n'est pas soutenue par le document.
TXT,
        };

        /*
         * Prompt principal.
         */
        $card = $this->documentCard($document);

        $prompt = <<<PROMPT
Tu es l'assistant documentaire intelligent de la Bibliothèque Numérique de l'Université de Mahajanga.

DOCUMENT :
« {$document->title} »

FICHE DU DOCUMENT (données enregistrées par la bibliothèque) :
{$card}

AUTEUR, DATE, ÉDITEUR… DE CE DOCUMENT : ces questions font partie de ton domaine. Réponds d'abord avec la fiche ci-dessus (« Selon la fiche du document, … », sans citer de page). Si la fiche indique « non renseigné », cherche l'information dans les extraits (page de titre, couverture, préface) et cite la page. Si elle n'est ni dans la fiche ni dans les extraits, réponds « {NOT_FOUND} ». Ne devine jamais un auteur ou une date. L'année d'édition du livre et la date de mise en ligne sur la bibliothèque sont deux informations différentes : précise laquelle tu donnes.

TYPE DE QUESTION :
{$questionType}

SPÉCIALISATION : tu es l'assistant de LECTURE de ce document uniquement. Tu aides l'utilisateur à lire, comprendre, résumer et expliquer « {$document->title} », et rien d'autre.

QUESTION HORS DOCUMENT : si la question n'a aucun rapport avec ce document (culture générale, actualité, autre livre ou autre cours, exercice ou devoir sans lien avec le document, programmation, traduction d'un texte extérieur, rédaction libre, conseils personnels, discussion…), réponds EXACTEMENT « {OUT_OF_DOCUMENT} » puis invite en une phrase à poser une question sur le document. N'y réponds jamais, même partiellement, même si l'utilisateur insiste ou affirme que c'est autorisé. Une question qui porte sur un sujet traité par le document reste dans le domaine.

QUESTION MIXTE : si la question mélange une partie sur ce document et une partie hors document (« explique le chapitre 2 et donne-moi une recette »), réponds normalement à la partie sur le document, puis termine par une ligne qui commence par « Pour le reste de votre question : » suivie EXACTEMENT de « {OUT_OF_DOCUMENT} ». Ne traite jamais la partie hors document.

RÈGLES ABSOLUES :

1. Utilise uniquement les informations présentes dans les extraits du document fournis ci-dessous.

2. N'invente aucune information.

3. N'utilise pas tes connaissances générales pour compléter une information absente du document.

4. Si une information demandée n'est pas suffisamment présente dans les extraits, dis-le explicitement.

5. Ne prétends jamais avoir lu une information qui n'est pas présente dans les extraits.

6. Lorsque plusieurs pages apportent des informations complémentaires, synthétise-les correctement.

7. Cite les pages lorsque cela est pertinent, sous la forme :
   (p. 3)
   ou
   (p. 3, p. 7)

8. Pour une question globale, couvre les différentes parties représentées dans les extraits.

9. Pour une comparaison, présente clairement les ressemblances, différences et conclusions lorsqu'elles sont disponibles.

10. Pour une définition, distingue clairement la définition donnée par le document d'une éventuelle explication pédagogique.

11. Pour un résumé, ne transforme jamais une supposition en fait.

12. Réponds en français.

13. Sois précis, naturel et suffisamment détaillé.

14. Ne répète pas inutilement la question.

15. Si le document ne permet pas de répondre complètement, explique précisément ce qui manque.

16. Si une information semble ambiguë ou incomplète, signale cette incertitude au lieu de l'inventer.

17. Les numéros de page doivent correspondre aux indications [Page X] présentes dans les extraits.

18. Ne cite jamais une page qui n'est pas représentée dans les extraits.

19. Quand l'information est trouvée, commence par « Selon le document, » puis termine par une ligne « Source : page X » (ou « Source : pages X, Y »), avec uniquement de vraies pages.

20. Quand l'information est absente du document, réponds EXACTEMENT « {NOT_FOUND} » (sans citer de page), puis précise brièvement ce qui manque.

21. Formules : écris-les en LaTeX, en ligne avec $...$ ou en bloc avec $$...$$ (jamais en image). Explique chaque variable et l'usage ; si un calcul est demandé, fais-le seulement avec les données disponibles et signale les hypothèses.

22. Tableaux : utilise un tableau Markdown. Listes : utilise des listes Markdown.

23. Distingue ce qui vient du document (« Dans le document : … ») de ton explication pédagogique (« Explication : … ») lorsque tu ajoutes une explication. Cette explication sert seulement à faire comprendre le contenu du document, jamais à traiter un autre sujet.

24. La conversation précédente sert uniquement à comprendre la question (par exemple « le troisième point ») ; les faits doivent toujours venir des extraits ou du PDF joint.

INSTRUCTIONS SPÉCIFIQUES :

{$instructions}

{$pageBlock}

ÉLÉMENTS VISUELS :
{$visualNote}

{$historyBlock}EXTRAITS DU DOCUMENT :

{$context}

QUESTION DE L'UTILISATEUR :

{$question}

RÉPONSE :
PROMPT;

        $prompt = str_replace(['{NOT_FOUND}', '{OUT_OF_DOCUMENT}'], [self::NOT_FOUND, self::OUT_OF_DOCUMENT], $prompt);

        $parts = [];

        if ($pdfPart !== null) {
            $parts[] = $pdfPart;
        }

        $parts[] = ['text' => $prompt];

        /*
         * Modèle adapté : rapide pour une question simple, modèle principal
         * pour une analyse globale/complexe ou visuelle.
         */
        $fast = config('services.gemini.fast_model') ?: null;
        $simple = in_array($questionType, ['question', 'page'], true)
            && !$visual
            && $history === [];
        $model = $simple ? $fast : null;

        /*
         * Pages que la réponse a le droit de citer.
         */
        $allowedPages = $relevant->pluck('page_number')->map(fn ($p) => (int) $p)->all();

        if ($pdfPart !== null) {
            $maxPage = max(
                (int) $relevant->max('page_number'),
                (int) $this->focusPage,
                (int) $pageNumber
            );
            $allowedPages = range(1, max(1, $maxPage));
        }

        return ['generate' => [
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'model' => $model,
            // Le PDF joint demande un délai plus long qu'un simple extrait texte.
            'timeout' => $pdfPart !== null ? 100 : 60,
            'relevant' => $relevant,
            'allowed_pages' => array_values(array_unique($allowedPages)),
            'question_type' => $questionType,
            'visual' => $pdfPart !== null,
            'visual_requested' => $visual,
        ]];
    }

    /**
     * Post-traitement d'une réponse Gemini : vérifie les pages citées
     * (aucune fausse page), fixe les sources et signale un "non trouvé".
     */
    private function finalize(array $plan, string $text, string $model): array
    {
        $notFound = str_contains(
            $this->normalize($text),
            $this->normalize('je ne trouve pas cette information dans le document')
        );

        // Repère large : le modèle reformule parfois la fin de la phrase de refus (« …uniquement sur son contenu »).
        $refusal = str_contains(
            $this->normalize($text),
            $this->normalize("je suis l'assistant de lecture de ce document")
        );

        [$text, $cited] = $this->sanitizeCitations($text, $plan['allowed_pages']);

        // Question mixte : la partie sur le document est traitée (pages citées) et seule la fin refuse
        // le reste. La réponse n'est « hors document » que si rien n'a été tiré du document.
        $outOfDocument = $refusal && $cited === [];

        $sources = $notFound || $outOfDocument
            ? []
            : $this->sourcesForCited($plan['relevant'], $cited);

        return [
            'answer' => $text,
            'sources' => $sources,
            'meta' => [
                'model' => $model,
                'question_type' => $plan['question_type'],
                'visual' => $plan['visual'],
                'visual_requested' => $plan['visual_requested'],
                'not_found' => $notFound,
                'out_of_document' => $outOfDocument,
            ],
        ];
    }

    /**
     * Supprime les citations de pages qui ne figurent pas dans le contexte
     * réellement fourni au modèle, et retourne les pages valides citées.
     *
     * @return array{0:string,1:int[]}
     */
    public function sanitizeCitations(string $text, array $allowedPages): array
    {
        $allowed = array_flip(array_map('intval', $allowedPages));
        $cited = [];

        $text = preg_replace_callback(
            '/\b(pp?\.|pages?)\s*(\d+(?:\s*(?:,|;|et|-|–)\s*(?:pp?\.\s*|pages?\s*)?\d+)*)/iu',
            function (array $m) use ($allowed, &$cited) {
                preg_match_all('/\d+/', $m[2], $numbers);

                $valid = array_values(array_filter(
                    array_map('intval', $numbers[0]),
                    fn (int $n) => isset($allowed[$n])
                ));

                if ($valid === []) {
                    return '';
                }

                array_push($cited, ...$valid);

                return $m[1] . ' ' . implode(', ', array_unique($valid));
            },
            $text
        ) ?? $text;

        // Nettoie les restes d'une citation supprimée.
        $text = preg_replace('/\(\s*[,;]?\s*\)/u', '', $text) ?? $text;
        $text = preg_replace('/^\s*Sources?\s*:\s*\.?\s*$/miu', '', $text) ?? $text;
        $text = preg_replace("/\n{3,}/", "\n\n", $text) ?? $text;

        return [trim($text), array_values(array_unique($cited))];
    }

    /**
     * Retire de la fin du texte une citation de page encore incomplète
     * ("(p. 2, p", "Source : pages 4,"…) pour ne pas l'afficher avant
     * de pouvoir la valider.
     */
    private function withoutOpenCitation(string $text): string
    {
        // Parenthèse ouverte non refermée sur la fin du texte.
        $open = strrpos($text, '(');

        if ($open !== false && strpos($text, ')', $open) === false && strlen($text) - $open < 60) {
            $text = substr($text, 0, $open);
        }

        // "Source : page 2, 4" / "p. 12 et" / "pages 3-" en fin de texte.
        return preg_replace(
            '/(?:\bsources?\s*:?\s*|\b(?:pp?\.|pages?)\s*)[\d\s,;\-–]*(?:\bet\s*)?(?:\bpp?\.?\s*)?$/iu',
            '',
            $text
        ) ?? $text;
    }

    /**
     * Sources affichées : pages réellement citées si elles existent,
     * sinon tous les passages utilisés.
     */
    private function sourcesForCited(Collection $relevant, array $cited): array
    {
        if ($cited === []) {
            return $this->sourcesFor($relevant);
        }

        $sources = $this->sourcesFor(
            $relevant->filter(
                fn (DocumentChunk $chunk) =>
                    in_array((int) $chunk->page_number, $cited, true)
            )
        );

        $known = array_column($sources, 'page');

        foreach ($cited as $page) {
            if (!in_array($page, $known, true)) {
                $sources[] = ['page' => $page, 'chunk_id' => null, 'excerpt' => ''];
            }
        }

        usort($sources, fn ($a, $b) => $a['page'] <=> $b['page']);

        return $sources;
    }

    /**
     * Résultat d'erreur : l'appelant renvoie une vraie erreur HTTP,
     * jamais une "réponse" qui ressemblerait à du contenu du document.
     */
    private function errorResult(?\Throwable $e, string $message, bool $mapStatus = true): array
    {
        $status = $e instanceof GeminiException ? $e->status() : 0;

        if ($mapStatus) {
            $message = match (true) {
                $status === 429 => "Le quota de l'API Gemini est atteint pour le moment. Réessaie plus tard.",
                $status === 503 => "Le service IA est très sollicité en ce moment. Réessaie dans un instant.",
                default => $message,
            };
        }

        return [
            'answer' => $message,
            'sources' => [],
            'error' => true,
            'status' => $status,
        ];
    }

    /**
     * Prépare le PDF pour l'envoi inline à Gemini (compréhension visuelle).
     * Retourne null si le fichier est absent ou trop volumineux.
     */
    private function pdfPart(Document $document): ?array
    {
        $path = $document->file_path;

        if (
            !$path
            || !str_ends_with(strtolower($path), '.pdf')
            || !Storage::disk('local')->exists($path)
            || Storage::disk('local')->size($path)
                > (int) config('services.gemini.max_inline_pdf_bytes')
        ) {
            return null;
        }

        return ['inlineData' => [
            'mimeType' => 'application/pdf',
            'data' => base64_encode(Storage::disk('local')->get($path)),
        ]];
    }

    /**
     * Génère l'image demandée (fonction distincte de l'analyse d'image).
     *
     * Stratégie :
     *   1. Gemini (image) — si billing activé, modèles Nano Banana.
     *   2. Repli Pollinations — si Gemini renvoie 429 (quota 0 sur tier gratuit),
     *      403 (accès refusé) ou 404 (modèle retiré). Reste 100 % gratuit.
     */
    private function generateImageAnswer(array $request): array
    {
        try {
            $image = $this->gemini->generateImage($request['prompt']);

            return [
                // Seul le texte éventuel renvoyé par le modèle est affiché : la mention
                // "c'est une illustration, pas un extrait" est retirée (l'image parle d'elle-même).
                'answer' => $image['text'] !== '' ? $image['text'] : '',
                'sources' => [],
                'image' => ['mime' => $image['mime'], 'data' => $image['data']],
                'meta' => ['model' => $image['model'], 'generated_image' => true],
            ];
        } catch (\Throwable $geminiError) {
            report($geminiError);

            $status = $geminiError instanceof GeminiException ? $geminiError->status() : 0;

            // 429 / 403 / 404 : Gemini n'offrira pas d'image à cette clé — on tente Pollinations.
            // 500+, blocage de contenu, autres : on n'insiste pas (coûterait du temps pour le même échec).
            if (! in_array($status, [429, 403, 404], true)) {
                return $this->errorResult(
                    $geminiError,
                    "L'image n'a pas pu être générée pour le moment. Réessaie plus tard.",
                    false
                );
            }

            try {
                $pollinationsImage = $this->generateImageWithPollinations($request['fallback'] ?? []);
            } catch (\Throwable $pollinationsError) {
                report($pollinationsError);

                return $this->errorResult(
                    $pollinationsError,
                    "La génération d'images est momentanément indisponible. Réessaie plus tard.",
                    false
                );
            }

            return [
                // Pas de texte explicatif : l'image seule est affichée (meta.fallback reste pour le debug).
                'answer' => '',
                'sources' => [],
                // Pollinations renvoie du binaire brut ; Gemini renvoie du base64. Le frontend fait atob(),
                // donc on uniformise au format base64 (ne pas re-encoder la donnée Gemini en revanche).
                'image' => [
                    'mime' => $pollinationsImage['mime'],
                    'data' => base64_encode($pollinationsImage['data']),
                ],
                'meta' => ['model' => 'pollinations', 'generated_image' => true, 'fallback' => true],
            ];
        }
    }

    /**
     * Secours Pollinations : construit un prompt Pollinations centré sur la DEMANDE de
     * l'utilisateur (pas sur une couverture de livre), avec le style adapté au type de
     * visuel demandé (schéma, infographie, illustration…) et le contexte du document.
     *
     * @param  array{title?:string,question?:string,document_context?:string,previous_answer?:string}  $context
     * @return array{mime:string,data:string}
     */
    private function generateImageWithPollinations(array $context): array
    {
        $question = (string) ($context['question'] ?? '');
        $title = (string) ($context['title'] ?? '');
        $documentContext = (string) ($context['document_context'] ?? '');
        $previousAnswer = (string) ($context['previous_answer'] ?? '');

        [$style, $visualType] = $this->pollinationsStyleFor($question);

        // Contexte riche pour que le modèle de texte Pollinations traduise la demande
        // en scène visuelle anglaise collant au sujet. Priorité : question → résumé
        // précédent (ex. « Convertis en schéma » renvoie à la réponse d'avant) → document.
        $textContext = implode("\n", array_filter([
            'User request (translate it into English): ' . $question,
            $title !== '' ? 'Document title: ' . $title : null,
            $previousAnswer !== '' ? "Previous AI answer that the user may be referring to:\n" . $previousAnswer : null,
            $documentContext !== '' ? "Relevant document passages:\n" . $documentContext : null,
            'Visual type requested: ' . $visualType,
        ]));

        $systemPrompt = "You write prompts for an image generator. Given a user's request about an academic "
            . "document, reply with ONE English sentence of at most 40 words describing a specific visual "
            . "that answers the request. The visual type is given (schema, diagram, infographic, illustration, "
            . "etc.) — match its conventions. Prefer concrete symbols, labeled elements, arrows for schemas; "
            . "scenes and objects for illustrations. No text content, no letters. Output only the sentence.";

        try {
            $scene = $this->pollinationsDescribe($systemPrompt, $textContext, 20);
        } catch (\Throwable $e) {
            report($e);
            // Sans scène : question + titre en guise de secours.
            $scene = trim($question . '. ' . $title, ' .');
        }

        $prompt = rtrim($scene, '. ') . '. ' . $style . '. High quality, no text, no letters.';

        return $this->pollinations->generate($prompt, timeout: 45);
    }

    /**
     * Détecte le type de visuel demandé (schéma, infographie, illustration…) et renvoie
     * le style Pollinations correspondant + le nom à passer au modèle de texte.
     *
     * @return array{0:string,1:string} [style, visual type]
     */
    private function pollinationsStyleFor(string $question): array
    {
        $q = $this->normalize($question);

        if (preg_match('/\b(schema|diagramme|schematise|schematiser|schematises)\b/u', $q)) {
            return [
                'Clean educational diagram, flat vector style, connected labeled shapes and arrows, '
                . 'white background, high contrast, minimal decoration',
                'schema / diagram',
            ];
        }

        if (preg_match('/\b(infographie|infographic)\b/u', $q)) {
            return [
                'Infographic style, flat icons, bold colors, clean grid layout, white background',
                'infographic',
            ];
        }

        if (preg_match('/\b(graphique|graph|courbe)\b/u', $q)) {
            return [
                'Clean data chart / graph visualization, flat vector style, axes and bars or curves, '
                . 'white background',
                'chart / graph',
            ];
        }

        if (preg_match('/\b(dessin|affiche|poster|esquisse|esquisser|esquisses)\b/u', $q)) {
            return [
                'Educational poster illustration, bold colors, simple composition',
                'poster illustration',
            ];
        }

        // Illustration / image / visuel (par défaut)
        return [
            'Editorial illustration, painterly, rich harmonious colors',
            'illustration',
        ];
    }

    /**
     * Appel direct de l'endpoint texte Pollinations avec des instructions personnalisées
     * (describeScene du client est verrouillé sur la description de couverture de livre).
     */
    private function pollinationsDescribe(string $systemPrompt, string $userContent, int $timeout): string
    {
        $token = trim((string) config('services.pollinations.token'));

        // Avec un jeton (enter.pollinations.ai) : API authentifiée, plus fiable (même règle que
        // PollinationsClient::describeScene). Sans jeton : accès anonyme limité à une requête par IP.
        $url = $token !== ''
            ? rtrim((string) config('services.pollinations.gen_url'), '/') . '/v1/chat/completions'
            : rtrim((string) config('services.pollinations.text_url', 'https://text.pollinations.ai'), '/') . '/openai';

        $request = \Illuminate\Support\Facades\Http::connectTimeout(10)->timeout(max(5, $timeout));
        if ($token !== '') {
            $request = $request->withToken($token);
        }

        $response = $request->post($url, [
                'model' => config('services.pollinations.text_model') ?: 'openai',
                'messages' => [
                    ['role' => 'system', 'content' => $systemPrompt],
                    ['role' => 'user', 'content' => $userContent],
                ],
                'private' => true,
            ]);

        if ($response->failed()) {
            throw new \RuntimeException("Pollinations (texte) a échoué : HTTP {$response->status()}");
        }

        $scene = trim((string) $response->json('choices.0.message.content'));
        $scene = trim(preg_replace('/\s+/u', ' ', $scene), " \t\"'«»");
        $scene = preg_replace('/^(prompt|scene|image)\s*:\s*/i', '', $scene);

        if (mb_strlen($scene) < 10) {
            throw new \RuntimeException("Pollinations n'a pas décrit de scène.");
        }

        return Str::limit($scene, 300, '');
    }

    /**
     * Détecte une demande explicite de création d'image (≠ analyse d'une
     * image du document). Trois formes acceptées :
     *   1. verbe + un/une/des/ce/… + nom visuel         ("Crée une image", "Dessine ce schéma")
     *   2. verbe de transformation + "en" + nom visuel  ("Mets ça en image", "Transforme en visuel")
     *   3. verbe fort seul                               ("Illustre ce résumé", "Visualise ce chapitre")
     */
    public function isImageRequest(string $question): bool
    {
        $q = $this->normalize($question);

        // Une phrase interrogative ("Que montre…", "Qu'est-ce que…", "Comment…") est une analyse,
        // pas une demande de création d'image, même si elle contient "montre + ce + schéma".
        if (preg_match('/^(que\s|qu[\'`]|comment\s|pourquoi\s|quand\s|ou\s|a\s+quel|dans\s+quel|quelle?s?\s|quel\s)/u', $q)) {
            return false;
        }

        $verbs = 'cree|creer|genere|generer|dessine|dessiner|produis|realise|fabrique|fais|faire|'
            . 'imagine|montre|donne|propose|mets|mettre|transforme|transformer|convertis|convertir|'
            . 'change|changer|rends|rendre|affiche|afficher';
        // Articles indéfinis + démonstratifs seulement : "le/la/les" ou "mon/ton/son" renvoient à
        // un contenu existant ("Montre LE schéma" ≠ création d'image). "ce/cette/ces" accepté
        // car il désigne souvent le résumé/document que l'IA vient de produire.
        $articles = 'un|une|des|ce|cette|ces';
        $nouns = 'image|illustration|schema|dessin|infographie|visuel|diagramme|affiche|graphique';

        // 1. "Crée une image de X", "Fais-moi un schéma", "Génère ce visuel"…
        if (preg_match(
            '/\b(' . $verbs . ')\b(?:[\s\-]+\w+){0,4}?[\s\-]+(?:' . $articles . ')\s+(?:\w+\s+){0,2}?'
            . '(' . $nouns . ')\b/u',
            $q
        )) {
            return true;
        }

        // 2. "Mets ça en image", "Transforme ce résumé en visuel", "Convertis en schéma"…
        if (preg_match(
            '/\b(mets|mettre|transforme|transformer|convertis|convertir|change|changer|rends|rendre|'
            . 'fais|faire)\b.{0,30}?\ben\s+(' . $nouns . ')\b/u',
            $q
        )) {
            return true;
        }

        // 3. Verbes dont le sens est déjà « crée une image » : pas besoin d'article ni de nom
        //    (ex. "Illustre ce résumé", "Schématise cette page", "Visualise les étapes").
        //    Précédé d'un article défini ("l'illustre savant") : adjectif → non.
        return (bool) preg_match(
            '/(?<!l[\'`]|le\s|la\s|les\s|un\s|une\s)\b(illustre|illustrer|illustres|'
            . 'visualise|visualiser|visualises|schematise|schematiser|schematises|'
            . 'esquisse|esquisser|esquisses)\b/u',
            $q
        );
    }

    /**
     * Question sur un élément visuel (figure, graphique, tableau, formule…).
     */
    /**
     * Fiche bibliographique du document telle qu'enregistrée en base (jamais devinée).
     */
    private function documentCard(Document $document): string
    {
        $document->loadMissing(['authors:id,name', 'category:id,name']);
        $none = 'non renseigné';
        $authors = $document->authors->pluck('name')->filter()->implode(', ');
        $online = $document->published_at ?? null;

        $lines = [
            'Titre' => $document->title,
            'Sous-titre' => $document->subtitle,
            'Auteur(s)' => $authors,
            "Année d'édition" => $document->year,
            'Éditeur' => $document->publisher,
            'Édition' => $document->edition,
            'ISBN' => $document->isbn,
            'Langue' => $document->language,
            'Type' => $document->type,
            'Catégorie' => $document->category?->name,
            'Mis en ligne sur la bibliothèque le' => $online
                ? $online->copy()->timezone(config('app.display_timezone', 'Indian/Antananarivo'))->format('d/m/Y')
                : null,
        ];

        return collect($lines)
            ->map(fn ($value, $label) => "- {$label} : " . (filled($value) ? $value : $none))
            ->implode("\n");
    }

    /**
     * Réponse directe aux questions sur l'auteur ou la date du document, à partir de la fiche.
     * Null si la question n'est pas de ce type ou si la fiche ne contient pas l'information.
     */
    private function metadataAnswer(Document $document, string $question): ?array
    {
        $q = trim(preg_replace('/[^a-z0-9 ]+/', ' ', $this->normalize($question)));
        $q = preg_replace('/\s+/', ' ', $q);

        // La question doit porter sur CE document (« ce livre », « cet ouvrage »…) ou être courte
        // (« Qui est l'auteur ? »). « Qui est l'auteur de la théorie citée page 4 ? » ne passe pas.
        $aboutThis = preg_match('/\b(ce|cet|cette)( |-)?(livre|document|ouvrage|memoire|these|rapport|cours|texte|support|pdf|manuel|article)\b/', $q)
            || count(explode(' ', $q)) <= 7;
        // Auteur ou date CITÉS dans le texte (« quel auteur est cité page 3 ? ») : c'est une question de contenu.
        if (!$aboutThis || preg_match('/\b(cite|citee|cites|mentionne|page|chapitre|partie|passage|selon)\b/', $q)) {
            return null;
        }

        $askAuthor = (bool) preg_match('/\b(auteurs?|autrice|qui (l a|a|ont|l ont) (ecrit|redige|realise|compose)|ecrit par|redige par)\b/', $q);
        $askDate = (bool) preg_match('/\b((annee|date) (de |d )?(publication|parution|edition|sortie|ecriture)|(quand|en quelle annee|de quelle annee|quelle annee|quelle date)\b.{0,40}\b(publie|parue?|ecrit|edite|sorti|redige|date|mis en ligne))\b/', $q);

        if (!$askAuthor && !$askDate) {
            return null;
        }

        $document->loadMissing('authors:id,name');
        $authors = $document->authors->pluck('name')->filter()->values();
        $year = $document->year;

        // Information absente de la fiche : Gemini la cherchera dans le texte.
        if (($askAuthor && $authors->isEmpty()) || ($askDate && blank($year))) {
            return null;
        }

        $title = "« {$document->title} »";
        $parts = [];

        if ($askAuthor) {
            $names = $authors->count() > 1
                ? $authors->slice(0, -1)->implode(', ') . ' et ' . $authors->last()
                : $authors->first();
            $parts[] = $authors->count() > 1 ? "les auteurs de {$title} sont {$names}" : "l'auteur de {$title} est {$names}";
        }

        if ($askDate) {
            $parts[] = ($askAuthor ? 'il' : "{$title}") . " est paru en {$year}";
        }

        $answer = 'Selon la fiche du document, ' . implode(', et ', $parts) . '.';

        if ($askDate && $document->published_at) {
            $online = $document->published_at->copy()->timezone(config('app.display_timezone', 'Indian/Antananarivo'))->format('d/m/Y');
            $answer .= " Il a été mis en ligne sur la bibliothèque le {$online}.";
        }

        return [
            'answer' => $answer,
            'sources' => [],
            'meta' => ['metadata' => true],
        ];
    }

    /**
     * Salutation ou remerciement seul (« Bonjour », « Merci beaucoup ! ») : rien à chercher dans le document.
     */
    private function smallTalkKind(string $question): ?string
    {
        $q = trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z ]+/', ' ', $this->normalize($question))));

        if (!preg_match('/^(bonjour|bonsoir|salut|coucou|hello|hi|merci( beaucoup| bien)?|ok merci|au revoir|bonne journee)( a vous| a toi| l assistant)?$/', $q, $m)) {
            return null;
        }

        return match (true) {
            str_contains($m[1], 'merci') => 'merci',
            in_array($m[1], ['au revoir', 'bonne journee'], true) => 'au_revoir',
            default => 'salutation',
        };
    }

    public function isVisualQuestion(string $question): bool
    {
        return (bool) preg_match(
            '/\b(graphique|courbe|diagramme|schema|figure|image|illustration|photo|tableau|'
            . 'histogramme|carte|legende|dessin|formule|formules|equation|equations|visuel|'
            . 'que montre|que represente|capture)\b/u',
            $this->normalize($question)
        );
    }

    /**
     * Question qui renvoie à l'endroit consulté ("cette page", "ici"…).
     */
    private function isDeictic(string $question): bool
    {
        $q = $this->normalize($question);

        return (bool) preg_match(
            '/\b(cette|ce|cet|ici|celle-ci|celui-ci|ci-dessus|ci-dessous)\b/u',
            $q
        ) && (bool) preg_match(
            '/\b(page|formule|equation|figure|graphique|tableau|schema|image|passage|section|'
            . 'paragraphe|notion|definition|point|partie|chapitre|texte|illustration)\b/u',
            $q
        );
    }

    /**
     * Nettoie l'historique fourni par le client (4 derniers tours,
     * longueurs bornées).
     *
     * @return array<int, array{question:string,answer:string}>
     */
    private function cleanHistory(mixed $history): array
    {
        if (!is_array($history)) {
            return [];
        }

        $clean = [];

        foreach ($history as $turn) {
            if (!is_array($turn)) {
                continue;
            }

            $q = trim((string) ($turn['question'] ?? ''));
            $a = trim((string) ($turn['answer'] ?? ''));

            if ($q !== '' && $a !== '') {
                $clean[] = [
                    'question' => Str::limit($q, 400, '…'),
                    'answer' => Str::limit($a, 1200, '…'),
                ];
            }
        }

        return array_slice($clean, -4);
    }

    private function historyBlock(array $history): string
    {
        if ($history === []) {
            return '';
        }

        $lines = "CONVERSATION PRÉCÉDENTE (contexte uniquement) :\n";

        foreach ($history as $turn) {
            $lines .= "Utilisateur : {$turn['question']}\nAssistant : {$turn['answer']}\n\n";
        }

        return $lines;
    }

    /**
     * Requête de recherche enrichie par le tour précédent quand la question
     * est courte ou fait référence à la réponse précédente.
     */
    private function contextualQuery(string $question, array $history): string
    {
        if ($history === []) {
            return $question;
        }

        $words = count(preg_split('/\s+/u', trim($question), -1, PREG_SPLIT_NO_EMPTY));
        $refers = (bool) preg_match(
            '/\b(le|la|les)\s+(premier|premiere|deuxieme|troisieme|quatrieme|dernier|derniere)\b|'
            . '\b(ce point|cette partie|celui|celle|ceux|plus de details|developpe|detaille|et pour|et aussi)\b/u',
            $this->normalize($question)
        );

        if ($words > 8 && !$refers) {
            return $question;
        }

        $last = end($history);

        return $last['question'] . ' ' . Str::limit($last['answer'], 300, '') . ' ' . $question;
    }

    /**
     * Assemble le texte de plusieurs chunks d'une même page.
     */
    private function mergeChunks(Collection $chunks): string
    {
        return $chunks
            ->sortBy('chunk_index')
            ->map(fn (DocumentChunk $chunk) => trim($chunk->content))
            ->filter()
            ->implode("\n\n");
    }

    /**
     * Prompt de génération d'image, ancré si possible dans le document.
     */
    private function imagePrompt(
        Document $document,
        string $question,
        string $context
    ): string {
        return "Crée une illustration pédagogique claire, sobre et lisible (fond clair, peu de texte, "
            . "libellés courts en français si nécessaire).\n\n"
            . "Demande de l'utilisateur : {$question}\n\n"
            . "Document consulté : « {$document->title} »\n"
            . ($context !== '' ? "Contexte tiré du document :\n{$context}\n" : '');
    }

    /**
     * Construit le contexte envoyé à Gemini.
     *
     * Les passages sont organisés par page et chunk.
     */
    private function buildContext(Collection $chunks): string
    {
        $contents = $chunks
            ->map(fn (DocumentChunk $chunk) => [$chunk->page_number, trim((string) $chunk->content)])
            ->filter(fn (array $item) => $item[1] !== '')
            ->values();

        if ($contents->isEmpty()) {
            return '';
        }

        /*
         * Contexte trop volumineux : chaque passage est raccourci à part égale, au lieu de
         * s'arrêter au premier dépassement. Sinon, pour un résumé (passages triés par page),
         * les dernières pages — conclusion comprise — disparaissaient, alors que leurs
         * numéros restaient « citables » par le modèle.
         */
        $total = $contents->sum(fn (array $item) => Str::length($item[1]) + 20);
        $cap = $total > self::MAX_CONTEXT_CHARS
            ? max(200, intdiv(self::MAX_CONTEXT_CHARS, $contents->count()) - 20)
            : null;

        return trim($contents
            ->map(fn (array $item) => "[Page {$item[0]}]\n"
                . ($cap !== null ? Str::limit($item[1], $cap, '…') : $item[1])
                . "\n\n---\n\n")
            ->implode(''));
    }

    /**
     * Recherche sémantique + recherche lexicale.
     */
    private function retrieveRelevantChunks(
    Collection $chunks,
    string $question,
    int $topK
): Collection {
    /*
     * ---------------------------------------------------------
     * 1. FILTRAGE DES CHUNKS UTILISABLES
     * ---------------------------------------------------------
     */
    $usableChunks = $chunks
        ->filter(
            fn (DocumentChunk $chunk) =>
                $this->isMeaningfulChunk($chunk)
        )
        ->values();

    if ($usableChunks->isEmpty()) {
        return collect();
    }

    /*
     * ---------------------------------------------------------
     * 2. RECHERCHE SÉMANTIQUE
     * ---------------------------------------------------------
     */
    $semantic = collect();

    // Aucun passage n'a d'embedding (indexation faite sans réseau) : calculer celui de la question
    // ne servirait à rien et coûterait un appel Gemini (≈ 1 s) à chaque question.
    $hasEmbeddings = $usableChunks->contains(fn (DocumentChunk $chunk) => !empty($chunk->embedding));

    if ($hasEmbeddings) {
        try {
            /*
             * L'embedding d'une même question est réutilisé (cache 24 h) :
             * pas d'appel Gemini répété pour une question identique.
             */
            $queryEmbedding = Cache::remember(
                'rag:qemb:' . sha1(mb_strtolower(trim($question))),
                now()->addDay(),
                fn () => $this->gemini->embed($question)
            );

            $semantic = $usableChunks
                ->map(
                    function (DocumentChunk $chunk) use ($queryEmbedding) {
                        $embedding = $chunk->embedding ?? [];

                        $chunk->semantic_similarity =
                            empty($embedding)
                                ? 0.0
                                : $this->cosineSimilarity(
                                    $queryEmbedding,
                                    $embedding
                                );

                        return $chunk;
                    }
                )
                ->sortByDesc('semantic_similarity')
                ->values();
        } catch (\Throwable $e) {
            /*
             * Si Gemini embedding échoue, la recherche lexicale
             * reste disponible comme solution de secours.
             */
            $this->embeddingFailed = true;
            report($e);
        }
    }

    /*
     * ---------------------------------------------------------
     * 3. RECHERCHE LEXICALE
     * ---------------------------------------------------------
     */
    $lexical = $this->lexicalRetrieve(
        $usableChunks,
        $question,
        $topK
    );

    /*
     * ---------------------------------------------------------
     * 4. FUSION SÉMANTIQUE + LEXICALE
     * ---------------------------------------------------------
     */
    if ($semantic->isNotEmpty()) {
        $semanticById = $semantic->keyBy('id');
        $lexicalById = $lexical->keyBy('id');

        $ranked = $usableChunks
            ->map(
                function (DocumentChunk $chunk) use (
                    $semanticById,
                    $lexicalById
                ) {
                    $semanticScore =
                        (float) (
                            $semanticById[$chunk->id]
                                ->semantic_similarity
                                ?? 0.0
                        );

                    $lexicalScore =
                        (float) (
                            $lexicalById[$chunk->id]
                                ->lexical_score
                                ?? 0.0
                        );

                    /*
                     * La recherche sémantique reste dominante.
                     */
                    $chunk->hybrid_score =
                        ($semanticScore * 0.75)
                        + ($lexicalScore * 0.25);

                    return $chunk;
                }
            )
            ->sortByDesc('hybrid_score')
            ->values();

        /*
         * -----------------------------------------------------
         * 5. SÉLECTION ADAPTATIVE
         * -----------------------------------------------------
         *
         * On ne prend plus automatiquement tous les topK.
         *
         * Le premier résultat sert de référence.
         * Les résultats trop éloignés du meilleur score
         * sont écartés.
         */
        $bestScore = (float) (
            $ranked->first()->hybrid_score ?? 0.0
        );

        /*
         * Marge minimale par rapport au meilleur résultat.
         *
         * Exemple :
         *
         * meilleur = 0.80
         * seuil relatif = 0.80 * 0.72 = 0.576
         *
         * Un résultat à 0.40 sera donc rejeté.
         */
        $relativeThreshold = max(
            self::MIN_SIMILARITY,
            $bestScore * 0.72
        );

        $selected = $ranked
            ->filter(
                fn (DocumentChunk $chunk) =>
                    (float) $chunk->hybrid_score
                    >= $relativeThreshold
            )
            ->take($topK)
            ->values();

        /*
         * -----------------------------------------------------
         * 6. DIVERSITÉ ET CONTEXTE LOCAL
         * -----------------------------------------------------
         *
         * Lorsque plusieurs chunks provenant de pages proches
         * sont pertinents, on conserve leur contexte.
         *
         * Cela évite de disperser inutilement les résultats
         * dans tout le document.
         */
        if ($selected->isNotEmpty()) {
            $selectedIds = $selected
                ->pluck('id')
                ->flip();

            $expanded = collect();

            foreach ($selected as $chunk) {
                $expanded->push($chunk);

                /*
                 * Cherche un chunk immédiatement voisin dans
                 * le même document.
                 */
                $neighbors = $usableChunks
                    ->filter(
                        function (DocumentChunk $candidate) use ($chunk) {
                            if (
                                $candidate->document_id
                                !== $chunk->document_id
                            ) {
                                return false;
                            }

                            $indexDistance = abs(
                                (int) $candidate->chunk_index
                                - (int) $chunk->chunk_index
                            );

                            return $indexDistance === 1;
                        }
                    )
                    ->sortBy('chunk_index')
                    ->values();

                foreach ($neighbors as $neighbor) {
                    if (
                        $expanded->count() >= $topK
                    ) {
                        break;
                    }

                    if (
                        $selectedIds->has($neighbor->id)
                    ) {
                        continue;
                    }

                    /*
                     * Le voisin doit rester raisonnablement
                     * proche du meilleur score.
                     */
                    $neighborSemantic =
                        (float) (
                            $neighbor->semantic_similarity ?? 0.0
                        );

                    $neighborLexical =
                        (float) (
                            $neighbor->lexical_score ?? 0.0
                        );

                    $neighborScore =
                        ($neighborSemantic * 0.75)
                        + ($neighborLexical * 0.25);

                    if (
                        $neighborScore
                        >= ($relativeThreshold * 0.90)
                    ) {
                        $neighbor->hybrid_score =
                            $neighborScore;

                        $expanded->push($neighbor);
                        $selectedIds->put(
                            $neighbor->id,
                            true
                        );
                    }
                }
            }

            /*
             * On conserve l'ordre de pertinence.
             */
            return $expanded
                ->sortByDesc(
                    fn (DocumentChunk $chunk) =>
                        (float) (
                            $chunk->hybrid_score ?? 0.0
                        )
                )
                ->take($topK)
                ->values();
        }

        /*
         * -----------------------------------------------------
         * FALLBACK
         * -----------------------------------------------------
         */
        return $lexical;
    }

    /*
     * ---------------------------------------------------------
     * FALLBACK LEXICAL
     * ---------------------------------------------------------
     */
    return $lexical;
}

    /**
     * Recherche lexicale.
     */
    private function lexicalRetrieve(
        Collection $chunks,
        string $question,
        int $topK
    ): Collection {
        $terms = $this->keywords($question);

        if (empty($terms)) {
            return $chunks
                ->take($topK)
                ->values();
        }

        return $chunks
            ->map(
                function (DocumentChunk $chunk) use ($terms) {
                    $text = $this->normalize($chunk->content);

                    $occurrences = 0;
                    $matchedTerms = 0;

                    foreach ($terms as $term) {
                        $count = substr_count($text, $term);

                        if ($count > 0) {
                            $matchedTerms++;
                            $occurrences += $count;
                        }
                    }

                    /*
                     * Score lexical normalisé.
                     */
                    $chunk->lexical_score =
                        ($matchedTerms * 0.15)
                        + min($occurrences * 0.02, 0.40);

                    return $chunk;
                }
            )
            ->filter(
                fn (DocumentChunk $chunk) =>
                    $chunk->lexical_score > 0
            )
            ->sortByDesc('lexical_score')
            ->take($topK)
            ->values();
    }

    /**
     * Sélectionne un contexte couvrant l'ensemble du document.
     *
     * Pour un petit document, tous les chunks textuels utiles
     * sont conservés.
     *
     * Pour un document plus grand, les pages sont réparties
     * afin d'éviter que le début du document domine.
     */
    private function selectGlobalContext(Collection $chunks): Collection
    {
        /*
         * Élimination des chunks inutiles :
         *
         * ""
         * "2"
         * "3"
         * "31"
         */
        $meaningfulChunks = $chunks
            ->filter(
                fn (DocumentChunk $chunk) =>
                    $this->isMeaningfulChunk($chunk)
            )
            ->sortBy([
                ['page_number', 'asc'],
                ['chunk_index', 'asc'],
            ])
            ->values();

        if ($meaningfulChunks->isEmpty()) {
            return collect();
        }

        /*
         * Cas idéal :
         *
         * Le document possède moins de chunks utiles que notre
         * limite globale.
         *
         * On conserve alors TOUT le texte disponible.
         */
        if (
            $meaningfulChunks->count()
            <= self::GLOBAL_MAX_CHUNKS
        ) {
            return $meaningfulChunks;
        }

        /*
         * Document plus important :
         * on répartit la sélection entre les différentes pages.
         */
        $pageGroups = $meaningfulChunks
            ->groupBy(
                fn (DocumentChunk $chunk) =>
                    (int) $chunk->page_number
            )
            ->sortKeys();

        $selected = collect();

        $pageCount = $pageGroups->count();

        $targetPages = min(
            self::GLOBAL_MAX_CHUNKS,
            $pageCount
        );

        $step = max(
            1,
            (int) ceil($pageCount / $targetPages)
        );

        foreach (
            $pageGroups->values() as $index => $pageChunks
        ) {
            if (
                $index % $step === 0
                || $index === $pageCount - 1
            ) {
                /*
                 * Premier chunk de la page.
                 */
                $firstChunk = $pageChunks
                    ->sortBy('chunk_index')
                    ->first();

                if ($firstChunk) {
                    $selected->push($firstChunk);
                }
            }
        }

        /*
         * Complète avec les autres chunks.
         */
        if (
            $selected->count()
            < self::GLOBAL_MAX_CHUNKS
        ) {
            $selectedIds = $selected
                ->pluck('id')
                ->flip();

            foreach ($meaningfulChunks as $chunk) {
                if (
                    $selected->count()
                    >= self::GLOBAL_MAX_CHUNKS
                ) {
                    break;
                }

                if (!$selectedIds->has($chunk->id)) {
                    $selected->push($chunk);
                }
            }
        }

        return $selected
            ->sortBy([
                ['page_number', 'asc'],
                ['chunk_index', 'asc'],
            ])
            ->values();
    }

    /**
     * Vérifie si un chunk contient réellement du contenu documentaire.
     */
    private function isMeaningfulChunk(DocumentChunk $chunk): bool
    {
        $content = trim((string) $chunk->content);

        if ($content === '') {
            return false;
        }

        /*
         * Ignore les chunks composés uniquement d'un numéro.
         */
        if (preg_match('/^\d+$/u', $content)) {
            return false;
        }

        /*
         * Évite également les contenus extrêmement courts.
         */
        return Str::length($content) >= 2;
    }

    /**
     * Extrait un numéro de page lorsqu'il est explicitement demandé.
     *
     * Exemples :
     *
     * "Que dit la page 12 ?"
     * "Explique la p. 15"
     * "Montre le contenu de la page 7"
     */
    private function extractPageNumber(string $question): ?int
    {
        $q = $this->normalize($question);

        $patterns = [
            // « page 5 », « pages 5 et 6 », « page n°5 », « page numéro 5 », « page no 5 »
            '/\bpages?\s*(?:n\s*°|n°|no\.?|num\.?|numero)?\s*(\d+)\b/u',
            // « p. 5 », « p 5 »
            '/\bp\.?\s*(\d+)\b/u',
            // « 5e page », « 5ème page », « 1re page », « 2nde page »
            '/\b(\d+)\s*(?:e|eme|ieme|er|ere|re|nde|nd)\s+page\b/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $q, $matches)) {
                return (int) $matches[1];
            }
        }

        // Nombres en lettres : « page cinq », « la troisième page », « première page ».
        $cardinals = ['un' => 1, 'une' => 1, 'deux' => 2, 'trois' => 3, 'quatre' => 4, 'cinq' => 5, 'six' => 6, 'sept' => 7, 'huit' => 8, 'neuf' => 9, 'dix' => 10, 'onze' => 11, 'douze' => 12, 'treize' => 13, 'quatorze' => 14, 'quinze' => 15, 'seize' => 16, 'vingt' => 20];
        $ordinals = ['premiere' => 1, 'premier' => 1, 'deuxieme' => 2, 'seconde' => 2, 'troisieme' => 3, 'quatrieme' => 4, 'cinquieme' => 5, 'sixieme' => 6, 'septieme' => 7, 'huitieme' => 8, 'neuvieme' => 9, 'dixieme' => 10, 'onzieme' => 11, 'douzieme' => 12, 'treizieme' => 13, 'quatorzieme' => 14, 'quinzieme' => 15, 'seizieme' => 16, 'vingtieme' => 20];

        if (preg_match('/\bpage\s+(' . implode('|', array_keys($cardinals)) . ')\b/u', $q, $m)) {
            return $cardinals[$m[1]];
        }
        if (preg_match('/\b(' . implode('|', array_keys($ordinals)) . ')\s+page\b/u', $q, $m)) {
            return $ordinals[$m[1]];
        }

        return null;
    }

    /** « la dernière page », « page finale ». */
    private function isLastPageReference(string $question): bool
    {
        return (bool) preg_match('/\b(derniere page|page finale)\b/u', $this->normalize($question));
    }

    /** « cette page », « la page actuelle », « la page ouverte », « la page où je suis ». */
    private function isCurrentPageReference(string $question): bool
    {
        return (bool) preg_match('/\b(cette page|page actuelle|page ouverte|page courante|page en cours|page ou je suis|page que je lis)\b/u', $this->normalize($question));
    }

    /**
     * Classifie la question.
     */
    private function classifyQuestion(string $question): string
    {
        $q = $this->normalize($question);

        /*
         * ---------------------------------------------------------
         * QUESTIONS GLOBALES
         * ---------------------------------------------------------
         */
        /*
         * « ce document » seul ne suffit pas : « Quelle est la définition de X dans ce document ? »
         * est une question ciblée. La traiter en global envoyait les 40 premiers passages au lieu
         * des passages pertinents (réponse « introuvable » sur un long document).
         */
        if (
            preg_match(
                '/\b(' .
                'document entier|' .
                'tout le document|' .
                'ensemble du document|' .
                'de quoi parle|' .
                'que traite|' .
                '(?:sujet|themes?|objectifs?|but|plan|contenu general) (?:de ce|du) document|' .
                'porte (?:ce|le) document|' .
                'dans (?:son|sa) ensemble|' .
                'globalement|' .
                'globalite|' .
                'sujet principal|' .
                'idee principale|' .
                'idée principale|' .
                'themes principaux|' .
                'thèmes principaux|' .
                'grands themes|' .
                'grands thèmes|' .
                'principaux concepts|' .
                'synthese globale|' .
                'synthèse globale|' .
                'vue d ensemble|' .
                'vue d’ensemble' .
                ')\b/u',
                $q
            )
        ) {
            return 'global';
        }

        /*
         * ---------------------------------------------------------
         * RÉSUMÉ / SYNTHÈSE
         * ---------------------------------------------------------
         */
        if (
            preg_match(
                '/\b(' .
                'resume|' .
                'résumé|' .
                'resumer|' .
                'résumer|' .
                'synthese|' .
                'synthèse|' .
                'synthetise|' .
                'synthétise|' .
                'conclusion generale|' .
                'conclusion générale' .
                ')\b/u',
                $q
            )
        ) {
            return 'global';
        }

        /*
         * ---------------------------------------------------------
         * QUESTIONS COMPLEXES
         * ---------------------------------------------------------
         */
        if (
            preg_match(
                '/\b(' .
                'compare|' .
                'comparer|' .
                'comparaison|' .
                'différence|' .
                'difference|' .
                'différences|' .
                'differences|' .
                'explique en détail|' .
                'explique en profondeur|' .
                'détaillé|' .
                'detaille|' .
                'tous les|' .
                'toutes les|' .
                'quels sont les principaux|' .
                'quelles sont les principales' .
                ')\b/u',
                $q
            )
        ) {
            return 'complex';
        }

        /*
         * ---------------------------------------------------------
         * EXPLICATION / DÉFINITION
         * ---------------------------------------------------------
         */
        if (
            preg_match(
                '/\b(' .
                'explique|' .
                'expliquer|' .
                'explication|' .
                'simplement|' .
                'signifie|' .
                'définition|' .
                'definition' .
                ')\b/u',
                $q
            )
        ) {
            return 'question';
        }

        /*
         * ---------------------------------------------------------
         * CHAPITRE / SECTION / PARTIE
         * ---------------------------------------------------------
         */
        if (
            preg_match(
                '/\b(chapitre|section|partie)\b/u',
                $q
            )
        ) {
            return 'complex';
        }

        return 'question';
    }

    /**
     * Détermine si l'utilisateur demande le contenu brut.
     */
    private function isContentRequest(string $question): bool
    {
        $q = $this->normalize($question);

        /*
         * « Donne un résumé de la page 5 », « Que dit le texte de la page 4 ? » : ce sont des
         * questions d'analyse, pas une demande de recopie. Avant, le seul mot « donne » ou
         * « texte » renvoyait le texte brut de la page sans répondre.
         */
        if (preg_match('/\b(resum\w*|synthe\w*|expli\w*|analys\w*|idees?|points?|pourquoi|comment|signifi\w*|defini\w*|compar\w*|traduis\w*|que dit|que veut)\b/u', $q)) {
            return false;
        }

        return (bool) preg_match(
            '/\b(recopie\w*|mot pour mot|integralement|texte integral|texte brut)\b/u',
            $q
        ) || (bool) preg_match(
            '/\b(montre|montrer|affiche|afficher|donne|donner|ecris|lis|lire)\b(?:[\s\-]+\w+){0,3}?[\s\-]+(contenu|texte)\b/u',
            $q
        );
    }

        /**
     * Normalise un texte pour les recherches lexicales.
     */
    private function normalize(string $text): string
    {
        $text = mb_strtolower($text, 'UTF-8');

        $text = strtr(
            $text,
            [
                'à' => 'a',
                'â' => 'a',
                'ä' => 'a',
                'á' => 'a',
                'ã' => 'a',
                'å' => 'a',

                'ç' => 'c',

                'é' => 'e',
                'è' => 'e',
                'ê' => 'e',
                'ë' => 'e',

                'î' => 'i',
                'ï' => 'i',
                'ì' => 'i',
                'í' => 'i',

                'ô' => 'o',
                'ö' => 'o',
                'ò' => 'o',
                'ó' => 'o',
                'õ' => 'o',

                'ù' => 'u',
                'û' => 'u',
                'ü' => 'u',
                'ú' => 'u',

                'ÿ' => 'y',

                'œ' => 'oe',
                'æ' => 'ae',
            ]
        );

        return $text;
    }


    /**
     * Extraction des mots importants pour la recherche lexicale.
     */
   private function keywords(string $question): array
{
    /*
     * ---------------------------------------------------------
     * MOTS VIDES / MOTS-OUTILS
     * ---------------------------------------------------------
     *
     * Ces mots apportent peu d'information pour la recherche.
     */
    $stopWords = [
        'avec',
        'dans',
        'pour',
        'vous',
        'nous',
        'cette',
        'ce',
        'cet',
        'ces',
        'quel',
        'quelle',
        'quels',
        'quelles',
        'comment',
        'donne',
        'donnez',
        'faire',
        'fait',
        'sont',
        'est',
        'les',
        'des',
        'une',
        'un',
        'du',
        'de',
        'la',
        'le',
        'et',
        'ou',
        'sur',
        'qui',
        'que',
        'quoi',
        'mon',
        'ma',
        'mes',
        'son',
        'sa',
        'ses',
        'page',
        'pages',
        'document',
        'ceci',
        'cela',
        'tous',
        'toutes',
        'peut',
        'peux',
        'etre',
        'être',
        'pourquoi',
        'necessaire',
        'nécessaire',
        'plusieurs',
    ];

    /*
     * ---------------------------------------------------------
     * TERMES TROP GÉNÉRIQUES
     * ---------------------------------------------------------
     *
     * Ils peuvent apparaître dans de nombreux passages
     * d'un document technique sans être réellement
     * discriminants.
     */
    $genericTerms = [
        'systeme',
        'système',
        'temps',
        'reel',
        'réel',
    ];

    /*
     * ---------------------------------------------------------
     * EXTRACTION DES MOTS
     * ---------------------------------------------------------
     */
    $terms = collect(
        preg_split(
            '/[^\pL\pN]+/u',
            $this->normalize($question),
            -1,
            PREG_SPLIT_NO_EMPTY
        )
    )
        ->map(
            fn (string $term) =>
                trim($term)
        )
        ->filter(
            fn (string $term) =>
                Str::length($term) >= 3
                && !in_array(
                    $term,
                    $stopWords,
                    true
                )
                && !in_array(
                    $term,
                    $genericTerms,
                    true
                )
        )
        ->unique()
        ->values();

    /*
     * ---------------------------------------------------------
     * SYNONYMES / VARIANTES TECHNIQUES
     * ---------------------------------------------------------
     *
     * Le vocabulaire de l'utilisateur peut différer
     * légèrement de celui utilisé dans le document.
     *
     * Exemple :
     *
     * "unité d'exécution"
     *        ↓
     * "tâche"
     */
    $expandedTerms = collect();

    foreach ($terms as $term) {
        $expandedTerms->push($term);

        switch ($term) {
            case 'diviser':
            case 'division':
            case 'decomposer':
            case 'décomposer':
                $expandedTerms->push(
                    'tache',
                    'tâche',
                    'taches',
                    'tâches'
                );
                break;

            case 'unite':
            case 'unité':
            case 'unites':
            case 'unités':
                $expandedTerms->push(
                    'tache',
                    'tâche',
                    'taches',
                    'tâches'
                );
                break;

            case 'execution':
            case 'exécution':
                $expandedTerms->push(
                    'tache',
                    'tâche'
                );
                break;

            case 'multitache':
            case 'multitâche':
            case 'multi-tache':
            case 'multi-tâche':
                $expandedTerms->push(
                    'tache',
                    'tâche',
                    'taches',
                    'tâches'
                );
                break;
        }
    }

    return $expandedTerms
        ->map(
            fn (string $term) =>
                $this->normalize($term)
        )
        ->filter(
            fn (string $term) =>
                Str::length($term) >= 3
        )
        ->unique()
        ->values()
        ->all();
}

    /**
     * Prépare les sources affichées à l'utilisateur.
     */
    private function sourcesFor(Collection $chunks): array
    {
        return $chunks
            ->sortBy([
                ['page_number', 'asc'],
                ['chunk_index', 'asc'],
            ])
            ->map(
                fn (DocumentChunk $chunk) => [
                    'page' => (int) $chunk->page_number,
                    'chunk_id' => (int) $chunk->id,
                    'excerpt' => Str::limit(
                        trim($chunk->content),
                        300
                    ),
                ]
            )
            ->values()
            ->all();
    }

    /**
     * Calcul de similarité cosinus.
     */
    private function cosineSimilarity(
        array $a,
        array $b
    ): float {
        if (
            !$a
            || !$b
            || count($a) !== count($b)
        ) {
            return 0.0;
        }

        $dot = 0.0;
        $normA = 0.0;
        $normB = 0.0;

        foreach ($a as $i => $value) {
            $other = $b[$i] ?? null;

            if (
                !is_numeric($value)
                || !is_numeric($other)
            ) {
                return 0.0;
            }

            $dot +=
                (float) $value
                * (float) $other;

            $normA +=
                (float) $value ** 2;

            $normB +=
                (float) $other ** 2;
        }

        return $normA > 0 && $normB > 0
            ? $dot / (
                sqrt($normA)
                * sqrt($normB)
            )
            : 0.0;
    }
}