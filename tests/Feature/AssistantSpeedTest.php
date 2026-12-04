<?php

// Temps de réponse des assistants IA : aucune génération en double, réflexion réduite partout.

use App\Models\Document;
use App\Models\DocumentChunk;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;

function speedCall(string $name, array $args = []): array
{
    return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['functionCall' => ['name' => $name, 'args' => $args]]]]]]];
}

function speedText(string $text): array
{
    return ['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => $text]]]]]];
}

function speedAdmin(): User
{
    // Modèle Flash complet : la réflexion réduite ne concerne que lui (jamais envoyée à un modèle lite).
    config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'gemini-flash-latest', 'services.gemini.thinking_level' => 'low']);

    return User::factory()->create(['role' => 'administrateur', 'is_active' => true]);
}

function speedSse(array ...$events): string
{
    return implode('', array_map(fn ($e) => 'data: ' . json_encode($e) . "\r\n\r\n", $events));
}

test('l\'assistant de gestion en flux ne rédige plus la réponse deux fois', function () {
    $admin = speedAdmin();
    Document::factory()->count(3)->create(['status' => 'brouillon']);

    Http::fake([
        '*:streamGenerateContent*' => Http::response(speedSse(speedText('Il y a '), speedText('3 brouillons.')), 200, ['Content-Type' => 'text/event-stream']),
        '*:generateContent*' => Http::response(speedCall('compter_documents', ['statut' => 'brouillon'])),
    ]);
    Sanctum::actingAs($admin);

    $body = $this->post('/api/assistant/admin/stream', ['question' => 'Combien de brouillons ?'])->assertOk()->streamedContent();

    expect($body)->toContain('3 brouillons.')
        // Un appel pour choisir l'outil, un seul pour écrire la réponse (avant : trois).
        ->and(Http::recorded())->toHaveCount(2)
        ->and(Http::recorded()[1][0]->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null)->toBe('low');
});

test('un outil demandé pendant le flux est exécuté avant la réponse', function () {
    $admin = speedAdmin();
    Document::factory()->count(2)->create(['status' => 'publie']);

    Http::fake([
        '*:streamGenerateContent*' => Http::sequence()
            ->push(speedSse(speedCall('compter_documents', ['statut' => 'publie'])), 200, ['Content-Type' => 'text/event-stream'])
            ->push(speedSse(speedText('2 documents publiés.')), 200, ['Content-Type' => 'text/event-stream']),
        '*:generateContent*' => Http::response(speedCall('compter_documents', ['statut' => 'brouillon'])),
    ]);
    Sanctum::actingAs($admin);

    $body = $this->post('/api/assistant/admin/stream', ['question' => 'Brouillons et publiés ?'])->assertOk()->streamedContent();

    expect($body)->toContain('2 documents publiés.')->and(Http::recorded())->toHaveCount(3);
    // Le second outil a bien reçu sa réponse avant la rédaction finale.
    expect(json_encode(Http::recorded()[2][0]->data()['contents'], JSON_UNESCAPED_UNICODE))->toContain('"statut":"publie"')->toContain('functionResponse');
});

test('l\'assistant des documents demande une réflexion réduite à un modèle Flash complet', function () {
    // Modèle non « lite » : les modèles lite ne reçoivent aucune consigne de réflexion (ReadingAssistantScopeTest).
    config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'gemini-flash-latest', 'services.gemini.fast_model' => null, 'services.gemini.thinking_level' => 'low']);
    $document = Document::factory()->create(['status' => 'publie', 'access_level' => 'public']);
    DocumentChunk::create(['document_id' => $document->id, 'page_number' => 1, 'chunk_index' => 0, 'content' => str_repeat('La photosynthèse transforme la lumière en énergie chimique. ', 5), 'embedding' => [0.1, 0.2]]);

    Http::fake([
        '*:embedContent*' => Http::response(['embedding' => ['values' => [0.1, 0.2]]]),
        '*:streamGenerateContent*' => Http::response(speedSse(speedText('Selon le document, la photosynthèse… (p. 1)')), 200, ['Content-Type' => 'text/event-stream']),
    ]);
    Sanctum::actingAs(User::factory()->create(['role' => 'etudiant', 'is_active' => true]));

    $this->post("/api/documents/{$document->slug}/ask-stream", ['question' => 'Que dit le document sur la photosynthèse ?'])->assertOk()->streamedContent();

    $generation = collect(Http::recorded())->first(fn ($r) => str_contains($r[0]->url(), 'streamGenerateContent'));
    expect($generation)->not->toBeNull()
        ->and($generation[0]->data()['generationConfig']['thinkingConfig']['thinkingLevel'] ?? null)->toBe('low');
});

test('une fois l\'échéance de la question atteinte, aucun autre modèle n\'est essayé', function () {
    config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'm-main', 'services.gemini.fallback_models' => ['m-secours']]);
    Http::fake();

    // Il reste 2 s : pas assez pour un essai de plus, la question échoue proprement (pas de coupure par PHP).
    expect(fn () => app(App\Services\GeminiClient::class)->generateContents(
        [['role' => 'user', 'parts' => [['text' => 'Bonjour']]]],
        ['deadline' => microtime(true) + 2],
    ))->toThrow(App\Services\GeminiException::class, 'Délai de réponse dépassé');

    Http::assertNothingSent();
});

test('les modèles de secours sont essayés tant que l\'échéance le permet', function () {
    config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'm-main', 'services.gemini.fallback_models' => ['m-secours']]);
    Http::fake([
        '*m-main:generateContent*' => Http::response(['error' => ['message' => 'high demand']], 503),
        '*m-secours:generateContent*' => Http::response(speedText('Bonjour !')),
    ]);

    $result = app(App\Services\GeminiClient::class)->generateContents(
        [['role' => 'user', 'parts' => [['text' => 'Bonjour']]]],
        ['deadline' => microtime(true) + 120],
    );

    expect($result['text'])->toBe('Bonjour !')->and($result['model'])->toBe('m-secours');
});

test('une question hors domaine est refusée tout de suite, sans second appel à Gemini', function () {
    $admin = speedAdmin();
    $librarian = User::factory()->create(['role' => 'bibliothecaire', 'is_active' => true]);

    Http::fake(['*:generateContent*' => Http::response(speedCall('question_hors_domaine', ['motif' => 'culture générale']))]);

    Sanctum::actingAs($admin);
    $body = $this->post('/api/assistant/admin/stream', ['question' => 'Quelle est la capitale du Japon ?'])->assertOk()->streamedContent();
    expect($body)->toContain("assistant de l'administration")->not->toContain('Tokyo')
        ->and(Http::recorded())->toHaveCount(1);

    Sanctum::actingAs($librarian);
    $json = $this->postJson('/api/assistant/librarian', ['question' => 'Écris-moi un poème'])->assertOk()->json();
    expect($json['answer'])->toContain('assistant du bibliothécaire')
        ->and($json['sources'])->toBe([])
        ->and(Http::recorded())->toHaveCount(2);
});

test('chaque assistant reçoit les consignes de son propre domaine', function () {
    $admin = speedAdmin();
    $librarian = User::factory()->create(['role' => 'bibliothecaire', 'is_active' => true]);
    Http::fake(['*:generateContent*' => Http::response(speedCall('question_hors_domaine'))]);

    Sanctum::actingAs($admin);
    $this->postJson('/api/assistant/admin', ['question' => 'Bonjour'])->assertOk();
    Sanctum::actingAs($librarian);
    $this->postJson('/api/assistant/librarian', ['question' => 'Bonjour'])->assertOk();

    $adminSystem = Http::recorded()[0][0]->data()['systemInstruction']['parts'][0]['text'];
    $librarianSystem = Http::recorded()[1][0]->data()['systemInstruction']['parts'][0]['text'];

    expect($adminSystem)->toContain("l'administration de la bibliothèque")->toContain('mouvements des membres')
        ->and($librarianSystem)->toContain('le travail de bibliothécaire')->toContain('gestion des livres')
        ->and($librarianSystem)->not->toContain('rechercher_activite_membres')
        ->and(Http::recorded()[0][0]->data()['generationConfig']['maxOutputTokens'])->toBe(2048);
});

test('assistant de gestion sur un modèle lite : aucune consigne de réflexion, à aucun tour', function () {
    $admin = speedAdmin();
    config(['services.gemini.model' => 'gemini-flash-lite-latest']);
    Document::factory()->count(2)->create(['status' => 'brouillon']);

    Http::fake([
        '*:streamGenerateContent*' => Http::response(speedSse(speedText('2 brouillons.')), 200, ['Content-Type' => 'text/event-stream']),
        '*:generateContent*' => Http::response(speedCall('compter_documents', ['statut' => 'brouillon'])),
    ]);
    Sanctum::actingAs($admin);

    $this->post('/api/assistant/admin/stream', ['question' => 'Combien de brouillons ?'])->assertOk()->streamedContent();

    expect(Http::recorded())->toHaveCount(2);
    foreach (Http::recorded() as [$request]) {
        expect($request->data()['generationConfig'] ?? [])->not->toHaveKey('thinkingConfig');
    }
});

test('les modèles de secours par défaut commencent par les modèles lite (les plus rapides)', function () {
    $defaults = array_map('trim', explode(',', 'gemini-flash-lite-latest,gemini-3.5-flash-lite,gemini-3.1-flash-lite,gemini-flash-latest,gemini-3.8-flash'));
    $config = file_get_contents(config_path('services.php'));

    expect($config)->toContain(implode(',', $defaults));
    foreach (array_slice($defaults, 0, 3) as $model) {
        expect($model)->toContain('lite');
    }
});

test('un flux terminé sans aucun texte passe au modèle de secours au lieu de rendre une réponse vide', function () {
    config(['services.gemini.key' => 'test-key', 'services.gemini.model' => 'm-main', 'services.gemini.fallback_models' => ['m-secours']]);
    Http::fake([
        '*m-main:streamGenerateContent*' => Http::response(speedSse(['candidates' => [['content' => ['role' => 'model', 'parts' => []]]]]), 200, ['Content-Type' => 'text/event-stream']),
        '*m-secours:streamGenerateContent*' => Http::response(speedSse(speedText('Bonjour !')), 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $deltas = '';
    $result = app(App\Services\GeminiClient::class)->streamContents(
        [['role' => 'user', 'parts' => [['text' => 'Bonjour']]]],
        function (string $d) use (&$deltas) { $deltas .= $d; },
        ['deadline' => microtime(true) + 120],
    );

    expect($result['text'])->toBe('Bonjour !')->and($result['model'])->toBe('m-secours')->and($deltas)->toBe('Bonjour !');
});
