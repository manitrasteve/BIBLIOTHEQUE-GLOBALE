<?php

namespace App\Services\Assistant;

use App\Models\ActivityLog;
use App\Models\Document;
use App\Models\Library;
use App\Models\User;
use App\Support\Like;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Outils en LECTURE SEULE appelables par Gemini (appel de fonctions).
 *
 * Sécurité (le prompt n'est jamais la barrière) :
 *  - Gemini ne fournit que des CRITÈRES (titre, statut, date…). Aucun identifiant (user_id, library_id…) n'est
 *    accepté : les clés inconnues sont ignorées.
 *  - Le périmètre vient de AssistantScope (utilisateur authentifié). Un bibliothécaire est limité à sa
 *    bibliothèque par les requêtes elles-mêmes ; demander une autre bibliothèque ne renvoie aucune donnée.
 *  - Seules les actions de GESTION du journal d'audit sont exposées (pas les connexions, lectures, favoris,
 *    questions IA des membres). Permissions et vidage de corbeille sont réservés à l'administrateur.
 *  - Résultats bornés (LIMIT) ; le total réel est toujours indiqué.
 */
class AssistantTools
{
    private const LIMIT = 15;
    private const LOG_LIMIT = 20;
    private const STATUSES = ['brouillon', 'programme', 'publie', 'archive'];

    private const DOCUMENT_ACTIONS = ['creation_document', 'modification_document', 'publication_document', 'programmation_document', 'annulation_programmation_document', 'depot_document', 'refus_depot_document', 'archivage_document', 'suppression_document', 'restauration_document', 'suppression_definitive_document'];
    private const LIBRARY_ACTIONS = ['creation_bibliotheque', 'modification_bibliotheque', 'suppression_bibliotheque'];
    private const USER_ACTIONS = ['creation_compte', 'validation_compte', 'desactivation_compte', 'reactivation_compte', 'suppression_utilisateur', 'restauration_utilisateur', 'suppression_definitive_utilisateur', 'creation_bibliothecaire', 'classes_enseignant_modifiees'];
    private const ADMIN_ONLY_ACTIONS = ['permissions_modifiees', 'vidage_corbeille'];

    // Mouvements des membres (activité, non gestion). Réservés à l'administrateur.
    private const MEMBER_ROLES = ['etudiant', 'enseignant', 'chercheur'];

    private const USER_ROLES = ['etudiant', 'enseignant', 'chercheur', 'bibliothecaire', 'administrateur'];

    private const MEMBER_ACTIONS = ['connexion', 'deconnexion', 'consultation_document', 'question_ia', 'recherche', 'ajout_favori', 'retrait_favori'];

    // Ouverture et fermeture de session : ni gestion, ni activité dans le fonds.
    private const SESSION_ACTIONS = ['connexion', 'deconnexion'];

    // « En ligne » = une requête authentifiée dans ce délai. Un onglet visible interroge le serveur toutes
    // les 20 s (cloche des notifications) : 5 minutes laissent de la marge sans compter une session oubliée.
    private const ONLINE_MINUTES = 5;

    // Personnes de même nom renvoyées au plus par historique_utilisateur.
    private const PERSON_LIMIT = 5;

    private const ACTION_LABELS = [
        'creation_document' => 'Document ajouté', 'modification_document' => 'Document modifié', 'publication_document' => 'Document publié', 'programmation_document' => 'Publication programmée', 'annulation_programmation_document' => 'Programmation annulée',
        'archivage_document' => 'Document archivé', 'suppression_document' => 'Document supprimé', 'restauration_document' => 'Document restauré',
        'suppression_definitive_document' => 'Document supprimé définitivement',
        'creation_bibliotheque' => 'Bibliothèque créée', 'modification_bibliotheque' => 'Bibliothèque modifiée', 'suppression_bibliotheque' => 'Bibliothèque supprimée',
        'creation_compte' => 'Compte créé', 'validation_compte' => 'Compte validé', 'desactivation_compte' => 'Compte désactivé',
        'reactivation_compte' => 'Compte réactivé', 'suppression_utilisateur' => 'Compte supprimé', 'restauration_utilisateur' => 'Compte restauré',
        'suppression_definitive_utilisateur' => 'Compte supprimé définitivement', 'creation_bibliothecaire' => 'Bibliothécaire créé',
        'permissions_modifiees' => 'Permissions modifiées', 'depot_document' => 'Support de cours déposé par un enseignant', 'refus_depot_document' => 'Dépôt d’enseignant refusé', 'classes_enseignant_modifiees' => 'Classes d’un enseignant modifiées', 'vidage_corbeille' => 'Corbeille vidée',
    ];

    // Anciens codes de type (avant la saisie libre) → libellés.
    private const TYPE_LABELS = ['livre' => 'Livre', 'memoire' => 'Mémoire', 'these' => 'Thèse', 'rapport' => 'Rapport', 'autre' => 'Autre'];

    private const ELEMENT_TYPES = ['document' => Document::class, 'bibliotheque' => Library::class, 'compte' => User::class];

    private const STAFF_LIMIT = 30;

    // Nombre maximum d'entrées du journal lues pour un résumé d'activité (au-delà : liste_tronquee).
    private const SUMMARY_LIMIT = 2000;

    // Actions détaillées une à une (avec l'heure) dans la chronologie d'un résumé.
    private const TIMELINE_LIMIT = 80;

    // Codes du journal qui ne sont ni des actions de gestion listées ni des mouvements de membres.
    private const OTHER_ACTION_LABELS = [
        'questions_revision' => 'Questions de révision générées', 'publication_page_accueil' => "Page d'accueil publiée",
        'publication_theme' => 'Thème publié', 'restauration_theme' => 'Thème restauré',
        'renvoi_lien_creation_mot_de_passe' => 'Lien de création de mot de passe renvoyé',
    ];

    // Libellés des actions propres à l'historique PERSONNEL (les autres codes sont affichés sous une forme lisible).
    private const OWN_ACTION_LABELS = [
        'connexion' => 'Connexion', 'deconnexion' => 'Déconnexion', 'consultation_document' => "Consultation d'un document", 'question_ia' => "Question à l'assistant IA",
        'ajout_favori' => 'Ajout aux favoris', 'retrait_favori' => 'Retrait des favoris', 'recherche' => 'Recherche',
    ];

    public function __construct(private readonly AssistantScope $scope)
    {
    }

    // ------------------------------------------------------------------ déclarations Gemini

    /** Déclarations d'outils adaptées au rôle (un bibliothécaire ne voit pas le paramètre « bibliotheque »). */
    public function declarations(): array
    {
        $admin = $this->scope->isGlobal();
        $string = fn (string $description) => ['type' => 'STRING', 'description' => $description];
        $enum = fn (string $description, array $values) => ['type' => 'STRING', 'description' => $description, 'enum' => $values];
        $date = fn (string $description) => ['type' => 'STRING', 'description' => $description . ' Format AAAA-MM-JJ.'];
        $library = $admin ? ['bibliotheque' => $string('Nom (ou partie du nom) d\'une bibliothèque pour restreindre la recherche.')] : [];
        $dates = ['date' => $date('Jour précis.'), 'date_debut' => $date('Début de période (inclus).'), 'date_fin' => $date('Fin de période (incluse).')];
        $documentFilters = [
            'titre' => $string('Titre ou partie du titre du document.'),
            'type' => $string('Type du document (ex. livre, mémoire, thèse, rapport).'),
            'categorie' => $string('Catégorie / domaine exact, seulement si l\'utilisateur nomme une catégorie (ex. Informatique, Droit).'),
            'sujet' => $string('Sujet, thème ou mot-clé (ex. « réseaux », « Python », « comptabilité ») : cherché à la fois dans le titre, le sous-titre, le résumé, les mots-clés, la catégorie et les auteurs. À préférer pour « avons-nous des livres sur / de … ».'),
        ] + $library;
        $actions = $this->allowedActions();

        return [
            [
                'name' => 'compter_documents',
                'description' => 'Compte les documents (hors corbeille) selon des critères et donne aussi le détail par statut (brouillon, programme, publie, archive).',
                'parameters' => ['type' => 'OBJECT', 'properties' => $documentFilters + ['statut' => $enum('Statut à compter.', self::STATUSES)]],
            ],
            [
                'name' => 'repartition_documents',
                'description' => 'Répartition (nombre de documents) par statut, type ou catégorie' . ($admin ? ' ou bibliothèque' : '') . '.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['par' => $enum('Critère de regroupement.', $admin ? ['statut', 'type', 'categorie', 'bibliotheque'] : ['statut', 'type', 'categorie'])] + $documentFilters, 'required' => ['par']],
            ],
            [
                'name' => 'rechercher_documents',
                'description' => 'Recherche dans le fonds réel (base de données et stockage des fichiers) des livres et documents par titre, sujet, type, catégorie, statut, auteur ou date d\'ajout. À utiliser pour « avons-nous / est-ce qu\'on a / existe-t-il un livre… ». Renvoie la liste avec le statut, la présence du fichier dans le stockage, qui les a ajoutés et quand.',
                'parameters' => ['type' => 'OBJECT', 'properties' => $documentFilters + ['auteur' => $string('Nom d\'un auteur du document.'), 'statut' => $enum('Statut du document.', self::STATUSES)] + $dates],
            ],
            [
                'name' => 'historique_document',
                'description' => 'Historique des actions faites sur un document (ajout, modification avec avant/après, publication, archivage, suppression, restauration) : qui, quoi, quand, dans quelle bibliothèque.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'titre' => $string('Titre ou partie du titre du document.'),
                    'action' => $enum('Filtrer sur une action.', self::DOCUMENT_ACTIONS),
                ] + $dates, 'required' => ['titre']],
            ],
            [
                'name' => 'rechercher_actions',
                'description' => 'Recherche dans le journal des actions de gestion (documents, bibliothèques, comptes utilisateurs) par action, auteur de l\'action, élément concerné et date.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'action' => $enum('Type d\'action.', $actions),
                    'utilisateur' => $string('Nom de la personne qui a effectué l\'action.'),
                    'element' => $string('Nom ou titre de l\'élément concerné (document, bibliothèque, compte).'),
                    'type_element' => $enum('Nature de l\'élément concerné.', array_keys(self::ELEMENT_TYPES)),
                ] + $library + $dates],
            ],
            [
                'name' => 'rechercher_bibliotheques',
                'description' => 'Liste les bibliothèques' . ($admin ? '' : ' (uniquement la vôtre)') . ' avec leur adresse, leur nombre de documents et leur date de création.',
                // « properties » doit être un OBJET JSON, même vide (un tableau PHP vide serait envoyé « [] » et refusé).
                'parameters' => ['type' => 'OBJECT', 'properties' => $admin ? ['nom' => $string('Nom ou partie du nom.')] : new \stdClass()],
            ],
            [
                'name' => 'lister_bibliothecaires',
                'description' => 'Donne le nombre de bibliothécaires (membres du Service Numérique)' . ($admin ? '' : ' de votre bibliothèque') . ', avec le nom de chacun et la date de création de son compte. À utiliser pour « combien de bibliothécaires », « qui sont les bibliothécaires ».',
                // « properties » doit être un OBJET JSON, même vide.
                'parameters' => ['type' => 'OBJECT', 'properties' => $admin ? $library : new \stdClass()],
            ],
            [
                'name' => 'mon_historique',
                'description' => 'Historique des actions du compte connecté LUI-MÊME (« mon historique », « mes actions », « qu\'ai-je fait ») : tout l\'historique, celui d\'aujourd\'hui ou celui d\'un jour précis. Ne renvoie jamais les actions d\'une autre personne.',
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'periode' => $enum('« tout » = tout l\'historique (par défaut) ; « aujourdhui » = les actions du jour.', ['tout', 'aujourdhui']),
                ] + $dates],
            ],
            // Mouvements des membres (consultations, connexions, questions IA, recherches, favoris) : administrateur uniquement.
            // $admin = isGlobal() (vrai aussi pour le bibliothécaire) : on gate ici sur le VRAI rôle admin.
            ...($this->scope->isAdmin() ? [[
                'name' => 'rechercher_activite_membres',
                'description' => "Activité et mouvements des MEMBRES (étudiants, enseignants, chercheurs) : consultations de documents, connexions, questions posées à l'assistant documentaire, recherches dans le catalogue, ajouts/retraits de favoris. Donne le total, le détail par type de mouvement et la liste récente (qui, quoi, quand). À utiliser pour « qui a consulté… », « combien de consultations/connexions », « mouvements dans la bibliothèque », « activité des membres ».",
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'type_mouvement' => $enum('Type de mouvement à filtrer.', self::MEMBER_ACTIONS),
                    'membre' => $string('Nom (ou partie du nom) du membre concerné.'),
                    'document' => $string('Titre (ou partie) du document concerné (consultation, question IA, favori).'),
                ] + $library + $dates],
            ]] : [[
                // Bibliothécaire : la question est bien dans le monde de la bibliothèque, mais réservée à
                // l'administrateur. Sans cet outil, le modèle choisissait « hors domaine » et le refus était vague.
                'name' => 'activite_membres_reservee',
                'description' => "À utiliser pour toute question sur l'activité ou les mouvements des MEMBRES (étudiants, enseignants, chercheurs) : qui a consulté ou lu un document, nombre de consultations, connexions des membres, recherches dans le catalogue, favoris, questions posées à l'assistant documentaire. Cette information est réservée à l'administrateur.",
                'parameters' => ['type' => 'OBJECT', 'properties' => ['motif' => $string('Mouvement des membres demandé.')]],
            ]]),
            // Résumé d'une période (aujourd'hui par défaut) : TOUT le journal, gestion + membres + connexions du
            // personnel, déjà compté et regroupé. Un seul outil au lieu de plusieurs allers-retours. Admin seulement.
            ...($this->scope->isAdmin() ? [[
                'name' => 'resume_activite',
                'description' => "Résumé COMPLET de tout ce qui s'est passé dans la bibliothèque sur une période (aujourd'hui par défaut) : actions de gestion (documents, comptes, bibliothèques, page d'accueil, thème…), activité des membres (connexions, consultations, questions à l'IA, favoris, recherches, questions de révision) et connexions du personnel, avec les totaux, qui a fait quoi et les documents les plus consultés. À utiliser pour « résumé / bilan / récapitulatif des actions », « que s'est-il passé aujourd'hui / hier / cette semaine », « toutes les actions de la journée ».",
                'parameters' => ['type' => 'OBJECT', 'properties' => $library + $dates],
            ], [
                // Chiffres de toute la bibliothèque en un seul appel : sans lui, « combien d'étudiants avons-nous ? »
                // n'avait aucun outil et partait en « hors domaine ». Admin seulement.
                'name' => 'statistiques_bibliotheque',
                'description' => "Chiffres réels de la bibliothèque en un seul appel : comptes utilisateurs (nombre d'étudiants, enseignants, chercheurs, membres, bibliothécaires, administrateurs ; actifs, désactivés, mot de passe pas encore créé, en corbeille ; nouveaux comptes sur la période), demandes de création de compte (en attente, validées, rejetées…), documents (total et par statut), catégories, auteurs, bibliothèques, consultations, questions posées à l'assistant documentaire, favoris, lecteurs distincts, avis et signalements des utilisateurs. À utiliser pour toute question « combien de … », « nombre de … », « statistiques », « chiffres » sur la bibliothèque, ses membres ou ses comptes. Avec une période, les nombres d'activité et de nouveaux comptes portent sur cette période.",
                'parameters' => ['type' => 'OBJECT', 'properties' => $library + $dates],
            ], [
                'name' => 'rechercher_utilisateurs',
                'description' => "Liste les comptes utilisateurs (nom, rôle, e-mail, matricule, filière, niveau, bibliothèque, compte actif ou non, date de création) selon le rôle, le nom, l'état du compte ou la date de création. À utiliser pour « qui sont les étudiants / enseignants », « liste des membres », « le compte de X est-il actif ? », « quels comptes ont été créés cette semaine ».",
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'role' => $enum('Rôle du compte.', self::USER_ROLES),
                    'nom' => $string('Nom, e-mail ou matricule (ou partie).'),
                    'etat' => $enum('État du compte.', ['actif', 'desactive', 'mot_de_passe_non_cree']),
                    'filiere' => $string('Filière ou école (ou partie).'),
                ] + $library + $dates],
            ], [
                // « Qui est en ligne ? » : sans cet outil, le modèle prenait les connexions du jour pour des
                // personnes en ligne, alors qu'elles s'étaient déconnectées depuis.
                'name' => 'utilisateurs_en_ligne',
                'description' => "Qui est EN LIGNE maintenant (session ouverte et activité sur la plateforme dans les " . self::ONLINE_MINUTES . " dernières minutes) et qui s'est CONNECTÉ sur une période (aujourd'hui par défaut), avec les heures de connexion et de déconnexion, l'état actuel de chacun (en ligne, session ouverte mais inactive, déconnecté) et son nombre d'actions. À utiliser pour « qui est en ligne », « qui est connecté », « les étudiants / bibliothécaires connectés aujourd'hui », « est-ce que X est en ligne ».",
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'role' => $enum('Rôle des personnes.', self::USER_ROLES),
                    'nom' => $string('Nom (ou partie du nom) d\'une personne précise.'),
                ] + $dates],
            ], [
                // Historique complet d'UNE personne (gestion + connexions + consultations…). Sans lui,
                // « toutes les tâches qu'il fait » sur un bibliothécaire renvoyait l'historique de l'administrateur.
                'name' => 'historique_utilisateur',
                'description' => "TOUTES les actions d'une personne précise désignée par son nom (bibliothécaire, administrateur, étudiant, enseignant, chercheur) : connexions, déconnexions, actions de gestion (documents, comptes…), consultations, questions à l'IA, favoris, recherches, avec l'heure de chacune. À utiliser pour « qu'a fait X », « les tâches / actions de X aujourd'hui », « historique de X », et quand la question désigne par « il », « elle », « lui » une personne citée juste avant. Jamais pour le compte connecté lui-même (mon_historique).",
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'nom' => $string('Nom (ou partie du nom) de la personne.'),
                    'role' => $enum('Rôle de la personne, si connu.', self::USER_ROLES),
                ] + $dates, 'required' => ['nom']],
            ]] : []),
            [
                // Éléments supprimés (suppression réversible) : les autres outils les excluent, si bien que
                // « quel document est dans la corbeille ? » restait sans réponse.
                'name' => 'corbeille',
                'description' => "Contenu de la CORBEILLE : documents et comptes utilisateurs supprimés mais encore restaurables, avec la date et l'heure de suppression et qui les a supprimés. À utiliser pour « qu'y a-t-il dans la corbeille », « quel document a été mis à la corbeille », « le livre X est-il dans la corbeille », « comptes supprimés ».",
                'parameters' => ['type' => 'OBJECT', 'properties' => [
                    'type_element' => $enum('Ne lister que les documents ou que les comptes.', ['document', 'compte']),
                    'nom' => $string('Titre du document ou nom du compte (ou partie).'),
                ]],
            ],
            [
                'name' => 'aucune_donnee_necessaire',
                'description' => 'À utiliser UNIQUEMENT pour une salutation, un remerciement ou une question sur ce que l\'assistant sait faire. Interdit dès que la question porte sur des documents, bibliothèques, actions ou utilisateurs.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['motif' => $string('Pourquoi aucune donnée n\'est nécessaire.')]],
            ],
            [
                'name' => 'question_hors_domaine',
                'description' => $this->scope->isAdmin()
                    ? 'À utiliser pour TOUTE question sans rapport avec l\'administration de la bibliothèque : culture générale, cours, devoirs, programmation, actualité, santé, météo, conseils personnels, rédaction de textes, résumé ou contenu d\'un livre… Ne l\'utilise JAMAIS pour une question sur notre bibliothèque : ses membres, comptes, étudiants, enseignants, documents, actions, activité ou chiffres sont tous dans le domaine.'
                    : 'À utiliser pour TOUTE question sans rapport avec le travail de bibliothécaire : culture générale, cours, devoirs, programmation, actualité, santé, météo, conseils personnels, rédaction de textes, résumé ou contenu d\'un livre… Cet assistant ne répond qu\'aux questions sur la gestion des livres et documents et l\'historique du travail de gestion.',
                'parameters' => ['type' => 'OBJECT', 'properties' => ['motif' => $string('Pourquoi la question sort du domaine.')]],
            ],
        ];
    }

    // ------------------------------------------------------------------ exécution

    public function run(string $name, array $args): array
    {
        try {
            $result = match ($name) {
                'compter_documents' => $this->compterDocuments($args),
                'repartition_documents' => $this->repartitionDocuments($args),
                'rechercher_documents' => $this->rechercherDocuments($args),
                'historique_document' => $this->historiqueDocument($args),
                'rechercher_actions' => $this->rechercherActions($args),
                'rechercher_bibliotheques' => $this->rechercherBibliotheques($args),
                'lister_bibliothecaires' => $this->listerBibliothecaires($args),
                'mon_historique' => $this->monHistorique($args),
                'rechercher_activite_membres' => $this->rechercherActiviteMembres($args),
                'resume_activite' => $this->resumeActivite($args),
                'statistiques_bibliotheque' => $this->statistiquesBibliotheque($args),
                'rechercher_utilisateurs' => $this->rechercherUtilisateurs($args),
                'utilisateurs_en_ligne' => $this->utilisateursEnLigne($args),
                'historique_utilisateur' => $this->historiqueUtilisateur($args),
                'corbeille' => $this->corbeille($args),
                'aucune_donnee_necessaire' => $this->aucuneDonnee(),
                'question_hors_domaine' => ['hors_domaine' => true, 'info' => "Question hors du domaine de l'assistant : aucune donnée consultée."],
                'activite_membres_reservee' => ['hors_perimetre' => true, 'message' => "Les mouvements des membres sont réservés à l'administrateur."],
                default => ['erreur' => "Outil inconnu : {$name}."],
            };
        } catch (InvalidToolArguments $e) {
            $result = ['erreur' => $e->getMessage()];
        }

        // Trace de sécurité : qui a interrogé quoi (les arguments sont des critères, pas des données personnelles).
        Log::info('assistant.tool', ['user_id' => $this->scope->userId, 'role' => $this->scope->role, 'outil' => $name, 'criteres' => $args, 'resultat_total' => $result['total'] ?? null]);

        return $result;
    }

    // ------------------------------------------------------------------ outils

    private function compterDocuments(array $args): array
    {
        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $base = $this->documents($ids);
        $filters = $this->applyDocumentFilters($base, $args, false);
        $status = $this->choice($args, 'statut', self::STATUSES);
        $byStatus = (clone $base)->selectRaw('documents.status as label, COUNT(*) as total')->groupBy('documents.status')->pluck('total', 'label');

        return [
            'total' => (int) ($status ? ($byStatus[$status] ?? 0) : $byStatus->sum()),
            'filtres' => $filters + ($status ? ['statut' => $status] : []),
            'par_statut' => array_map(fn ($s) => (int) ($byStatus[$s] ?? 0), array_combine(self::STATUSES, self::STATUSES)),
            'perimetre' => $this->perimeter($ids),
        ];
    }

    private function repartitionDocuments(array $args): array
    {
        $by = $this->choice($args, 'par', ['statut', 'type', 'categorie', 'bibliotheque']);
        if (!$by) {
            throw new InvalidToolArguments('Le paramètre « par » est obligatoire (statut, type, categorie).');
        }
        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $base = $this->documents($ids);
        $filters = $this->applyDocumentFilters($base, $args, true);

        $rows = match ($by) {
            'statut' => (clone $base)->selectRaw('documents.status as label, COUNT(*) as total')->groupBy('documents.status')->get(),
            'type' => (clone $base)->selectRaw('documents.type as label, COUNT(*) as total')->groupBy('documents.type')->get(),
            'categorie' => (clone $base)->join('categories', 'categories.id', '=', 'documents.category_id')->selectRaw('categories.name as label, COUNT(*) as total')->groupBy('categories.name')->get(),
            'bibliotheque' => (clone $base)->join('libraries', 'libraries.id', '=', 'documents.library_id')->selectRaw('libraries.name as label, COUNT(*) as total')->groupBy('libraries.name')->get(),
        };

        // Le type est libre (« livre », « Livre », « Mémoire »…) : on fusionne les variantes.
        $merged = [];
        foreach ($rows as $row) {
            $key = $by === 'type' ? Str::ascii(mb_strtolower(trim((string) $row->label))) : (string) $row->label;
            $label = $by === 'type'
                ? (self::TYPE_LABELS[$key] ?? ($key === '' ? 'Non renseigné' : mb_strtoupper(mb_substr(trim((string) $row->label), 0, 1)) . mb_substr(trim((string) $row->label), 1)))
                : (string) $row->label;
            $merged[$key]['libelle'] = $merged[$key]['libelle'] ?? $label;
            $merged[$key]['nombre'] = ($merged[$key]['nombre'] ?? 0) + (int) $row->total;
        }
        $repartition = collect($merged)->sortByDesc('nombre')->values()->all();

        return [
            'total' => (int) array_sum(array_column($repartition, 'nombre')),
            'par' => $by,
            'repartition' => $repartition,
            'filtres' => $filters,
            'perimetre' => $this->perimeter($ids),
        ] + ($repartition ? [] : ['trouve' => false, 'message' => 'Aucun document ne correspond dans les données disponibles.']);
    }

    private function rechercherDocuments(array $args): array
    {
        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $query = $this->documents($ids);
        $filters = $this->applyDocumentFilters($query, $args, true);

        if ($author = $this->text($args, 'auteur')) {
            $query->whereHas('authors', fn ($q) => $q->where('name', 'like', Like::contains($author)));
            $filters['auteur'] = $author;
        }
        if ($range = $this->dateRange($args)) {
            $query->whereBetween('documents.created_at', $range);
            $filters['ajoute_entre'] = [$this->local($range[0]), $this->local($range[1])];
        }

        $total = (clone $query)->count();
        $documents = $query->with(['category:id,name', 'library:id,name', 'authors:id,name', 'creator:id,name'])
            ->orderByDesc('documents.created_at')->limit(self::LIMIT)->get();

        if ($documents->isEmpty()) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => 'Aucun document trouvé dans les données disponibles.', 'perimetre' => $this->perimeter($ids)];
        }

        return [
            'trouve' => true,
            'total' => $total,
            'affiches' => $documents->count(),
            'documents' => $documents->map(fn (Document $d) => [
                'titre' => $d->title,
                'type' => $d->type,
                'niveau' => $d->niveau,
                'categorie' => $d->category?->name,
                'bibliotheque' => $d->library?->name,
                'statut' => $d->status,
                'annee' => $d->year,
                'auteurs' => $d->authors->pluck('name')->all(),
                'ajoute_par' => $d->creator?->name,
                'ajoute_le' => $this->local($d->created_at),
                'publie_le' => $d->published_at ? $this->local($d->published_at) : null,
                // Vérifié dans le stockage réel : un document peut exister en base sans son fichier.
                'fichier_disponible' => $d->file_path ? Storage::disk('local')->exists($d->file_path) : false,
            ])->all(),
            'filtres' => $filters,
            'perimetre' => $this->perimeter($ids),
        ];
    }

    private function historiqueDocument(array $args): array
    {
        if (!$this->text($args, 'titre')) {
            throw new InvalidToolArguments('Le titre du document est obligatoire.');
        }

        return $this->searchLogs($args + ['type_element' => 'document'], self::DOCUMENT_ACTIONS, $this->text($args, 'titre'));
    }

    private function rechercherActions(array $args): array
    {
        return $this->searchLogs($args, $this->allowedActions(), $this->text($args, 'element'));
    }

    private function rechercherBibliotheques(array $args): array
    {
        $name = $this->text($args, 'nom');

        if ($this->scope->isGlobal()) {
            $query = Library::query()->when($name, fn ($q) => $q->where('name', 'like', Like::contains($name)));
        } else {
            if ($name !== null && !$this->sameLibrary($name)) {
                return $this->outOfScope();
            }
            $query = Library::query()->whereKey($this->scope->libraryId);
        }

        $total = (clone $query)->count();
        $libraries = $query->orderByDesc('created_at')->limit(self::LIMIT)->get();

        if ($libraries->isEmpty()) {
            return ['trouve' => false, 'total' => 0, 'message' => 'Aucune bibliothèque trouvée dans les données disponibles.'];
        }

        $counts = Document::query()->whereIn('library_id', $libraries->pluck('id'))->selectRaw('library_id, COUNT(*) as total')->groupBy('library_id')->pluck('total', 'library_id');

        return [
            'trouve' => true,
            'total' => $total,
            'bibliotheques' => $libraries->map(fn (Library $l) => [
                'nom' => $l->name, 'adresse' => $l->address, 'localisation' => $l->location,
                'jours_ouverture' => $l->opening_days, 'horaires' => $l->opening_hours,
                'nombre_documents' => (int) ($counts[$l->id] ?? 0),
                'creee_le' => $this->local($l->created_at),
            ])->all(),
        ];
    }

    /**
     * Bibliothécaires du périmètre : total, noms et date de création du compte (ni e-mail, ni téléphone, ni identifiant).
     * Un bibliothécaire ne voit que ceux de SA bibliothèque : le filtre vient de libraryIds(), pas du prompt.
     */
    private function listerBibliothecaires(array $args): array
    {
        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $query = User::query()->where('role', 'bibliothecaire')->when($ids !== null, fn ($q) => $q->whereIn('library_id', $ids)); // comptes supprimés (corbeille) exclus
        $total = (clone $query)->count();

        if ($total === 0) {
            return ['trouve' => false, 'total' => 0, 'message' => 'Aucun bibliothécaire trouvé dans les données disponibles.', 'perimetre' => $this->perimeter($ids)];
        }

        $active = (clone $query)->where('is_active', true)->count();
        $people = $query->with('library:id,name')->orderBy('created_at')->orderBy('id')->limit(self::STAFF_LIMIT)->get();

        return [
            'trouve' => true,
            'total' => $total,
            'comptes_actifs' => $active,
            'comptes_inactifs' => $total - $active,
            'affiches' => $people->count(),
            'bibliothecaires' => $people->map(fn (User $u) => [
                'nom' => $u->name,
                'compte_cree_le' => $this->local($u->created_at, 'Y-m-d'),
                'compte' => $u->is_active ? 'actif' : 'désactivé',
                'bibliotheque' => $u->library?->name,
            ])->all(),
            'perimetre' => $this->perimeter($ids),
        ];
    }

    /** Historique du compte connecté uniquement : le filtre user_id vient de l'utilisateur authentifié, jamais des arguments. */
    private function monHistorique(array $args): array
    {
        if ($this->choice($args, 'periode', ['tout', 'aujourdhui']) === 'aujourdhui') {
            $args['date'] = CarbonImmutable::now($this->timezone())->format('Y-m-d');
        }

        $query = ActivityLog::query()->where('user_id', $this->scope->userId);
        $filters = [];

        if ($range = $this->dateRange($args)) {
            $query->whereBetween('created_at', $range);
            $filters['entre'] = [$this->local($range[0]), $this->local($range[1])];
        } else {
            $filters['periode'] = 'tout';
        }

        $total = (clone $query)->count();

        if ($total === 0) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => "Aucune action trouvée dans votre historique pour cette période."];
        }

        $label = fn (string $action) => self::OWN_ACTION_LABELS[$action] ?? self::ACTION_LABELS[$action] ?? Str::ucfirst(str_replace('_', ' ', $action));
        $byAction = (clone $query)->selectRaw('action, COUNT(*) as total')->groupBy('action')->orderByDesc('total')->pluck('total', 'action');
        $logs = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LOG_LIMIT)->get();

        return [
            'trouve' => true,
            'total' => $total,
            'affiches' => $logs->count(),
            'par_type_action' => $byAction->mapWithKeys(fn ($n, $a) => [$label($a) => (int) $n])->all(),
            'actions' => $logs->map(fn (ActivityLog $l) => [
                'action' => $label($l->action),
                'element' => $l->subject_label ?? ($l->description ? mb_substr($l->description, 0, 120) : null),
                'date' => $this->local($l->created_at, 'Y-m-d'),
                'heure' => $this->local($l->created_at, 'H:i'),
                'modifications' => $this->compactChanges($l->changes),
            ])->all(),
            'filtres' => $filters,
            'perimetre' => 'Votre propre historique',
        ];
    }

    /**
     * Mouvements des MEMBRES (consultations, connexions, questions IA, recherches, favoris).
     * Réservé à l'administrateur : garde défensive en plus de la déclaration (l'outil n'existe pas pour le bibliothécaire).
     */
    private function rechercherActiviteMembres(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "Les mouvements des membres sont réservés à l'administrateur."];
        }

        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        // Membres seulement (comptes supprimés compris) : sans ce filtre, les connexions et recherches de
        // l'administrateur et des bibliothécaires étaient comptées comme de l'activité des membres.
        $query = ActivityLog::query()
            ->whereIn('action', self::MEMBER_ACTIONS)
            ->whereIn('user_id', \App\Models\User::withTrashed()->whereIn('role', self::MEMBER_ROLES)->select('id'));
        $filters = [];

        // Périmètre bibliothèque : les connexions et recherches n'ont pas de bibliothèque, donc exclues si un périmètre est imposé.
        if ($ids !== null) {
            $query->whereIn('library_id', $ids);
        }

        if ($action = $this->choice($args, 'type_mouvement', self::MEMBER_ACTIONS)) {
            $query->where('action', $action);
            $filters['type_mouvement'] = self::OWN_ACTION_LABELS[$action] ?? $action;
        }
        if ($document = $this->text($args, 'document')) {
            $query->where('subject_label', 'like', Like::contains($document));
            $filters['document'] = $document;
        }
        if ($member = $this->text($args, 'membre')) {
            $query->whereHas('user', fn ($q) => $q->where('name', 'like', Like::contains($member)));
            $filters['membre'] = $member;
        }
        if ($range = $this->dateRange($args)) {
            $query->whereBetween('created_at', $range);
            $filters['entre'] = [$this->local($range[0]), $this->local($range[1])];
        }

        $total = (clone $query)->count();

        if ($total === 0) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => 'Aucun mouvement de membre trouvé dans les données disponibles.', 'perimetre' => $this->perimeter($ids)];
        }

        $label = fn (string $action) => self::OWN_ACTION_LABELS[$action] ?? Str::ucfirst(str_replace('_', ' ', $action));
        $byAction = (clone $query)->selectRaw('action, COUNT(*) as total')->groupBy('action')->orderByDesc('total')->pluck('total', 'action');
        $logs = $query->with(['user:id,name,role', 'library:id,name'])->orderByDesc('created_at')->orderByDesc('id')->limit(self::LOG_LIMIT)->get();

        return [
            'trouve' => true,
            'total' => $total,
            'affiches' => $logs->count(),
            'par_type_mouvement' => $byAction->mapWithKeys(fn ($n, $a) => [$label($a) => (int) $n])->all(),
            'mouvements' => $logs->map(fn (ActivityLog $l) => [
                'mouvement' => $label($l->action),
                'membre' => $l->user?->name ?? 'Utilisateur inconnu ou supprimé',
                'role_membre' => $l->user?->role,
                'element' => $l->subject_label,
                'bibliotheque' => $l->library?->name,
                'date' => $this->local($l->created_at, 'Y-m-d'),
                'heure' => $this->local($l->created_at, 'H:i'),
            ])->all(),
            'filtres' => $filters,
            'perimetre' => $this->perimeter($ids),
        ];
    }

    /**
     * Résumé de toute l'activité d'une période (aujourd'hui par défaut), déjà compté et regroupé pour que
     * Gemini n'ait qu'à rédiger : gestion, membres, connexions du personnel. Les listes sont bornées.
     */
    private function resumeActivite(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "Le résumé complet de l'activité est réservé à l'administrateur."];
        }

        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $range = $this->dateRange($args) ?? [
            CarbonImmutable::now($this->timezone())->startOfDay()->utc(),
            CarbonImmutable::now($this->timezone())->endOfDay()->utc(),
        ];
        $period = $this->local($range[0], 'd/m/Y') === $this->local($range[1], 'd/m/Y')
            ? 'le ' . $this->local($range[0], 'd/m/Y')
            : 'du ' . $this->local($range[0], 'd/m/Y') . ' au ' . $this->local($range[1], 'd/m/Y');

        $logs = ActivityLog::query()
            ->with(['user' => fn ($q) => $q->withTrashed()->select('id', 'name', 'role')])
            ->whereBetween('created_at', $range)
            ->when($ids !== null, fn ($q) => $q->whereIn('library_id', $ids))
            ->orderBy('created_at')->orderBy('id')
            ->limit(self::SUMMARY_LIMIT + 1)
            ->get();

        if ($logs->isEmpty()) {
            return ['trouve' => false, 'total' => 0, 'periode' => $period, 'message' => "Aucune action n'a été enregistrée {$period} dans les données disponibles.", 'perimetre' => $this->perimeter($ids)];
        }

        $truncated = $logs->count() > self::SUMMARY_LIMIT;
        $logs = $logs->take(self::SUMMARY_LIMIT);

        $label = fn (string $action) => $this->actionLabel($action);
        $isMember = fn (ActivityLog $l) => in_array($l->user?->role, self::MEMBER_ROLES, true);
        $countBy = fn ($items) => $items->countBy(fn (ActivityLog $l) => $label($l->action))->sortDesc()->all();

        // Chronologie complète, heure par heure : sans elle, l'activité des membres n'était donnée qu'en
        // compteurs et le modèle n'avait aucune heure réelle à citer. Bornée : au-delà, les plus récentes.
        $multiDay = $this->local($range[0], 'Y-m-d') !== $this->local($range[1], 'Y-m-d');
        $timeline = $logs->take(-self::TIMELINE_LIMIT)->map(fn (ActivityLog $l) => array_filter([
            'date' => $multiDay ? $this->local($l->created_at, 'd/m/Y') : null,
            'heure' => $this->local($l->created_at, 'H:i'),
            'personne' => $l->user?->name ?? 'Utilisateur inconnu',
            'role' => $l->user?->role,
            'action' => $label($l->action),
            'element' => $l->subject_label,
        ]))->values();

        $members = $logs->filter($isMember);
        $staff = $logs->reject($isMember);
        $staffSessions = $staff->whereIn('action', self::SESSION_ACTIONS);
        $management = $staff->whereNotIn('action', self::SESSION_ACTIONS);

        return [
            'trouve' => true,
            'periode' => $period,
            'total' => $logs->count(),
            'liste_tronquee' => $truncated,
            'gestion' => [
                'total' => $management->count(),
                'par_action' => $countBy($management),
                'detail' => $management->take(-20)->map(fn (ActivityLog $l) => [
                    'date' => $this->local($l->created_at, 'd/m/Y'),
                    'heure' => $this->local($l->created_at, 'H:i'),
                    'action' => $label($l->action),
                    'par' => $l->user?->name ?? 'Utilisateur inconnu',
                    'element' => $l->subject_label,
                ])->values()->all(),
            ],
            'membres' => [
                'total' => $members->count(),
                'par_type' => $countBy($members),
                'membres_actifs' => $members->groupBy('user_id')->map(fn ($items) => [
                    'nom' => $items->first()->user?->name ?? 'Utilisateur inconnu',
                    'role' => $items->first()->user?->role,
                    'actions' => $items->count(),
                    'detail' => $countBy($items),
                ])->sortByDesc('actions')->take(15)->values()->all(),
                'documents_les_plus_consultes' => $members->where('action', 'consultation_document')
                    ->countBy('subject_label')->sortDesc()->take(5)->all(),
            ],
            'connexions_personnel' => $staffSessions->groupBy('user_id')->map(fn ($items) => array_filter([
                'nom' => $items->first()->user?->name ?? 'Utilisateur inconnu',
                'role' => $items->first()->user?->role,
                'heures' => $items->where('action', 'connexion')->map(fn (ActivityLog $l) => $this->local($l->created_at, 'H:i'))->unique()->values()->all(),
                'deconnexions' => $items->where('action', 'deconnexion')->map(fn (ActivityLog $l) => $this->local($l->created_at, 'H:i'))->unique()->values()->all(),
            ]))->values()->all(),
            'heures' => 'Heures locales (' . $this->timezone() . '), exactes, tirées du journal.',
            'chronologie' => $timeline->all(),
            'chronologie_tronquee' => $logs->count() > self::TIMELINE_LIMIT ? 'Seules les ' . self::TIMELINE_LIMIT . ' actions les plus récentes sur ' . $logs->count() . ' sont détaillées.' : false,
            'perimetre' => $this->perimeter($ids),
        ];
    }

    /** Chiffres globaux (comptes, demandes, documents, activité, avis) : quelques COUNT groupés, aucune liste. Admin seulement. */
    private function statistiquesBibliotheque(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "Les statistiques des comptes et des membres sont réservées à l'administrateur."];
        }

        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $range = $this->dateRange($args);
        $inLibrary = fn ($q, string $column = 'library_id') => $q->when($ids !== null, fn ($q) => $q->whereIn($column, $ids));
        $ofUsers = fn ($q) => $q->when($ids !== null, fn ($q) => $q->whereIn('user_id', User::withTrashed()->whereIn('library_id', $ids)->select('id')));
        $ofDocuments = fn ($q) => $q->when($ids !== null, fn ($q) => $q->whereIn('document_id', Document::withTrashed()->whereIn('library_id', $ids)->select('id')));
        $inPeriod = fn ($q, string $column = 'created_at') => $q->when($range !== null, fn ($q) => $q->whereBetween($column, $range));
        $grouped = fn ($query, string $column) => $query->toBase()->selectRaw("{$column} as label, COUNT(*) as total")->groupBy($column)->pluck('total', 'label')->map(fn ($n) => (int) $n);

        $users = $inLibrary(User::query());
        $byRole = $grouped((clone $users), 'role');
        $roles = array_map(fn ($role) => (int) ($byRole[$role] ?? 0), array_combine(self::USER_ROLES, self::USER_ROLES));
        $requests = $grouped($inLibrary(\App\Models\AccountRequest::query()), 'status');
        $documents = $grouped($this->documents($ids), 'documents.status');
        $feedback = $grouped($ofUsers(\App\Models\Feedback::query()), 'status');
        $reports = $grouped($ofUsers(\App\Models\ProblemReport::query()), 'status');
        $consultations = $inPeriod($ofDocuments(\App\Models\Consultation::query()), 'consulted_at'); // pas de created_at sur cette table

        return [
            'trouve' => true,
            'periode' => $range ? 'du ' . $this->local($range[0], 'd/m/Y') . ' au ' . $this->local($range[1], 'd/m/Y') . ' (activité et nouveaux comptes)' : 'depuis le début',
            'comptes' => [
                'total' => array_sum($roles),
                'par_role' => $roles,
                'membres' => $roles['etudiant'] + $roles['enseignant'] + $roles['chercheur'],
                'actifs' => (clone $users)->where('is_active', true)->count(),
                'desactives' => (clone $users)->where('is_active', false)->count(),
                'mot_de_passe_non_cree' => (clone $users)->whereNull('password_set_at')->count(),
                'en_corbeille' => $inLibrary(User::onlyTrashed())->count(),
                ...($range ? ['nouveaux_sur_la_periode' => $inPeriod(clone $users)->count()] : []),
            ],
            'demandes_de_compte' => [
                'total' => (int) $requests->sum(),
                'en_cours_de_traitement' => (int) collect(\App\Support\AccountRequestRules::OPEN_STATUSES)->sum(fn ($s) => $requests[$s] ?? 0),
                'par_statut' => $requests->all(),
            ],
            'documents' => ['total' => (int) $documents->sum(), 'par_statut' => $documents->all()],
            'bibliotheques' => $ids === null ? Library::count() : count($ids),
            'categories' => \App\Models\Category::count(),
            'auteurs' => \App\Models\Author::count(),
            'activite' => [
                'consultations' => (clone $consultations)->count(),
                'lecteurs_distincts' => (clone $consultations)->distinct()->count('user_id'),
                'questions_assistant_documentaire' => $inPeriod($ofDocuments(\App\Models\AiQuery::query()))->count(),
                'favoris' => $inPeriod($ofDocuments(\App\Models\Favorite::query()))->count(),
            ],
            'avis_utilisateurs' => ['total' => (int) $feedback->sum(), 'par_statut' => $feedback->all()],
            'signalements_de_probleme' => ['total' => (int) $reports->sum(), 'par_statut' => $reports->all()],
            'perimetre' => $this->perimeter($ids),
        ];
    }

    /** Comptes utilisateurs selon des critères (liste bornée, total réel). Admin seulement. */
    private function rechercherUtilisateurs(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "La liste des comptes est réservée à l'administrateur."];
        }

        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $query = User::query()->when($ids !== null, fn ($q) => $q->whereIn('library_id', $ids));
        $filters = [];

        if ($role = $this->choice($args, 'role', self::USER_ROLES)) {
            $query->where('role', $role);
            $filters['role'] = $role;
        }
        if ($name = $this->text($args, 'nom')) {
            $like = Like::contains($name);
            $query->where(fn ($q) => $q->where('name', 'like', $like)->orWhere('email', 'like', $like)->orWhere('matricule', 'like', $like));
            $filters['nom'] = $name;
        }
        if ($state = $this->choice($args, 'etat', ['actif', 'desactive', 'mot_de_passe_non_cree'])) {
            match ($state) {
                'actif' => $query->where('is_active', true),
                'desactive' => $query->where('is_active', false),
                'mot_de_passe_non_cree' => $query->whereNull('password_set_at'),
            };
            $filters['etat'] = $state;
        }
        if ($filiere = $this->text($args, 'filiere')) {
            $like = Like::contains($filiere);
            $query->where(fn ($q) => $q->where('filiere', 'like', $like)->orWhere('school', 'like', $like));
            $filters['filiere'] = $filiere;
        }
        if ($range = $this->dateRange($args)) {
            $query->whereBetween('created_at', $range);
            $filters['cree_entre'] = $this->local($range[0], 'd/m/Y') . ' et ' . $this->local($range[1], 'd/m/Y');
        }

        $total = (clone $query)->count();
        if ($total === 0) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => 'Aucun compte ne correspond dans les données disponibles.', 'perimetre' => $this->perimeter($ids)];
        }

        $people = $query->with('library:id,name')->latest()->orderByDesc('id')->limit(self::STAFF_LIMIT)->get();

        return [
            'trouve' => true,
            'total' => $total,
            'affiches' => $people->count(),
            'filtres' => $filters,
            'comptes' => $people->map(fn (User $u) => array_filter([
                'nom' => $u->name,
                'role' => $u->role,
                'email' => $u->email,
                'matricule' => $u->matricule,
                'filiere' => $u->filiere ?: $u->school,
                'niveau' => $u->niveau_detail,
                'bibliotheque' => $u->library?->name,
                'compte' => $u->is_active ? 'actif' : 'désactivé',
                'mot_de_passe_cree' => $u->password_set_at !== null,
                'compte_cree_le' => $this->local($u->created_at, 'd/m/Y'),
            ], fn ($v) => $v !== null && $v !== ''))->all(),
            'perimetre' => $this->perimeter($ids),
        ];
    }

    /**
     * Qui est en ligne MAINTENANT (jeton Sanctum valide utilisé il y a moins de ONLINE_MINUTES) et qui s'est
     * connecté sur la période, avec son état actuel. Une déconnexion supprime le jeton : une personne
     * connectée ce matin puis déconnectée n'est donc plus « en ligne ». Admin seulement.
     */
    private function utilisateursEnLigne(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "Les connexions des utilisateurs sont réservées à l'administrateur."];
        }

        $role = $this->choice($args, 'role', self::USER_ROLES);
        $name = $this->text($args, 'nom');
        $range = $this->dateRange($args) ?? $this->todayRange();
        $now = CarbonImmutable::now();
        $onlineSince = $now->subMinutes(self::ONLINE_MINUTES);

        // Personnes visées (comptes supprimés compris pour l'historique des connexions).
        $people = User::withTrashed()
            ->when($role, fn ($q) => $q->where('role', $role))
            ->when($name, fn ($q) => $q->where('name', 'like', Like::contains($name)));

        // Dernière requête authentifiée de chacun, sur ses jetons encore valides.
        $lastSeen = $this->validTokens()
            ->whereIn('tokenable_id', (clone $people)->select('id'))
            ->selectRaw('tokenable_id, MAX(last_used_at) as last_used')
            ->groupBy('tokenable_id')
            ->pluck('last_used', 'tokenable_id')
            ->map(fn ($at) => CarbonImmutable::parse($at));

        $sessions = ActivityLog::query()
            ->whereIn('action', self::SESSION_ACTIONS)
            ->whereBetween('created_at', $range)
            ->whereIn('user_id', (clone $people)->select('id'))
            ->orderBy('created_at')->orderBy('id')
            ->get(['user_id', 'action', 'created_at']);

        $ids = $sessions->pluck('user_id')->merge($lastSeen->keys())->unique()->values();
        $users = User::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'role', 'deleted_at'])->keyBy('id');
        $actions = ActivityLog::query()->whereBetween('created_at', $range)->whereIn('user_id', $sessions->pluck('user_id')->unique())
            ->selectRaw('user_id, COUNT(*) as total')->groupBy('user_id')->pluck('total', 'user_id');

        // Un jeton reste valable 30 jours sans déconnexion : une session restée ouverte un autre jour,
        // jamais réutilisée depuis, n'est pas une présence.
        $todayStart = $this->todayRange()[0];
        $state = function (int $id) use ($lastSeen, $onlineSince, $todayStart): string {
            $seen = $lastSeen[$id] ?? null;

            return match (true) {
                $seen === null, $seen->lt($todayStart) => 'déconnecté',
                $seen->gte($onlineSince) => 'en ligne',
                default => 'session ouverte mais inactive depuis ' . $this->local($seen, 'H:i'),
            };
        };
        $person = fn (int $id) => array_filter([
            'nom' => $users[$id]->name ?? 'Utilisateur inconnu',
            'role' => $users[$id]->role ?? null,
            'est_vous' => $id === $this->scope->userId ?: null,
            'compte_supprime' => isset($users[$id]) && $users[$id]->deleted_at ? true : null,
        ]);

        $online = $lastSeen->filter(fn (CarbonImmutable $at, $id) => $at->gte($onlineSince) && isset($users[$id]) && !$users[$id]->deleted_at)
            ->sortDesc()
            ->map(fn (CarbonImmutable $at, $id) => $person($id) + ['derniere_activite' => $this->local($at, 'H:i')])
            ->values();

        $connected = $sessions->groupBy('user_id')->map(fn ($items, $id) => $person($id) + array_filter([
            'connexions' => $items->where('action', 'connexion')->map(fn ($l) => $this->local($l->created_at, 'H:i'))->values()->all(),
            'deconnexions' => $items->where('action', 'deconnexion')->map(fn ($l) => $this->local($l->created_at, 'H:i'))->values()->all(),
            'etat_actuel' => $state($id),
            'actions_sur_la_periode' => (int) ($actions[$id] ?? 0),
        ]))->filter(fn ($p) => !empty($p['connexions']) || !empty($p['deconnexions']))->values();

        return [
            'trouve' => $online->isNotEmpty() || $connected->isNotEmpty(),
            'heure_actuelle' => $this->local($now, 'H:i'),
            'definitions' => "« en_ligne_maintenant » : session ouverte et activité dans les " . self::ONLINE_MINUTES . " dernières minutes. « connectes_sur_la_periode » : personnes qui se sont connectées sur la période, même si elles se sont déconnectées depuis (voir etat_actuel). Une personne absente de en_ligne_maintenant n'est PAS en ligne.",
            'filtres' => array_filter(['role' => $role, 'nom' => $name]),
            'en_ligne_maintenant' => ['total' => $online->count(), 'personnes' => $online->take(self::STAFF_LIMIT)->all()],
            'periode' => $this->periodLabel($range),
            'connectes_sur_la_periode' => [
                'total' => $connected->count(),
                'par_role' => $connected->countBy('role')->all(),
                'personnes' => $connected->take(self::STAFF_LIMIT)->all(),
            ],
        ];
    }

    /** Toutes les actions d'une personne nommée (tous types), groupées par personne si le nom en désigne plusieurs. Admin seulement. */
    private function historiqueUtilisateur(array $args): array
    {
        if (!$this->scope->isAdmin()) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "L'historique détaillé d'une personne est réservé à l'administrateur."];
        }

        $name = $this->text($args, 'nom');
        if ($name === null) {
            throw new InvalidToolArguments('Le nom de la personne est obligatoire.');
        }
        $role = $this->choice($args, 'role', self::USER_ROLES);
        $range = $this->dateRange($args);

        $matches = User::withTrashed()
            ->where('name', 'like', Like::contains($name))
            ->when($role, fn ($q) => $q->where('role', $role))
            ->orderBy('name')
            ->limit(self::PERSON_LIMIT + 1)
            ->get(['id', 'name', 'role', 'deleted_at']);

        $filters = array_filter(['nom' => $name, 'role' => $role, 'entre' => $range ? [$this->local($range[0]), $this->local($range[1])] : null]);

        if ($matches->isEmpty()) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => "Aucun compte ne correspond à « {$name} » dans les données disponibles."];
        }

        // Nom exact parmi plusieurs résultats (« Jean » / « Jean Dupont ») : on garde la personne nommée.
        $exact = $matches->filter(fn (User $u) => Str::ascii(mb_strtolower($u->name)) === Str::ascii(mb_strtolower($name)));
        $people = ($exact->isNotEmpty() ? $exact : $matches)->take(self::PERSON_LIMIT);

        $result = $people->map(function (User $u) use ($range) {
            $query = ActivityLog::query()->where('user_id', $u->id)->when($range, fn ($q) => $q->whereBetween('created_at', $range));
            $total = (clone $query)->count();
            $logs = $query->orderByDesc('created_at')->orderByDesc('id')->limit(self::LOG_LIMIT)->get();
            $byAction = (clone $query)->selectRaw('action, COUNT(*) as total')->groupBy('action')->orderByDesc('total')->pluck('total', 'action');

            return array_filter([
                'nom' => $u->name,
                'role' => $u->role,
                'compte_supprime' => $u->deleted_at ? true : null,
                'total_actions' => $total,
                'affichees' => $logs->count(),
                'par_type_action' => $byAction->mapWithKeys(fn ($n, $a) => [$this->actionLabel($a) => (int) $n])->all(),
                // Ordre chronologique : plus naturel pour raconter une journée.
                'actions' => $logs->reverse()->map(fn (ActivityLog $l) => array_filter([
                    'date' => $this->local($l->created_at, 'Y-m-d'),
                    'heure' => $this->local($l->created_at, 'H:i'),
                    'action' => $this->actionLabel($l->action),
                    'element' => $l->subject_label ?? ($l->description && !in_array($l->action, self::SESSION_ACTIONS, true) ? mb_substr($l->description, 0, 120) : null),
                    'modifications' => $this->compactChanges($l->changes),
                ]))->values()->all(),
            ], fn ($v) => $v !== null);
        })->values();

        return [
            'trouve' => true,
            'total' => (int) $result->sum('total_actions'),
            'plusieurs_personnes' => $people->count() > 1,
            'personnes_tronquees' => $matches->count() > self::PERSON_LIMIT,
            'periode' => $range ? $this->periodLabel($range) : 'tout l\'historique',
            'filtres' => $filters,
            'personnes' => $result->all(),
        ];
    }

    /**
     * Corbeille : documents et comptes supprimés (restaurables). Mêmes droits que la page Corbeille :
     * permission « voir_corbeille » et restriction de bibliothèque du compte connecté.
     */
    private function corbeille(array $args): array
    {
        $me = User::find($this->scope->userId);
        if (!$me?->hasPermission('voir_corbeille')) {
            return ['trouve' => false, 'hors_perimetre' => true, 'message' => "Vous n'avez pas la permission de consulter la corbeille."];
        }

        $kind = $this->choice($args, 'type_element', ['document', 'compte']);
        $name = $this->text($args, 'nom');

        // Qui a supprimé chaque élément : dernière entrée de suppression du journal.
        $deletedBy = fn (string $class, string $action, $ids) => ActivityLog::query()
            ->with(['user' => fn ($q) => $q->withTrashed()->select('id', 'name')])
            ->where('action', $action)->where('subject_type', (new $class())->getMorphClass())->whereIn('subject_id', $ids)
            ->orderBy('created_at')->orderBy('id')->get()
            ->keyBy('subject_id')
            ->map(fn (ActivityLog $l) => $l->user?->name);
        $when = fn ($at) => ['supprime_le' => $this->local($at, 'd/m/Y'), 'heure' => $this->local($at, 'H:i')];

        $result = ['trouve' => false, 'filtres' => array_filter(['type_element' => $kind, 'nom' => $name])];

        if ($kind !== 'compte') {
            $query = $me->restrictToManagedLibrary(Document::onlyTrashed())
                ->when($name, fn ($q) => $q->where('title', 'like', Like::contains($name)));
            $total = (clone $query)->count();
            $documents = $query->with(['library:id,name', 'category:id,name'])->orderByDesc('deleted_at')->orderByDesc('id')->limit(self::LIMIT)->get();
            $by = $deletedBy(Document::class, 'suppression_document', $documents->pluck('id'));

            $result['documents'] = [
                'total' => $total,
                'affiches' => $documents->count(),
                'liste' => $documents->map(fn (Document $d) => array_filter([
                    'titre' => $d->title,
                    'type' => $d->type,
                    'categorie' => $d->category?->name,
                    'bibliotheque' => $d->library?->name,
                    'statut_avant_suppression' => $d->status,
                    'supprime_par' => $by[$d->id] ?? null,
                ] + $when($d->deleted_at)))->all(),
            ];
            $result['trouve'] = $total > 0;
        }

        if ($kind !== 'document') {
            $query = $me->restrictToManagedLibrary(User::onlyTrashed())
                ->when($name, fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', Like::contains($name))->orWhere('email', 'like', Like::contains($name))));
            $total = (clone $query)->count();
            $accounts = $query->with('library:id,name')->orderByDesc('deleted_at')->orderByDesc('id')->limit(self::LIMIT)->get();
            $by = $deletedBy(User::class, 'suppression_utilisateur', $accounts->pluck('id'));

            $result['comptes'] = [
                'total' => $total,
                'affiches' => $accounts->count(),
                'liste' => $accounts->map(fn (User $u) => array_filter([
                    'nom' => $u->name,
                    'role' => $u->role,
                    'bibliotheque' => $u->library?->name,
                    'supprime_par' => $by[$u->id] ?? null,
                ] + $when($u->deleted_at)))->all(),
            ];
            $result['trouve'] = $result['trouve'] || $total > 0;
        }

        $result['total'] = ($result['documents']['total'] ?? 0) + ($result['comptes']['total'] ?? 0);
        if (!$result['trouve']) {
            $result['message'] = $name
                ? "Aucun élément correspondant à « {$name} » dans la corbeille."
                : 'La corbeille est vide' . ($kind ? ' pour ce type d\'élément' : '') . '.';
        }

        return $result;
    }

    /** Jetons d'API encore valides : non supprimés (une déconnexion les supprime) et non expirés. */
    private function validTokens(): Builder
    {
        $minutes = (int) config('sanctum.expiration');

        return \Laravel\Sanctum\PersonalAccessToken::query()
            ->where('tokenable_type', (new User())->getMorphClass())
            ->whereNotNull('last_used_at')
            ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->when($minutes > 0, fn ($q) => $q->where('created_at', '>', now()->subMinutes($minutes)));
    }

    private function actionLabel(string $action): string
    {
        return self::ACTION_LABELS[$action] ?? self::OWN_ACTION_LABELS[$action] ?? self::OTHER_ACTION_LABELS[$action] ?? Str::ucfirst(str_replace('_', ' ', $action));
    }

    private function todayRange(): array
    {
        $today = CarbonImmutable::now($this->timezone());

        return [$today->startOfDay()->utc(), $today->endOfDay()->utc()];
    }

    private function periodLabel(array $range): string
    {
        return $this->local($range[0], 'd/m/Y') === $this->local($range[1], 'd/m/Y')
            ? 'le ' . $this->local($range[0], 'd/m/Y')
            : 'du ' . $this->local($range[0], 'd/m/Y') . ' au ' . $this->local($range[1], 'd/m/Y');
    }

    private function aucuneDonnee(): array
    {
        return [
            'info' => "Aucune donnée n'a été consultée. Réponds seulement à une salutation ou présente ce que tu sais faire ; toute question sur les données doit passer par un outil.",
            'domaine' => $this->scope->isAdmin()
                ? "Administration de la bibliothèque : toutes les actions, l'historique et les mouvements."
                : 'Travail de bibliothécaire : gestion des livres et documents, historique du travail de gestion.',
            'capacites' => $this->scope->isAdmin() ? [
                'compter et répartir les documents', 'rechercher des documents', "consulter l'historique d'un document",
                'rechercher toutes les actions de gestion (documents, bibliothèques, comptes, permissions, corbeille) et qui les a faites',
                'lister les bibliothèques', 'lister les bibliothécaires (nombre, noms, date de création des comptes)',
                'consulter les mouvements des membres : consultations, connexions, questions IA, recherches, favoris',
                'dire qui est en ligne maintenant et qui s\'est connecté aujourd\'hui (ou un autre jour)',
                'retracer toutes les actions d\'une personne précise',
                'consulter votre propre historique (tout, aujourd\'hui ou une date)',
            ] : [
                'compter et répartir les livres et documents (par statut, type, catégorie)', 'rechercher un livre ou un document',
                "consulter l'historique d'un livre (ajout, modification, publication, archivage, suppression, restauration)",
                'retrouver le travail de gestion effectué (qui a fait quoi, quand)',
                'consulter votre propre historique de travail (tout, aujourd\'hui ou une date)',
            ],
        ];
    }

    // ------------------------------------------------------------------ journal d'audit

    private function searchLogs(array $args, array $allowedActions, ?string $element): array
    {
        [$ids, $error] = $this->libraryIds($this->text($args, 'bibliotheque'));
        if ($error) {
            return $error;
        }

        $query = ActivityLog::query()->whereIn('action', $allowedActions);
        $filters = [];

        // Périmètre : bibliothécaire = sa bibliothèque uniquement (les entrées sans bibliothèque sont exclues).
        if ($ids !== null) {
            $query->whereIn('library_id', $ids);
        }

        if ($action = $this->choice($args, 'action', $allowedActions)) {
            $query->where('action', $action);
            $filters['action'] = $action;
        }
        if ($type = $this->choice($args, 'type_element', array_keys(self::ELEMENT_TYPES))) {
            $query->where('subject_type', self::ELEMENT_TYPES[$type]);
            $filters['type_element'] = $type;
        }
        if ($element) {
            $query->where('subject_label', 'like', Like::contains($element));
            $filters['element'] = $element;
        }
        if ($person = $this->text($args, 'utilisateur')) {
            $query->whereHas('user', fn ($q) => $q->where('name', 'like', Like::contains($person)));
            $filters['utilisateur'] = $person;
        }
        if ($range = $this->dateRange($args)) {
            $query->whereBetween('created_at', $range);
            $filters['entre'] = [$this->local($range[0]), $this->local($range[1])];
        }

        $total = (clone $query)->count();
        $logs = $query->with(['user:id,name,role', 'library:id,name'])->orderByDesc('created_at')->orderByDesc('id')->limit(self::LOG_LIMIT)->get();

        if ($logs->isEmpty()) {
            return ['trouve' => false, 'total' => 0, 'filtres' => $filters, 'message' => 'Aucune action trouvée dans les données disponibles.', 'perimetre' => $this->perimeter($ids)];
        }

        $elements = $logs->map(fn (ActivityLog $l) => $l->subject_type . '#' . $l->subject_id)->unique();

        return [
            'trouve' => true,
            'total' => $total,
            'affiches' => $logs->count(),
            'actions' => $logs->map(fn (ActivityLog $l) => [
                'action' => self::ACTION_LABELS[$l->action] ?? $l->action,
                'element' => $l->subject_label ?? $l->description,
                'nature_element' => array_search($l->subject_type, self::ELEMENT_TYPES, true) ?: null,
                'effectuee_par' => $l->user?->name ?? 'Utilisateur inconnu ou supprimé',
                'role_auteur' => $l->user?->role,
                'bibliotheque' => $l->library?->name,
                'date' => $this->local($l->created_at, 'Y-m-d'),
                'heure' => $this->local($l->created_at, 'H:i'),
                'modifications' => $this->compactChanges($l->changes),
            ])->all(),
            'plusieurs_elements_differents' => $elements->count() > 1,
            'filtres' => $filters,
            'perimetre' => $this->perimeter($ids),
        ];
    }

    private function compactChanges(?array $changes): ?array
    {
        if (!$changes) {
            return null;
        }

        $cut = fn ($value) => is_array($value) ? implode(', ', $value) : ($value === null ? null : mb_substr((string) $value, 0, 120));

        return collect($changes)->map(fn ($c) => ['avant' => $cut($c['before'] ?? null), 'apres' => $cut($c['after'] ?? null)])->all();
    }

    private function allowedActions(): array
    {
        $actions = [...self::DOCUMENT_ACTIONS, ...self::LIBRARY_ACTIONS, ...self::USER_ACTIONS];

        return $this->scope->isAdmin() ? [...$actions, ...self::ADMIN_ONLY_ACTIONS] : $actions;
    }

    // ------------------------------------------------------------------ périmètre et filtres

    /**
     * @return array{0: ?array<int>, 1: ?array}  [identifiants de bibliothèque à imposer (null = toutes), erreur]
     */
    private function libraryIds(?string $name): array
    {
        if ($this->scope->isGlobal()) {
            if ($name === null) {
                return [null, null];
            }
            $ids = Library::query()->where('name', 'like', Like::contains($name))->pluck('id')->all();

            return $ids ? [$ids, null] : [null, ['trouve' => false, 'total' => 0, 'message' => "Aucune bibliothèque ne correspond à « {$name} » dans les données disponibles."]];
        }

        // Bibliothécaire : sa bibliothèque, toujours. Une autre bibliothèque demandée = aucune donnée.
        if ($name !== null && !$this->sameLibrary($name)) {
            return [null, $this->outOfScope()];
        }

        return [[$this->scope->libraryId], null];
    }

    private function sameLibrary(string $name): bool
    {
        $norm = fn (string $v) => Str::ascii(mb_strtolower(trim($v)));
        $own = $norm((string) $this->scope->libraryName);
        $asked = $norm($name);

        return $asked !== '' && ($own === $asked || str_contains($own, $asked) || str_contains($asked, $own));
    }

    private function outOfScope(): array
    {
        return [
            'trouve' => false,
            'hors_perimetre' => true,
            'message' => "Cette bibliothèque est hors de votre périmètre : vous ne pouvez consulter que les données de « {$this->scope->libraryName} ».",
        ];
    }

    private function perimeter(?array $ids): string
    {
        if (!$this->scope->isGlobal()) {
            return "Bibliothèque « {$this->scope->libraryName} »";
        }

        return $ids === null ? 'Toutes les bibliothèques' : Library::whereIn('id', $ids)->pluck('name')->implode(', ');
    }

    private function documents(?array $ids): Builder
    {
        return Document::query()->when($ids !== null, fn ($q) => $q->whereIn('documents.library_id', $ids));
    }

    /** Applique les critères communs ; retourne la liste des critères réellement appliqués. */
    private function applyDocumentFilters(Builder $query, array $args, bool $withStatus): array
    {
        $applied = [];

        if ($title = $this->text($args, 'titre')) {
            $query->where('documents.title', 'like', Like::contains($title));
            $applied['titre'] = $title;
        }
        if ($type = $this->text($args, 'type')) {
            // « livres », « mémoires », « thèses » : le pluriel ne doit pas empêcher de trouver « Livre ».
            $singular = mb_strlen($type) > 3 ? preg_replace('/[sx]$/u', '', $type) : $type;
            $query->where('documents.type', 'like', Like::contains($singular));
            $applied['type'] = $type;
        }
        if ($subject = $this->text($args, 'sujet')) {
            $like = Like::contains($subject);
            $query->where(fn ($q) => $q
                ->where('documents.title', 'like', $like)
                ->orWhere('documents.subtitle', 'like', $like)
                ->orWhere('documents.abstract', 'like', $like)
                ->orWhere('documents.keywords', 'like', $like)
                ->orWhereHas('category', fn ($c) => $c->where('name', 'like', $like))
                ->orWhereHas('authors', fn ($a) => $a->where('name', 'like', $like)));
            $applied['sujet'] = $subject;
        }
        if ($category = $this->text($args, 'categorie')) {
            $query->whereHas('category', fn ($q) => $q->where('name', 'like', Like::contains($category)));
            $applied['categorie'] = $category;
        }
        if ($withStatus && ($status = $this->choice($args, 'statut', self::STATUSES))) {
            $query->where('documents.status', $status);
            $applied['statut'] = $status;
        }

        return $applied;
    }

    // ------------------------------------------------------------------ validation des arguments

    private function text(array $args, string $key): ?string
    {
        $value = $args[$key] ?? null;

        if ($value === null || $value === '') {
            return null;
        }
        if (!is_string($value) && !is_numeric($value)) {
            throw new InvalidToolArguments("« {$key} » doit être un texte.");
        }

        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, 120);
    }

    private function choice(array $args, string $key, array $allowed): ?string
    {
        $value = $this->text($args, $key);

        if ($value === null) {
            return null;
        }
        if (!in_array($value, $allowed, true)) {
            throw new InvalidToolArguments("Valeur invalide pour « {$key} » : {$value}. Valeurs possibles : " . implode(', ', $allowed) . '.');
        }

        return $value;
    }

    private function timezone(): string
    {
        return config('app.display_timezone', 'Indian/Antananarivo');
    }

    private function parseDate(array $args, string $key): ?CarbonImmutable
    {
        $value = $this->text($args, $key);

        if ($value === null) {
            return null;
        }

        $date = preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? CarbonImmutable::createFromFormat('!Y-m-d', $value, $this->timezone()) : false;

        if (!$date || $date->format('Y-m-d') !== $value) {
            throw new InvalidToolArguments("« {$key} » doit être une date valide au format AAAA-MM-JJ.");
        }

        return $date;
    }

    /** Période en UTC (les jours sont ceux du fuseau local de l'application). */
    private function dateRange(array $args): ?array
    {
        $day = $this->parseDate($args, 'date');
        $from = $this->parseDate($args, 'date_debut');
        $to = $this->parseDate($args, 'date_fin');

        if ($day) {
            return [$day->startOfDay()->utc(), $day->endOfDay()->utc()];
        }
        if ($from || $to) {
            $start = ($from ?? CarbonImmutable::create(2000, 1, 1, 0, 0, 0, $this->timezone()))->startOfDay()->utc();
            $end = ($to ?? CarbonImmutable::now($this->timezone()))->endOfDay()->utc();

            if ($start->gt($end)) {
                throw new InvalidToolArguments('« date_debut » doit précéder « date_fin ».');
            }

            return [$start, $end];
        }

        return null;
    }

    private function local($date, string $format = 'Y-m-d H:i'): string
    {
        return CarbonImmutable::parse($date)->setTimezone($this->timezone())->format($format);
    }
}

// Arguments d'outil invalides : le message est renvoyé à Gemini pour qu'il corrige son appel.
final class InvalidToolArguments extends \InvalidArgumentException
{
}
