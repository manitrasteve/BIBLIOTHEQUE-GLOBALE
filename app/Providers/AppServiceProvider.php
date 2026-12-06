<?php

namespace App\Providers;

use App\Support\DigestKicker;
use App\Support\PublicationKicker;
use App\Support\ReminderKicker;
use App\Support\SystemTimezone;
use Illuminate\Support\Facades\Cache;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Heures affichées par le serveur : fuseau du PC, sauf APP_DISPLAY_TIMEZONE explicite. Détecté au plus
        // toutes les 10 minutes (tzutil coûte quelques dizaines de ms). Les tests gardent un fuseau fixe.
        if (config('app.display_timezone_follows_system') && !$this->app->runningUnitTests()) {
            $zone = rescue(fn () => Cache::remember('app:system_timezone', 600, fn () => SystemTimezone::detect() ?? ''), '', false);
            if ($zone !== '') {
                config(['app.display_timezone' => $zone]);
            }
        }

        // Rappels « créez votre mot de passe » sans planificateur : déclenchés après une requête web (1 fois / heure).
        if (!$this->app->runningInConsole()) {
            $this->app->terminating(fn () => ReminderKicker::maybeRun());
            // Publication programmée des documents, sans planificateur (au plus 1 fois / minute).
            $this->app->terminating(fn () => PublicationKicker::maybeRun());
            // Digest hebdomadaire des membres, sans planificateur (au plus 1 lancement / heure à partir du lundi 8 h).
            $this->app->terminating(fn () => DigestKicker::maybeRun());
        }

        // Connexion : limite par couple e-mail + IP (anti force brute) sans bloquer tout un réseau
        // partagé (salle informatique, Wi-Fi de l'université) derrière une même adresse IP.
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(10)
            // « email » non textuel (tableau) : clé limitée à l'IP au lieu d'une erreur 500 avant la validation.
            ->by(mb_strtolower(is_string($request->input('email')) ? $request->input('email') : '').'|'.$request->ip())
            ->response(fn () => response()->json([
                'message' => 'Trop de tentatives de connexion. Réessayez dans une minute.',
            ], 429)));
    }
}
