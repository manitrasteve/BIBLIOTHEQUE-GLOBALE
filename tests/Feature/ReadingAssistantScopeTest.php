<?php

use App\Jobs\FillMissingEmbeddingsJob;
use App\Models\Document;
use App\Models\User;
use App\Services\DocumentIngestionService;
use App\Services\RagService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;

// Assistant de lecture : limité au document ouvert, rapide quand il n'a rien à chercher,
// et capable de compléter les embeddings restés vides (réseau coupé, quota Gemini dépassé).

function scopeSetup(array $embeddings = [[1.0, 0.0, 0.0], [0.9, 0.1, 0.0]]): array
{
    config([
        'services.gemini.key' => 'test-key',
        'services.gemini.model' => 'm-main',
        'services.gemini.fast_model' => null,
        'services.gemini.fallback_models' => [],
    ]);

    $document = Document::factory()->create(['status' => 'publie', 'access_level' => 'authentifie', 'title' => 'Cours de biodiversité']);
    $document->chunks()->create(['page_number' => 2, 'chunk_index' => 0, 'content' => 'La biodiversité désigne la variété du vivant sur Terre.', 'embedding' => $embeddings[0]]);
    $document->chunks()->create(['page_number' => 3, 'chunk_index' => 1, 'content' => 'Les écosystèmes marins abritent de nombreuses espèces.', 'embedding' => $embeddings[1]]);

    return [$document, User::factory()->create(['is_active' => true])];
}

function askDocument($test, Document $document, User $user, string $question)
{
    return $test->actingAs($user, 'sanctum')->postJson("/api/documents/{$document->slug}/ask", ['question' => $question])->assertOk();
}

test('le refus hors document dit « je ne sais pas » et rappelle que l’assistant est réservé au document', function () {
    expect(RagService::OUT_OF_DOCUMENT)->toStartWith('Je ne sais pas')->toContain('assistant de lecture de ce document');
});

test('aucun passage ne correspond à la question : refus immédiat, sans génération Gemini', function () {
    [$document, $user] = scopeSetup();
    // Embedding de la question orthogonal à ceux du document : rien de proche, aucun mot en commun.
    Http::fake(['*:embedContent' => Http::response(['embedding' => ['values' => [0.0, 0.0, 1.0]]]), '*' => Http::response([], 500)]);

    $response = askDocument($this, $document, $user, 'Quelle est la capitale de Madagascar ?');

    expect($response->json('answer'))->toContain(RagService::OUT_OF_DOCUMENT)->toContain('Cours de biodiversité')
        ->and($response->json('sources'))->toBe([])
        ->and($response->json('meta.out_of_document'))->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'generateContent'));
});

test('« Merci » reçoit un remerciement et « Au revoir » un au revoir, pas un « Bonjour »', function () {
    [$document, $user] = scopeSetup();
    Http::fake();

    expect(askDocument($this, $document, $user, 'Merci beaucoup !')->json('answer'))->toStartWith('Avec plaisir')->not->toContain('Bonjour')
        ->and(askDocument($this, $document, $user, 'Au revoir')->json('answer'))->toStartWith('Au revoir')
        ->and(askDocument($this, $document, $user, 'Bonjour')->json('answer'))->toStartWith('Bonjour');
    Http::assertNothingSent();
});

test('document indexé sans embeddings : pas d’appel inutile pour la question, réparation lancée en arrière-plan', function () {
    [$document, $user] = scopeSetup([[], []]);
    Queue::fake();
    Http::fake(['*:generateContent' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Selon le document, la biodiversité est la variété du vivant. Source : page 2']]]]]])]);

    askDocument($this, $document, $user, 'Que désigne la biodiversité ?');
    askDocument($this, $document, $user, 'Que désigne la biodiversité ?');

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'embedContent'));
    // Une seule réparation lancée pour les deux questions (au plus une toutes les 10 minutes).
    Queue::assertPushed(FillMissingEmbeddingsJob::class, 1);
});

test('la réparation complète les embeddings vides en attendant la fin du quota Gemini (429)', function () {
    [$document] = scopeSetup([[], [0.5, 0.5, 0.0]]);
    Sleep::fake();
    Http::fakeSequence('*:batchEmbedContents')
        ->push(['error' => ['message' => 'Quota exceeded. Please retry in 12.5s.']], 429)
        ->push(['embeddings' => [['values' => [0.1, 0.2, 0.3]]]]);

    $filled = app(DocumentIngestionService::class)->fillMissingEmbeddings($document);

    expect($filled)->toBe(1)
        ->and($document->chunks()->where('page_number', 2)->first()->embedding)->toBe([0.1, 0.2, 0.3])
        ->and($document->chunks()->where('page_number', 3)->first()->embedding)->toEqual([0.5, 0.5, 0]);
    Sleep::assertSleptTimes(1);
    Sleep::assertSlept(fn ($duration) => $duration->totalSeconds == 14);
});

test('question mixte : la partie sur le document garde ses sources, seul le reste est refusé', function () {
    [$document, $user] = scopeSetup();
    $answer = "Selon le document, la biodiversité est la variété du vivant (p. 2).\n\nSource : page 2\n\n"
        . 'Pour le reste de votre question : ' . RagService::OUT_OF_DOCUMENT;
    Http::fake([
        '*:embedContent' => Http::response(['embedding' => ['values' => [1.0, 0.0, 0.0]]]),
        '*:generateContent' => Http::response(['candidates' => [['content' => ['parts' => [['text' => $answer]]]]]]),
    ]);

    $response = askDocument($this, $document, $user, 'Que désigne la biodiversité, et donne-moi une recette de cuisine');

    expect($response->json('meta.out_of_document'))->toBeFalse()
        ->and(collect($response->json('sources'))->pluck('page')->all())->toContain(2);

    $prompt = collect(Http::recorded())->map(fn ($r) => $r[0]->data())->first(fn ($d) => isset($d['contents']))['contents'][0]['parts'][0]['text'];
    expect($prompt)->toContain('QUESTION MIXTE');
});

test('refus reformulé par le modèle : reconnu quand même comme hors document, sans sources', function () {
    [$document, $user] = scopeSetup();
    Http::fake([
        '*:embedContent' => Http::response(['embedding' => ['values' => [1.0, 0.0, 0.0]]]),
        '*:generateContent' => Http::response(['candidates' => [['content' => ['parts' => [['text' => "Je ne sais pas : je suis l'assistant de lecture de ce document et je réponds uniquement sur son contenu."]]]]]]),
    ]);

    $response = askDocument($this, $document, $user, 'Qu’est-ce que la biodiversité en Australie selon Wikipédia ?');

    expect($response->json('meta.out_of_document'))->toBeTrue()->and($response->json('sources'))->toBe([]);
});

test('modèle lite : aucune consigne de réflexion envoyée (elle doublerait le délai du premier mot)', function () {
    [$document, $user] = scopeSetup();
    config(['services.gemini.model' => 'gemini-flash-lite-latest', 'services.gemini.thinking_level' => 'low']);
    Http::fake([
        '*:embedContent' => Http::response(['embedding' => ['values' => [1.0, 0.0, 0.0]]]),
        '*:generateContent' => Http::response(['candidates' => [['content' => ['parts' => [['text' => 'Selon le document, la biodiversité est la variété du vivant. Source : page 2']]]]]]),
    ]);

    askDocument($this, $document, $user, 'Que désigne la biodiversité ?');

    $payload = collect(Http::recorded())->map(fn ($r) => $r[0]->data())->first(fn ($d) => isset($d['contents']));
    expect($payload['generationConfig'] ?? [])->not->toHaveKey('thinkingConfig');
});
