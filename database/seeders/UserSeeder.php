<?php

namespace Database\Seeders;

use App\Models\Library;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class UserSeeder extends Seeder
{
    public function run(): void
    {
        $centrale = Library::where('name', 'Bibliothèque Centrale')->first();

        User::firstOrCreate(
            ['email' => 'admin@gmail.com'],
            [
                'name' => 'Administrateur BM',
                'password' => Hash::make('password'),
                'role' => 'administrateur',
                'library_id' => $centrale?->id,
                'is_active' => true,
                // Mot de passe déjà défini : sans cette date, le compte passe pour une invitation non acceptée
                // (badge « Mot de passe non créé », lien « oublié » valable 72 h, réactivation possible par ce lien).
                'password_set_at' => now(),
            ]
        );

        User::firstOrCreate(
            ['email' => 'bibliothecaire@gmail.com'],
            [
                'name' => 'RABE Njara',
                'gender' => 'feminin',
                'password' => Hash::make('password'),
                'role' => 'bibliothecaire',
                'library_id' => $centrale?->id,
                'is_active' => true,
                'password_set_at' => now(),
            ]
        );

        User::firstOrCreate(
            ['email' => 'etudiant@gmail.com'],
            [
                'name' => 'Steve Nomenjanahary',
                'password' => Hash::make('password'),
                'role' => 'etudiant',
                'library_id' => $centrale?->id,
                'is_active' => true,
                'password_set_at' => now(),
            ]
        );

        $this->command->warn('⚠️  Comptes de démo créés avec le mot de passe "password" — à changer immédiatement en production.');
    }
}
