<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'role' => \App\Http\Middleware\EnsureUserHasRole::class,
            'permission' => \App\Http\Middleware\EnsureUserHasPermission::class,
            'optional.auth' => \App\Http\Middleware\ResolveOptionalUser::class,
        ]);

        $middleware->api(prepend: [\App\Http\Middleware\RejectInvalidUtf8::class]);

        // Pas de route nommée « login » (la connexion est gérée par React sur
        // /connexion) : sans cela, une requête API non authentifiée qui
        // n'envoie pas « Accept: application/json » provoque une erreur 500.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api', 'api/*') ? null : '/connexion');
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // L'API répond toujours en JSON (401, 404, 422…), même sans en-tête Accept.
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $request->is('api', 'api/*') || $request->expectsJson());

        // Envoi plus gros que la limite de PHP (post_max_size, 40 Mo sous XAMPP par défaut) : PHP rejette
        // tout le formulaire avant Laravel et l'utilisateur recevait « POST data is too large » en anglais.
        $exceptions->render(function (\Illuminate\Http\Exceptions\PostTooLargeException $e, Request $request) {
            $limit = \Illuminate\Http\UploadedFile::getMaxFilesize();
            $postLimit = (function (string $v): int {
                $n = (int) $v;

                return match (strtolower(substr(trim($v), -1))) {
                    'g' => $n * 1024 ** 3, 'm' => $n * 1024 ** 2, 'k' => $n * 1024, default => $n,
                };
            })((string) ini_get('post_max_size'));
            $max = (int) floor(min($limit ?: PHP_INT_MAX, $postLimit ?: PHP_INT_MAX) / 1024 / 1024);

            return response()->json([
                'message' => "Le fichier envoyé est trop volumineux : le serveur accepte au maximum {$max} Mo par envoi.",
            ], 413);
        });
    })->create();
