<?php

// Messages renvoyés aux formulaires : en français, y compris pour un envoi trop volumineux.

use Illuminate\Http\Exceptions\PostTooLargeException;
use Illuminate\Support\Facades\Route;

test('les erreurs de validation du serveur sont en français', function () {
    $this->postJson('/api/login', [])
        ->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Le champ adresse e-mail est obligatoire.');

    $this->postJson('/api/login', ['email' => 'pas-un-email', 'password' => 'x'])
        ->assertStatus(422)
        ->assertJsonPath('errors.email.0', 'Le champ adresse e-mail doit être une adresse e-mail valide.');
});

test('un envoi plus gros que la limite de PHP renvoie un message clair en français (413)', function () {
    Route::post('/api/test-trop-gros', fn () => throw new PostTooLargeException());

    $response = $this->postJson('/api/test-trop-gros')->assertStatus(413);

    expect($response->json('message'))->toStartWith('Le fichier envoyé est trop volumineux')->toContain(' Mo');
});
