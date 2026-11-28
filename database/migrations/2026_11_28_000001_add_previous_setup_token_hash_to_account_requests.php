<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Lien précédent de création du mot de passe. Un renvoi du lien ou le rappel automatique créent un
 * nouveau lien : sans cette colonne, l'e-mail reçu juste avant cessait de fonctionner (« Lien invalide
 * ou expiré ») alors que la personne n'avait encore rien fait. Le lien précédent reste valable jusqu'à
 * la même date d'expiration, et les deux sont effacés dès que le mot de passe est créé.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('account_requests', function (Blueprint $table) {
            $table->string('previous_setup_token_hash')->nullable()->after('setup_token_hash');
        });
    }

    public function down(): void
    {
        Schema::table('account_requests', function (Blueprint $table) {
            $table->dropColumn('previous_setup_token_hash');
        });
    }
};
