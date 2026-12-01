<?php

namespace App\Services;

use App\Models\Document;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Transforme un document PDF nouvellement publié en chunks indexés
 * pour la recherche sémantique (RAG) : extraction de texte, découpage,
 * puis calcul et stockage des embeddings Gemini.
 */
class DocumentIngestionService
{
    // Taille cible d'un chunk (en caractères) et chevauchement entre chunks
    // consécutifs, pour ne pas couper une idée au milieu.
    private const CHUNK_SIZE = 1200;
    private const CHUNK_OVERLAP = 200;

    // Nombre de chunks envoyés par requête d'embedding groupée à Gemini.
    private const EMBED_BATCH_SIZE = 20;

    // Essais d'un lot refusé pour quota dépassé (429), chacun après le délai indiqué par Gemini.
    private const QUOTA_RETRIES = 4;

    // Temps total accordé aux attentes de quota (sous les 600 s des tâches) ; au-delà, les passages
    // restants sont enregistrés sans embedding et complétés plus tard (FillMissingEmbeddingsJob).
    private const QUOTA_BUDGET_SECONDS = 480;

    private float $quotaDeadline = 0.0;

    public function __construct(
        private readonly PdfTextExtractor $extractor,
        private readonly GeminiClient $gemini,
    ) {
    }

    /**
     * Ingestion complète d'un document : extrait le texte du PDF stocké,
     * le découpe en chunks, calcule leurs embeddings et les enregistre.
     * Remplace les chunks existants si le document est ré-ingéré.
     */
    public function ingest(Document $document): void
    {
        if (!$document->file_path || !Storage::disk('local')->exists($document->file_path)) {
            Log::warning("Ingestion RAG ignorée : fichier introuvable pour le document #{$document->id}");
            return;
        }

        $absolutePath = Storage::disk('local')->path($document->file_path);

        if (!str_ends_with(strtolower($absolutePath), '.pdf')) {
            // Seuls les PDF sont traités pour le moment (le type le plus courant
            // pour les mémoires/rapports). Les autres formats sont ignorés
            // silencieusement plutôt que de faire échouer l'upload.
            return;
        }

        try {
            $pages = $this->extractor->extractPages($absolutePath);
        } catch (Throwable $e) {
            Log::error("Extraction PDF échouée pour le document #{$document->id} : " . $e->getMessage());
            $pages = [];
        }

        $chunks = $pages ? $this->splitIntoChunks($pages) : [];

        if (empty($chunks)) {
            Log::warning("Aucun texte extrait du PDF pour le document #{$document->id} (probablement un scan sans OCR).");
            // Les passages de l'ANCIEN fichier (PDF remplacé) ne doivent pas survivre : l'assistant
            // répondrait sur un contenu qui n'est plus celui du document.
            $document->chunks()->delete();
            return;
        }

        // L'indexation appelle Gemini par lots (un mémoire de 200 pages = des dizaines d'appels) et
        // s'exécute pendant l'envoi du document : sans cela, la limite PHP (120 s) interrompait la
        // requête alors que le document était déjà créé (erreur affichée, puis doublon au réessai).
        @set_time_limit(600);
        $this->quotaDeadline = microtime(true) + self::QUOTA_BUDGET_SECONDS;

        $rows = [];

        foreach (array_chunk($chunks, self::EMBED_BATCH_SIZE, true) as $batch) {
            $texts = array_map(fn (array $c) => $c['content'], $batch);

            try {
                $embeddings = $this->batchEmbedWithinQuota($texts);
            } catch (Throwable $e) {
                Log::error("Calcul des embeddings Gemini échoué pour le document #{$document->id} : " . $e->getMessage());
                // On continue quand même l'ingestion sans embedding pour ces chunks
                // (ils resteront cherchables par mot-clé, faute de mieux).
                $embeddings = array_fill(0, count($batch), []);
            }

            foreach (array_values($batch) as $i => $chunk) {
                $rows[] = [
                    'page_number' => $chunk['page'],
                    'chunk_index' => $chunk['index'],
                    'content' => $chunk['content'],
                    'embedding' => $embeddings[$i] ?? [],
                ];
            }
        }

        // Remplacement en une transaction, APRÈS le calcul des embeddings : pendant la réindexation
        // (plusieurs minutes pour un gros PDF), l'assistant continue de répondre avec les anciens
        // passages au lieu de ne rien trouver, et un échec en cours de route ne laisse pas un index partiel.
        DB::transaction(function () use ($document, $rows) {
            $document->chunks()->delete();
            foreach ($rows as $row) {
                $document->chunks()->create($row);
            }
        });
    }

    /**
     * Calcule les embeddings restés vides (Gemini injoignable pendant l'indexation), sans redécouper
     * le PDF. Sans eux, la recherche par le sens est inopérante : seuls les mots-clés trouvent des
     * passages. S'arrête au premier lot en échec (réseau toujours coupé) ; retourne le nombre complété.
     */
    public function fillMissingEmbeddings(Document $document): int
    {
        @set_time_limit(600);
        $this->quotaDeadline = microtime(true) + self::QUOTA_BUDGET_SECONDS;

        $filled = 0;

        $document->chunks()
            ->where(fn ($q) => $q->whereNull('embedding')->orWhere('embedding', '[]'))
            ->orderBy('id')
            ->chunkById(self::EMBED_BATCH_SIZE, function ($chunks) use ($document, &$filled) {
                try {
                    $embeddings = $this->batchEmbedWithinQuota($chunks->pluck('content')->all());
                } catch (Throwable $e) {
                    Log::warning("Embeddings toujours indisponibles pour le document #{$document->id} : " . $e->getMessage());

                    return false;
                }

                foreach ($chunks->values() as $i => $chunk) {
                    if (!empty($embeddings[$i])) {
                        $chunk->update(['embedding' => $embeddings[$i]]);
                        $filled++;
                    }
                }
            });

        return $filled;
    }

    /**
     * Embeddings d'un lot, en respectant le quota gratuit de Gemini (≈ 100 passages par minute) :
     * au-delà, Gemini répond 429 avec « Please retry in 52s ». On attend ce délai puis on réessaie,
     * sinon tout document de plus de ~100 passages finissait indexé à moitié sans embedding.
     * Appelé seulement en arrière-plan (indexation, réparation) : l'attente ne bloque personne.
     */
    private function batchEmbedWithinQuota(array $texts): array
    {
        for ($attempt = 1; ; $attempt++) {
            try {
                return $this->gemini->batchEmbed($texts);
            } catch (Throwable $e) {
                if ($attempt >= self::QUOTA_RETRIES || !str_contains($e->getMessage(), 'HTTP 429')) {
                    throw $e;
                }

                $wait = preg_match('/retry in ([\d.]+)\s*s/i', $e->getMessage(), $m) ? (int) ceil((float) $m[1]) : 60;
                $wait = min(max($wait, 1), 90) + 1;

                if (microtime(true) + $wait > $this->quotaDeadline) {
                    throw $e;
                }

                \Illuminate\Support\Sleep::for($wait)->seconds();
            }
        }
    }

    /**
     * Découpe le texte de chaque page en chunks de taille raisonnable,
     * avec un léger chevauchement pour préserver le contexte.
     *
     * @param  array<int, string>  $pages  texte indexé par numéro de page
     * @return array<int, array{page:int,index:int,content:string}>
     */
    private function splitIntoChunks(array $pages): array
    {
        $chunks = [];
        $globalIndex = 0;

        foreach ($pages as $pageNumber => $text) {
            $text = preg_replace('/\s+/u', ' ', $text) ?? $text;
            $length = Str::length($text);

            if ($length === 0) {
                continue;
            }

            $start = 0;
            while ($start < $length) {
                $end = min($start + self::CHUNK_SIZE, $length);
                $piece = trim(Str::substr($text, $start, $end - $start));

                if ($piece !== '') {
                    $chunks[] = [
                        'page' => $pageNumber,
                        'index' => $globalIndex++,
                        'content' => $piece,
                    ];
                }

                if ($end >= $length) {
                    break;
                }

                $start = $end - self::CHUNK_OVERLAP;
            }
        }

        return $chunks;
    }
}
