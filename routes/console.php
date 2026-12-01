<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Rappel « créez votre mot de passe » avant l'expiration du lien de 72 h (une fois par lien).
// Lancée chaque heure par le planificateur s'il tourne, sinon par App\Support\ReminderKicker.
Artisan::command('comptes:rappel-mot-de-passe', function (\App\Services\SetupLinkReminder $reminder) {
    $this->info($reminder->sendDue() . ' rappel(s) envoyé(s).');
})->purpose('Rappelle aux nouveaux comptes de créer leur mot de passe avant l\'expiration du lien');

\Illuminate\Support\Facades\Schedule::command('comptes:rappel-mot-de-passe')->hourly()->withoutOverlapping();

// Nettoyage des jetons de connexion expirés (config/sanctum.php : 30 jours).
\Illuminate\Support\Facades\Schedule::command('sanctum:prune-expired --hours=24')->daily();

// Publication programmée des documents. Chaque minute avec le planificateur, sinon par App\Support\PublicationKicker.
Artisan::command('documents:publier-programmes', function () {
    $this->info(\App\Services\DocumentPublisher::publishDue() . ' document(s) publié(s).');
})->purpose('Publie les documents programmés dont la date de publication est passée');

\Illuminate\Support\Facades\Schedule::command('documents:publier-programmes')->everyMinute()->withoutOverlapping();

// Digest hebdomadaire des membres (nouveautés + reprise de lecture), envoyé le lundi matin.
// Une seule fois par semaine (planificateur ou App\Support\DigestKicker) ; --force pour renvoyer.
Artisan::command('digest:hebdomadaire {--force : Envoie même si le digest de la semaine est déjà parti}', function (\App\Services\WeeklyDigest $digest) {
    $sent = $this->option('force') ? $digest->sendAll() : $digest->sendThisWeekOnce();
    $this->info($sent === null ? 'Digest de cette semaine déjà envoyé (ou avant lundi 8 h).' : $sent . ' digest(s) envoyé(s).');
})->purpose('Envoie le digest hebdomadaire aux membres actifs');

\Illuminate\Support\Facades\Schedule::command('digest:hebdomadaire')
    ->weeklyOn(1, '08:00')
    ->timezone(config('app.display_timezone', 'Indian/Antananarivo'))
    ->withoutOverlapping();

// Test des SMS (Mapi) : envoie un SMS au numéro donné avec le pilote configuré (SMS_DRIVER).
Artisan::command('sms:test {telephone : Numéro malgache, ex. 0341234567}', function (\App\Services\SmsService $sms) {
    try {
        $sms->send($this->argument('telephone'), config('app.name').' : SMS de test. Si vous le recevez, l\'envoi fonctionne.');
    } catch (\Throwable $e) {
        $this->error('Échec : '.$e->getMessage());

        return 1;
    }

    $this->info(config('services.sms.driver') === 'mapi'
        ? 'SMS envoyé via Mapi.'
        : 'Pilote « '.config('services.sms.driver').' » : aucun SMS réel (voir storage/logs/laravel.log). Mettez SMS_DRIVER=mapi dans .env.');
})->purpose('Envoie un SMS de test pour vérifier la configuration Mapi');

// Embeddings restés vides (Gemini injoignable pendant l'indexation) : sans eux, l'assistant de lecture
// ne trouve les passages que par mots-clés. Aussi lancé tout seul en arrière-plan à la première question.
Artisan::command('documents:completer-embeddings', function (\App\Services\DocumentIngestionService $ingestion) {
    $documents = \App\Models\Document::whereHas('chunks', fn ($q) => $q->whereNull('embedding')->orWhere('embedding', '[]'))->get();

    foreach ($documents as $document) {
        $this->info("#{$document->id} {$document->title} : " . $ingestion->fillMissingEmbeddings($document) . ' passage(s) complété(s).');
    }

    $this->info($documents->isEmpty() ? 'Aucun embedding manquant.' : 'Terminé.');
})->purpose('Calcule les embeddings manquants des passages indexés pour l\'assistant de lecture');
