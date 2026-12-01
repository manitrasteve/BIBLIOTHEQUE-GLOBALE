<?php

use App\Models\User;
use Database\Seeders\LibrarySeeder;
use Database\Seeders\UserSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

// Les comptes de démo ont un mot de passe : ils ne doivent pas passer pour des invitations non acceptées.
beforeEach(function () {
    $this->seed([LibrarySeeder::class, UserSeeder::class]);
});

it('marque le mot de passe des comptes de démo comme créé', function () {
    expect(User::whereIn('email', ['admin@gmail.com', 'bibliothecaire@gmail.com', 'etudiant@gmail.com'])
        ->whereNull('password_set_at')->count())->toBe(0);
});

it('empêche un compte de démo désactivé de se réactiver par « mot de passe oublié »', function () {
    $student = User::where('email', 'etudiant@gmail.com')->first();
    $student->update(['is_active' => false]);
    DB::table('password_reset_tokens')->insert([
        'email' => $student->email, 'token' => Hash::make('jeton-test'), 'created_at' => now(),
    ]);

    $this->postJson('/api/reset-password', [
        'email' => $student->email, 'token' => 'jeton-test',
        'password' => 'NouveauMotDePasse1!', 'password_confirmation' => 'NouveauMotDePasse1!',
    ])->assertStatus(422);

    expect($student->fresh()->is_active)->toBeFalse();
});

it('limite à 60 minutes le lien « mot de passe oublié » d’un compte de démo', function () {
    DB::table('password_reset_tokens')->insert([
        'email' => 'admin@gmail.com', 'token' => Hash::make('jeton-test'), 'created_at' => now()->subHours(2),
    ]);

    $this->postJson('/api/reset-password', [
        'email' => 'admin@gmail.com', 'token' => 'jeton-test',
        'password' => 'NouveauMotDePasse1!', 'password_confirmation' => 'NouveauMotDePasse1!',
    ])->assertStatus(422)->assertJsonValidationErrors('token');
});
