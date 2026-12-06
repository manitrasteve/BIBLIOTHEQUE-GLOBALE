<?php

use App\Models\ActivityLog;
use App\Models\Author;
use App\Models\Category;
use App\Models\Document;
use App\Models\Library;
use App\Models\User;
use App\Services\ActivityLogService;
use App\Services\Assistant\AssistantAccessException;
use App\Services\Assistant\AssistantScope;
use App\Services\Assistant\AssistantTools;
use Illuminate\Support\Facades\Storage;

function toolsWorld(): object
{
    $a = Library::factory()->create(['name' => 'Bibliothèque Centrale']);
    $b = Library::factory()->create(['name' => 'Bibliothèque Nord']);
    $info = Category::factory()->create(['name' => 'Informatique']);
    $droit = Category::factory()->create(['name' => 'Droit']);
    $admin = User::factory()->create(['role' => 'administrateur', 'is_active' => true, 'name' => 'Admin Un']);
    $librarianA = User::factory()->create(['role' => 'bibliothecaire', 'is_active' => true, 'library_id' => $a->id, 'name' => 'Jean Dupont']);
    $librarianB = User::factory()->create(['role' => 'bibliothecaire', 'is_active' => true, 'library_id' => $b->id, 'name' => 'Paul Andria']);

    $mk = fn (Library $lib, array $attrs = []) => Document::factory()->create(array_merge(['library_id' => $lib->id, 'category_id' => $info->id, 'status' => 'publie', 'created_by' => $librarianA->id], $attrs));
    $algo = $mk($a, ['title' => 'Algorithmique avancée', 'type' => 'livre']);
    $mk($a, ['title' => 'Structures de données', 'type' => 'Livre', 'status' => 'brouillon']);
    $mk($a, ['title' => 'Droit civil', 'type' => 'memoire', 'category_id' => $droit->id, 'status' => 'archive']);
    $mk($b, ['title' => 'Algèbre linéaire', 'type' => 'Mémoire', 'created_by' => $librarianB->id]);
    $mk($b, ['title' => 'Physique nucléaire secrète', 'type' => 'these', 'status' => 'brouillon']);
    $mk($a, ['title' => 'Supprimé', 'status' => 'publie'])->delete();

    return (object) compact('a', 'b', 'admin', 'librarianA', 'librarianB', 'algo', 'info', 'droit');
}

function toolsFor(User $user): AssistantTools
{
    return new AssistantTools(AssistantScope::for($user));
}

// ---------- Périmètre ----------

test('le périmètre vient de l\'utilisateur authentifié et refuse les autres profils', function () {
    $w = toolsWorld();

    // Bibliothèque Numérique Globale : administrateur ET bibliothécaire ont un périmètre global (libraryId null).
    expect(AssistantScope::for($w->admin)->libraryId)->toBeNull()
        ->and(AssistantScope::for($w->librarianA)->libraryId)->toBeNull();

    // Un bibliothécaire sans bibliothèque est désormais un compte global valide (plus jamais refusé pour ce motif).
    expect(AssistantScope::for(User::factory()->create(['role' => 'bibliothecaire', 'is_active' => true, 'library_id' => null]))->libraryId)->toBeNull();

    foreach ([
        User::factory()->create(['role' => 'etudiant', 'is_active' => true]),
        User::factory()->create(['role' => 'bibliothecaire', 'is_active' => false, 'library_id' => $w->a->id]),
    ] as $denied) {
        expect(fn () => AssistantScope::for($denied))->toThrow(AssistantAccessException::class);
    }
});

test('un bibliothécaire peut désormais lire toutes les bibliothèques, comme un administrateur (Bibliothèque Numérique Globale)', function () {
    $w = toolsWorld();
    $tools = toolsFor($w->librarianA);

    // Comme l'administrateur : toutes les bibliothèques par défaut, sans filtre.
    expect($tools->run('compter_documents', [])['total'])->toBe(5);

    // Nom d'une autre bibliothèque : trouve désormais ses données (plus de « hors_perimetre »).
    $nord = $tools->run('compter_documents', ['bibliotheque' => 'Bibliothèque Nord']);
    expect($nord['total'])->toBe(2)->and($nord)->not->toHaveKey('hors_perimetre');

    expect($tools->run('repartition_documents', ['par' => 'bibliotheque'])['repartition'])->not->toBeEmpty();
    expect(json_encode($tools->run('rechercher_bibliotheques', ['nom' => 'Nord'])))->toContain('Nord"');

    // Un document d'une autre bibliothèque est désormais trouvable.
    $search = $tools->run('rechercher_documents', ['titre' => 'nucléaire']);
    expect($search['trouve'])->toBeTrue()->and($search['documents'][0]['bibliotheque'])->toBe('Bibliothèque Nord');

    // Les identifiants injectés restent sans effet (invariant de sécurité conservé), même si le périmètre est déjà global.
    $injected = $tools->run('compter_documents', ['library_id' => $w->b->id, 'user_id' => $w->admin->id]);
    expect($injected['total'])->toBe(5);
});

test('l\'administrateur voit toutes les bibliothèques et peut cibler l\'une d\'elles', function () {
    $w = toolsWorld();
    $tools = toolsFor($w->admin);

    expect($tools->run('compter_documents', [])['total'])->toBe(5)
        ->and($tools->run('compter_documents', ['bibliotheque' => 'Nord'])['total'])->toBe(2)
        ->and($tools->run('compter_documents', ['bibliotheque' => 'Inconnue'])['trouve'])->toBeFalse()
        ->and($tools->run('rechercher_bibliotheques', [])['total'])->toBe(2);
});

// ---------- Comptages ----------

test('les comptages par statut, type et catégorie viennent de la base et fusionnent les variantes de type', function () {
    $w = toolsWorld();
    $tools = toolsFor($w->admin);

    expect($tools->run('compter_documents', ['statut' => 'publie'])['total'])->toBe(2)
        ->and($tools->run('compter_documents', ['statut' => 'brouillon'])['total'])->toBe(2)
        ->and($tools->run('compter_documents', ['categorie' => 'informatique'])['total'])->toBe(4)
        ->and($tools->run('compter_documents', ['type' => 'livre'])['total'])->toBe(2);

    $types = collect($tools->run('repartition_documents', ['par' => 'type'])['repartition'])->pluck('nombre', 'libelle')->all();
    expect($types)->toBe(['Livre' => 2, 'Mémoire' => 2, 'Thèse' => 1]);

    $categories = collect($tools->run('repartition_documents', ['par' => 'categorie'])['repartition'])->pluck('nombre', 'libelle')->all();
    expect($categories)->toBe(['Informatique' => 4, 'Droit' => 1]);

    $libraries = collect($tools->run('repartition_documents', ['par' => 'bibliotheque'])['repartition'])->pluck('nombre', 'libelle')->all();
    expect($libraries)->toBe(['Bibliothèque Centrale' => 3, 'Bibliothèque Nord' => 2]);

    // Un bibliothécaire peut désormais regrouper par bibliothèque (Bibliothèque Numérique Globale).
    $byLibrary = collect(toolsFor($w->librarianA)->run('repartition_documents', ['par' => 'bibliotheque'])['repartition'])->pluck('nombre', 'libelle')->all();
    expect($byLibrary)->toBe(['Bibliothèque Centrale' => 3, 'Bibliothèque Nord' => 2]);
});

// ---------- Recherche de documents ----------

test('la recherche de documents filtre par titre, auteur, statut et jour (fuseau local) et borne les résultats', function () {
    $w = toolsWorld();
    $author = Author::factory()->create(['name' => 'Rakoto Jean']);
    $w->algo->authors()->attach($author->id);
    $w->algo->forceFill(['created_at' => '2026-04-12 22:30:00'])->save(); // UTC → 13/04 01:30 à Madagascar
    $tools = toolsFor($w->admin);

    $byTitle = $tools->run('rechercher_documents', ['titre' => 'ALGO']);
    // Recherche partielle et insensible à la casse : « ALGO » trouve « Algorithmique… » (pas « Algèbre… »).
    expect($byTitle['total'])->toBe(1)->and($byTitle['documents'][0]['titre'])->toBe('Algorithmique avancée');
    expect($tools->run('rechercher_documents', ['titre' => 'alg'])['total'])->toBe(2);
    expect($tools->run('rechercher_documents', ['titre' => 'algorithmique'])['documents'][0])->toMatchArray([
        'titre' => 'Algorithmique avancée', 'categorie' => 'Informatique', 'bibliotheque' => 'Bibliothèque Centrale', 'statut' => 'publie', 'ajoute_par' => 'Jean Dupont', 'ajoute_le' => '2026-04-13 01:30',
    ]);
    expect($tools->run('rechercher_documents', ['auteur' => 'rakoto'])['total'])->toBe(1)
        ->and($tools->run('rechercher_documents', ['statut' => 'archive', 'categorie' => 'Droit'])['total'])->toBe(1)
        // Le jour se calcule à l'heure de Madagascar, pas en UTC.
        ->and($tools->run('rechercher_documents', ['titre' => 'algorithmique', 'date' => '2026-04-13'])['total'])->toBe(1)
        ->and($tools->run('rechercher_documents', ['titre' => 'algorithmique', 'date' => '2026-04-12'])['trouve'])->toBeFalse()
        ->and($tools->run('rechercher_documents', ['titre' => 'algorithmique', 'date_debut' => '2026-04-01', 'date_fin' => '2026-04-30'])['total'])->toBe(1)
        ->and($tools->run('rechercher_documents', ['titre' => 'Supprimé'])['trouve'])->toBeFalse(); // corbeille exclue

    // Résultats bornés, mais le total réel est indiqué.
    Document::factory()->count(20)->create(['library_id' => $w->a->id, 'title' => 'Lot de test', 'status' => 'publie']);
    $lot = $tools->run('rechercher_documents', ['titre' => 'Lot de test']);
    expect($lot['total'])->toBe(20)->and($lot['affiches'])->toBe(15)->and($lot['documents'])->toHaveCount(15);
});

// ---------- Historique et journal d'audit ----------

test('l\'historique d\'un document indique qui, quoi, quand, dans quelle bibliothèque et les modifications', function () {
    $w = toolsWorld();
    $this->travelTo('2026-04-12 11:30:00'); // UTC → 14:30 à Madagascar
    ActivityLogService::log($w->librarianA->id, 'modification_document', $w->algo->title, $w->algo, ['title' => ['before' => 'Algo', 'after' => 'Algorithmique avancée']]);
    $this->travelTo('2026-04-13 08:00:00');
    ActivityLogService::log($w->admin->id, 'publication_document', $w->algo->title, $w->algo, ['status' => ['before' => 'brouillon', 'after' => 'publie']]);

    $result = toolsFor($w->admin)->run('historique_document', ['titre' => 'algorithmique']);

    expect($result['total'])->toBe(2)->and($result['plusieurs_elements_differents'])->toBeFalse();
    expect($result['actions'][0])->toMatchArray(['action' => 'Document publié', 'effectuee_par' => 'Admin Un', 'role_auteur' => 'administrateur', 'bibliotheque' => 'Bibliothèque Centrale', 'date' => '2026-04-13', 'heure' => '11:00'])
        ->and($result['actions'][1])->toMatchArray(['action' => 'Document modifié', 'effectuee_par' => 'Jean Dupont', 'date' => '2026-04-12', 'heure' => '14:30'])
        ->and($result['actions'][1]['modifications'])->toBe(['title' => ['avant' => 'Algo', 'apres' => 'Algorithmique avancée']]);

    // « Qui a modifié le livre X le 12/04/2026 ? »
    $onDay = toolsFor($w->admin)->run('historique_document', ['titre' => 'algorithmique', 'action' => 'modification_document', 'date' => '2026-04-12']);
    expect($onDay['total'])->toBe(1)->and($onDay['actions'][0]['effectuee_par'])->toBe('Jean Dupont');
    expect(toolsFor($w->admin)->run('historique_document', ['titre' => 'algorithmique', 'action' => 'modification_document', 'date' => '2026-04-11'])['trouve'])->toBeFalse();
});

test('l\'historique d\'un document supprimé définitivement reste consultable ; deux documents proches sont signalés', function () {
    $w = toolsWorld();
    $gone = Document::factory()->create(['library_id' => $w->a->id, 'title' => 'Ancien rapport']);
    ActivityLogService::log($w->admin->id, 'suppression_definitive_document', $gone->title, $gone);
    $gone->forceDelete();
    ActivityLogService::log($w->admin->id, 'creation_document', 'Rapport 2024', Document::factory()->create(['library_id' => $w->a->id, 'title' => 'Rapport 2024']));

    $tools = toolsFor($w->librarianA);
    expect($tools->run('historique_document', ['titre' => 'Ancien rapport'])['actions'][0])->toMatchArray(['action' => 'Document supprimé définitivement', 'element' => 'Ancien rapport'])
        ->and($tools->run('historique_document', ['titre' => 'rapport'])['plusieurs_elements_differents'])->toBeTrue();
});

test('les actions personnelles des membres et les actions réservées à l\'administrateur ne sont jamais exposées au bibliothécaire', function () {
    $w = toolsWorld();
    $student = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'library_id' => $w->a->id, 'name' => 'Etudiant Secret']);
    ActivityLogService::log($student->id, 'connexion', 'Connexion');
    ActivityLogService::log($student->id, 'consultation_document', $w->algo->title, $w->algo);
    ActivityLogService::log($student->id, 'question_ia', 'Question privée', $w->algo);
    ActivityLogService::log($w->admin->id, 'permissions_modifiees', 'Permissions de Jean', $w->librarianA);
    ActivityLogService::log($w->admin->id, 'vidage_corbeille', 'Corbeille vidée');
    ActivityLogService::log($w->admin->id, 'creation_compte', 'Nouveau compte', $student);

    $forLibrarian = toolsFor($w->librarianA)->run('rechercher_actions', []);
    expect(collect($forLibrarian['actions'])->pluck('action')->all())->toBe(['Compte créé']);
    expect(json_encode($forLibrarian))->not->toContain('Question privée')->not->toContain('Permissions');

    // Une action réservée à l'administrateur est refusée comme critère.
    expect(toolsFor($w->librarianA)->run('rechercher_actions', ['action' => 'permissions_modifiees'])['erreur'])->toContain('Valeur invalide');

    $forAdmin = collect(toolsFor($w->admin)->run('rechercher_actions', [])['actions'])->pluck('action')->all();
    expect($forAdmin)->toContain('Permissions modifiées')->toContain('Corbeille vidée')->toContain('Compte créé')
        ->not->toContain('Question à l\'IA')->and(collect($forAdmin)->contains(fn ($a) => str_contains($a, 'Connexion')))->toBeFalse();
});

test('les actions d\'un utilisateur, d\'une bibliothèque et les créations de comptes sont retrouvables', function () {
    $w = toolsWorld();
    $this->travelTo('2026-09-20 09:00:00');
    ActivityLogService::log($w->librarianA->id, 'creation_document', 'Livre du jour', $w->algo);
    ActivityLogService::log($w->admin->id, 'creation_bibliotheque', $w->b->name, $w->b);
    ActivityLogService::log($w->admin->id, 'modification_bibliotheque', $w->b->name, $w->b, ['name' => ['before' => 'Nord', 'after' => 'Bibliothèque Nord']]);
    ActivityLogService::log($w->admin->id, 'creation_compte', 'Rabe Jean — etudiant', User::factory()->create(['role' => 'etudiant', 'name' => 'Rabe Jean', 'library_id' => $w->a->id]));
    $tools = toolsFor($w->admin);

    // « Quelles actions le bibliothécaire Jean a-t-il effectuées aujourd'hui ? »
    expect($tools->run('rechercher_actions', ['utilisateur' => 'jean dupont', 'date' => '2026-09-20'])['total'])->toBe(1);
    // « Quelle bibliothèque a été créée / modifiée récemment ? »
    expect($tools->run('rechercher_actions', ['action' => 'creation_bibliotheque'])['actions'][0]['element'])->toBe('Bibliothèque Nord')
        ->and($tools->run('rechercher_actions', ['type_element' => 'bibliotheque', 'element' => 'Nord'])['total'])->toBe(2);
    // « Qui a créé cet utilisateur ? »
    $creation = $tools->run('rechercher_actions', ['action' => 'creation_compte', 'element' => 'Rabe'])['actions'][0];
    expect($creation)->toMatchArray(['effectuee_par' => 'Admin Un', 'nature_element' => 'compte']);
    // Un bibliothécaire de la bibliothèque B voit désormais aussi les actions de la bibliothèque A.
    expect(toolsFor($w->librarianB)->run('rechercher_actions', ['utilisateur' => 'jean dupont'])['total'])->toBe(1);
});

// ---------- Robustesse ----------

test('les arguments invalides renvoient une erreur explicite sans lever d\'exception ni fuiter de données', function () {
    $tools = toolsFor(toolsWorld()->admin);

    expect($tools->run('rechercher_actions', ['date' => '12/04/2026'])['erreur'])->toContain('AAAA-MM-JJ')
        ->and($tools->run('rechercher_actions', ['date' => '2026-02-31'])['erreur'])->toContain('date valide')
        ->and($tools->run('rechercher_actions', ['date_debut' => '2026-05-01', 'date_fin' => '2026-04-01'])['erreur'])->toContain('précéder')
        ->and($tools->run('compter_documents', ['statut' => 'supprimé'])['erreur'])->toContain('Valeur invalide')
        ->and($tools->run('repartition_documents', [])['erreur'])->toContain('obligatoire')
        ->and($tools->run('historique_document', [])['erreur'])->toContain('obligatoire')
        ->and($tools->run('supprimer_tout', ['x' => 1])['erreur'])->toContain('inconnu')
        ->and($tools->run('compter_documents', ['titre' => ['tableau']])['erreur'])->toContain('texte');

    // Injection SQL : traitée comme du simple texte (requêtes paramétrées).
    expect($tools->run('rechercher_documents', ['titre' => "'; DROP TABLE documents; --"])['trouve'])->toBeFalse();
    expect(Document::count())->toBeGreaterThan(0);
});

test('les outils sont en lecture seule : aucune donnée n\'est modifiée ni journalisée', function () {
    $w = toolsWorld();
    $logs = ActivityLog::count();
    $documents = Document::withTrashed()->count();
    $tools = toolsFor($w->admin);

    foreach (['compter_documents', 'repartition_documents', 'rechercher_documents', 'historique_document', 'rechercher_actions', 'rechercher_bibliotheques', 'lister_bibliothecaires', 'mon_historique', 'aucune_donnee_necessaire'] as $tool) {
        $tools->run($tool, ['par' => 'type', 'titre' => 'Algo']);
    }

    expect(ActivityLog::count())->toBe($logs)->and(Document::withTrashed()->count())->toBe($documents);
});

test('les déclarations d\'outils : le bibliothécaire a désormais le même périmètre que l\'admin, mais pas ses actions réservées (Bibliothèque Numérique Globale)', function () {
    $w = toolsWorld();
    $adminNames = collect(toolsFor($w->admin)->declarations())->pluck('name')->all();
    $librarianDeclarations = collect(toolsFor($w->librarianA)->declarations());

    expect($adminNames)->toBe(['compter_documents', 'repartition_documents', 'rechercher_documents', 'historique_document', 'rechercher_actions', 'rechercher_bibliotheques', 'lister_bibliothecaires', 'mon_historique', 'rechercher_activite_membres', 'resume_activite', 'statistiques_bibliotheque', 'rechercher_utilisateurs', 'utilisateurs_en_ligne', 'historique_utilisateur', 'corbeille', 'aucune_donnee_necessaire', 'question_hors_domaine']);
    expect(json_encode(toolsFor($w->admin)->declarations()))->toContain('"bibliotheque"')->toContain('permissions_modifiees');
    // Le bibliothécaire a désormais aussi le paramètre « bibliotheque » (compte global)...
    expect(json_encode($librarianDeclarations->all()))->toContain('"bibliotheque"')
        // ... mais jamais les actions réservées à l'administrateur (RBAC, inchangé).
        ->not->toContain('permissions_modifiees')->not->toContain('vidage_corbeille')
        // ... ni l'outil de mouvements des membres (réservé à l'administrateur).
        ->not->toContain('rechercher_activite_membres');
    expect($librarianDeclarations->pluck('name')->all())->not->toContain('rechercher_activite_membres');
    // Aucun paramètre ne permet de fournir un identifiant, pour aucun rôle.
    expect(json_encode(toolsFor($w->admin)->declarations()))->not->toContain('library_id')->not->toContain('user_id');
    expect(json_encode($librarianDeclarations->all()))->not->toContain('library_id')->not->toContain('user_id');
});

// ---------- Mouvements des membres (administrateur uniquement) ----------

test('l\'administrateur consulte les mouvements des membres ; le bibliothécaire n\'y a pas accès', function () {
    $w = toolsWorld();

    $membre = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Rakoto', 'library_id' => $w->a->id]);

    // Mouvements variés d'un membre (consultation, question IA, recherche, favori, connexion).
    ActivityLogService::log($membre->id, 'consultation_document', $w->algo->title, $w->algo);
    ActivityLogService::log($membre->id, 'question_ia', 'Quel est le sujet ?', $w->algo);
    ActivityLogService::log($membre->id, 'ajout_favori', $w->algo->title, $w->algo);
    ActivityLogService::log($membre->id, 'recherche', 'algorithmique');
    ActivityLogService::log($membre->id, 'connexion');

    // Admin : total, détail par type de mouvement et liste.
    $all = toolsFor($w->admin)->run('rechercher_activite_membres', []);
    expect($all['trouve'])->toBeTrue()
        ->and($all['total'])->toBe(5)
        ->and($all['par_type_mouvement'])->toHaveKey("Consultation d'un document")
        ->and(collect($all['mouvements'])->pluck('membre'))->toContain('Koto Rakoto');

    // Filtre par type de mouvement.
    $consult = toolsFor($w->admin)->run('rechercher_activite_membres', ['type_mouvement' => 'consultation_document']);
    expect($consult['total'])->toBe(1)
        ->and($consult['mouvements'][0]['element'])->toBe($w->algo->title);

    // Filtre par membre.
    expect(toolsFor($w->admin)->run('rechercher_activite_membres', ['membre' => 'Koto'])['total'])->toBe(5);

    // Bibliothécaire : outil absent des déclarations ET garde défensive à l'exécution.
    $guard = toolsFor($w->librarianA)->run('rechercher_activite_membres', []);
    expect($guard)->toHaveKey('hors_perimetre')
        ->and($guard['hors_perimetre'])->toBeTrue();
});

test('« avons-nous des livres … ? » : recherche par sujet dans le fonds, pluriel accepté, fichier vérifié dans le stockage', function () {
    Storage::fake('local');
    $w = toolsWorld();
    $w->algo->update(['file_path' => 'documents/algo.pdf']);
    Storage::disk('local')->put('documents/algo.pdf', 'pdf');

    // Sujet : trouvé via la catégorie « Informatique », sans connaître le titre ; « livres » au pluriel.
    $result = toolsFor($w->librarianA)->run('rechercher_documents', ['sujet' => 'informatique', 'type' => 'livres']);
    expect($result['trouve'])->toBeTrue()->and($result['total'])->toBe(2)
        ->and(collect($result['documents'])->pluck('titre')->sort()->values()->all())->toBe(['Algorithmique avancée', 'Structures de données'])
        ->and(collect($result['documents'])->firstWhere('titre', 'Algorithmique avancée')['fichier_disponible'])->toBeTrue()
        ->and(collect($result['documents'])->firstWhere('titre', 'Structures de données')['fichier_disponible'])->toBeFalse();

    // Sujet absent du fonds : réponse « non trouvé », jamais inventée.
    $none = toolsFor($w->admin)->run('rechercher_documents', ['sujet' => 'astronomie']);
    expect($none['trouve'])->toBeFalse()->and($none['total'])->toBe(0);
});

test('mouvements des membres : les connexions et recherches du personnel ne sont pas comptées', function () {
    $w = toolsWorld();
    $membre = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Rakoto']);
    $parti = User::factory()->create(['role' => 'chercheur', 'is_active' => true, 'name' => 'Membre Parti']);

    ActivityLogService::log($membre->id, 'connexion');
    ActivityLogService::log($parti->id, 'recherche', 'cloud');
    $parti->delete(); // compte supprimé : son activité reste celle d'un membre
    ActivityLogService::log($w->admin->id, 'connexion');
    ActivityLogService::log($w->librarianA->id, 'connexion');
    ActivityLogService::log($w->librarianA->id, 'recherche', 'algorithmique');

    $all = toolsFor($w->admin)->run('rechercher_activite_membres', []);

    expect($all['total'])->toBe(2)
        ->and(collect($all['mouvements'])->pluck('membre')->all())->toEqualCanonicalizing(['Koto Rakoto', 'Utilisateur inconnu ou supprimé'])
        ->and(toolsFor($w->admin)->run('rechercher_activite_membres', ['type_mouvement' => 'connexion'])['total'])->toBe(1);
});

test('résumé d’activité : gestion, membres et connexions du personnel de la journée, déjà comptés', function () {
    $w = toolsWorld();
    $membre = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Rakoto']);

    ActivityLogService::log($membre->id, 'connexion');
    ActivityLogService::log($membre->id, 'consultation_document', $w->algo->title, $w->algo);
    ActivityLogService::log($membre->id, 'consultation_document', $w->algo->title, $w->algo);
    ActivityLogService::log($w->librarianA->id, 'connexion');
    ActivityLogService::log($w->librarianA->id, 'publication_document', $w->algo->title, $w->algo);
    $old = ActivityLogService::log($membre->id, 'recherche', 'hier');
    ActivityLog::query()->latest('id')->first()->update(['created_at' => now()->subDays(2)]);

    $r = toolsFor($w->admin)->run('resume_activite', []);

    expect($r['trouve'])->toBeTrue()->and($r['total'])->toBe(5)
        ->and($r['gestion']['total'])->toBe(1)
        ->and($r['gestion']['detail'][0]['par'])->toBe('Jean Dupont')
        ->and($r['membres']['total'])->toBe(3)
        ->and($r['membres']['membres_actifs'][0]['nom'])->toBe('Koto Rakoto')
        ->and($r['membres']['documents_les_plus_consultes'])->toBe([$w->algo->title => 2])
        ->and(collect($r['connexions_personnel'])->pluck('nom')->all())->toBe(['Jean Dupont']);

    // Le bibliothécaire n'a ni l'outil ni ses données.
    expect(collect(toolsFor($w->librarianA)->declarations())->pluck('name'))->not->toContain('resume_activite')
        ->and(toolsFor($w->librarianA)->run('resume_activite', []))->toHaveKey('hors_perimetre');
});

test('statistiques de la bibliothèque : comptes par rôle, demandes, activité, réservées à l’administrateur', function () {
    $w = toolsWorld();
    User::factory()->count(3)->create(['role' => 'etudiant', 'is_active' => true]);
    User::factory()->create(['role' => 'etudiant', 'is_active' => false]);
    User::factory()->create(['role' => 'enseignant', 'is_active' => true]);
    User::factory()->create(['role' => 'etudiant', 'is_active' => true])->delete(); // corbeille : hors effectif
    App\Models\Consultation::create(['user_id' => $w->admin->id, 'document_id' => $w->algo->id]);

    $r = toolsFor($w->admin)->run('statistiques_bibliotheque', []);

    expect($r['comptes']['par_role']['etudiant'])->toBe(4)
        ->and($r['comptes']['par_role']['enseignant'])->toBe(1)
        ->and($r['comptes']['membres'])->toBe(5)
        ->and($r['comptes']['desactives'])->toBe(1)
        ->and($r['comptes']['en_corbeille'])->toBe(1)
        ->and($r['activite']['consultations'])->toBe(1)
        ->and($r['perimetre'])->toBe('Toutes les bibliothèques');

    // Avec une période : activité et nouveaux comptes de ce jour seulement (colonne consulted_at des consultations).
    $today = toolsFor($w->admin)->run('statistiques_bibliotheque', ['date' => now(config('app.display_timezone'))->format('Y-m-d')]);
    expect($today['activite']['consultations'])->toBe(1)->and($today['comptes'])->toHaveKey('nouveaux_sur_la_periode');

    expect(collect(toolsFor($w->librarianA)->declarations())->pluck('name'))->not->toContain('statistiques_bibliotheque')->not->toContain('rechercher_utilisateurs')
        ->and(toolsFor($w->librarianA)->run('statistiques_bibliotheque', []))->toHaveKey('hors_perimetre')
        ->and(toolsFor($w->librarianA)->run('rechercher_utilisateurs', []))->toHaveKey('hors_perimetre');
});

test('recherche de comptes par rôle, nom et état', function () {
    $w = toolsWorld();
    User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Rakoto']);
    User::factory()->create(['role' => 'etudiant', 'is_active' => false, 'name' => 'Vola Rabe']);

    $students = toolsFor($w->admin)->run('rechercher_utilisateurs', ['role' => 'etudiant']);
    expect($students['total'])->toBe(2)
        ->and(collect($students['comptes'])->pluck('nom')->all())->toEqualCanonicalizing(['Koto Rakoto', 'Vola Rabe'])
        ->and(toolsFor($w->admin)->run('rechercher_utilisateurs', ['role' => 'etudiant', 'etat' => 'desactive'])['comptes'][0]['nom'])->toBe('Vola Rabe')
        ->and(toolsFor($w->admin)->run('rechercher_utilisateurs', ['nom' => 'personne'])['trouve'])->toBeFalse();
});

// ---------- Présence et historique d'une personne ----------

test('« en ligne » ne compte que les sessions actives : une personne connectée puis déconnectée ne l’est plus', function () {
    $w = toolsWorld();
    $student = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Etudiant']);
    $teacher = User::factory()->create(['role' => 'enseignant', 'is_active' => true, 'name' => 'Vola Enseignante']);
    $researcher = User::factory()->create(['role' => 'chercheur', 'is_active' => true, 'name' => 'Rado Chercheur']);

    // Étudiant : connecté ce matin, session utilisée à l'instant → en ligne.
    ActivityLogService::log($student->id, 'connexion');
    $student->createToken('api')->accessToken->forceFill(['last_used_at' => now()->subMinute()])->save();
    // Enseignant : connecté puis déconnecté (jeton supprimé, déconnexion journalisée).
    ActivityLogService::log($teacher->id, 'connexion');
    ActivityLogService::log($teacher->id, 'deconnexion');
    // Chercheur : connecté aujourd'hui, mais seule reste une vieille session d'il y a deux jours.
    ActivityLogService::log($researcher->id, 'connexion');
    $researcher->createToken('api')->accessToken->forceFill(['last_used_at' => now()->subDays(2)])->save();

    $result = toolsFor($w->admin)->run('utilisateurs_en_ligne', []);
    $states = collect($result['connectes_sur_la_periode']['personnes'])->pluck('etat_actuel', 'nom');

    expect(collect($result['en_ligne_maintenant']['personnes'])->pluck('nom')->all())->toBe(['Koto Etudiant'])
        ->and($result['connectes_sur_la_periode']['total'])->toBe(3)
        ->and($states['Koto Etudiant'])->toBe('en ligne')
        ->and($states['Vola Enseignante'])->toBe('déconnecté')
        ->and($states['Rado Chercheur'])->toBe('déconnecté');

    // Filtre par rôle.
    $teachers = toolsFor($w->admin)->run('utilisateurs_en_ligne', ['role' => 'enseignant']);
    expect($teachers['en_ligne_maintenant']['total'])->toBe(0)
        ->and($teachers['connectes_sur_la_periode']['personnes'][0])->toHaveKey('deconnexions');

    // Réservé à l'administrateur, et l'outil n'est pas proposé au bibliothécaire.
    expect(toolsFor($w->librarianA)->run('utilisateurs_en_ligne', [])['hors_perimetre'])->toBeTrue()
        ->and(collect(toolsFor($w->librarianA)->declarations())->pluck('name'))->not->toContain('utilisateurs_en_ligne')->not->toContain('historique_utilisateur');
});

test('historique_utilisateur retrace toutes les actions d’une autre personne, jamais celles du demandeur', function () {
    $w = toolsWorld();
    ActivityLogService::log($w->admin->id, 'publication_document', null, $w->algo);
    ActivityLogService::log($w->librarianA->id, 'connexion');
    ActivityLogService::log($w->librarianA->id, 'modification_document', null, $w->algo);

    $result = toolsFor($w->admin)->run('historique_utilisateur', ['nom' => 'Jean', 'date' => now(config('app.display_timezone'))->format('Y-m-d')]);

    expect($result['trouve'])->toBeTrue()
        ->and($result['personnes'])->toHaveCount(1)
        ->and($result['personnes'][0]['nom'])->toBe('Jean Dupont')
        ->and(collect($result['personnes'][0]['actions'])->pluck('action')->all())->toBe(['Connexion', 'Document modifié']);

    expect(toolsFor($w->admin)->run('historique_utilisateur', ['nom' => 'Inconnu'])['trouve'])->toBeFalse();
});

test('le résumé contient la chronologie complète avec l’heure locale exacte de chaque action, membres compris', function () {
    $w = toolsWorld();
    $student = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Etudiant']);
    $tz = config('app.display_timezone');
    // 06:01 UTC = 09:01 à Madagascar.
    $at = fn (string $utc) => \Illuminate\Support\Carbon::parse(now($tz)->format('Y-m-d') . ' ' . $utc, $tz)->utc();
    ActivityLog::create(['user_id' => $w->librarianA->id, 'action' => 'connexion', 'created_at' => $at('09:01:32')]);
    ActivityLog::create(['user_id' => $student->id, 'action' => 'consultation_document', 'subject_label' => 'Algorithmique avancée', 'created_at' => $at('09:06:55')]);

    $r = toolsFor($w->admin)->run('resume_activite', []);

    expect($r['chronologie'])->toBe([
        ['heure' => '09:01', 'personne' => 'Jean Dupont', 'role' => 'bibliothecaire', 'action' => 'Connexion'],
        ['heure' => '09:06', 'personne' => 'Koto Etudiant', 'role' => 'etudiant', 'action' => "Consultation d'un document", 'element' => 'Algorithmique avancée'],
    ])->and($r['chronologie_tronquee'])->toBeFalse();
});

test('la corbeille liste les documents et comptes supprimés, avec qui les a supprimés', function () {
    $w = toolsWorld();
    ActivityLogService::log($w->admin->id, 'suppression_document', null, $w->algo);
    $w->algo->delete();
    $gone = User::factory()->create(['role' => 'etudiant', 'is_active' => true, 'name' => 'Koto Supprimé']);
    $gone->delete();

    $r = toolsFor($w->admin)->run('corbeille', []);

    // « Supprimé » est déjà dans la corbeille depuis toolsWorld().
    expect($r['trouve'])->toBeTrue()
        ->and($r['documents']['total'])->toBe(2)
        ->and(collect($r['documents']['liste'])->firstWhere('titre', 'Algorithmique avancée')['supprime_par'])->toBe('Admin Un')
        ->and($r['comptes']['liste'][0]['nom'])->toBe('Koto Supprimé');

    expect(toolsFor($w->admin)->run('corbeille', ['type_element' => 'document', 'nom' => 'Algo'])['documents']['total'])->toBe(1)
        ->and(toolsFor($w->admin)->run('corbeille', ['type_element' => 'document']))->not->toHaveKey('comptes')
        ->and(toolsFor($w->admin)->run('corbeille', ['nom' => 'introuvable'])['trouve'])->toBeFalse();
});
