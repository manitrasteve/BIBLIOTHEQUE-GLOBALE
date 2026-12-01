<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'gemini' => [
        'key' => env('GEMINI_API_KEY'),

        // Alias Google qui pointe toujours sur la dernière version stable de Flash :
        // pas de maintenance quand un nouveau modèle sort (3.8 → 3.9 → …).
        'model' => env('GEMINI_MODEL', 'gemini-flash-latest'),

        // Modèle rapide pour les questions simples (coût et latence réduits).
        'fast_model' => env('GEMINI_FAST_MODEL', 'gemini-3.5-flash-lite'),

        // Niveau de réflexion des assistants de gestion (appel d'outils).
        // Gemini « réfléchit » par défaut, ce qui ralentit chaque appel : on abaisse ce
        // niveau pour accélérer les réponses. Valeurs : low | medium | high (« minimal »
        // n'est accepté que par certains modèles — « low » est le plus bas commun à tous
        // les modèles flash de la chaîne). Laisser vide = réflexion dynamique par défaut.
        // Si un modèle refuse la valeur, GeminiClient réessaie automatiquement sans elle.
        // Champ API (generateContent) : generationConfig.thinkingConfig.thinkingLevel.
        'thinking_level' => env('GEMINI_THINKING_LEVEL', 'low'),

        // Modèles essayés dans l'ordre si le modèle demandé est indisponible
        // (503 surcharge, 429 quota, 404 modèle retiré, aucune réponse). Les « lite »
        // d'abord : ≈ 1,3 s mesurés, quand gemini-flash-latest dépassait 30 s (déc. 2026) ;
        // chacun a son propre quota par minute, ce qui donne de la marge à plusieurs
        // utilisateurs simultanés. Les modèles Flash complets ne servent qu'en dernier recours.
        'fallback_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GEMINI_FALLBACK_MODELS',
                'gemini-flash-lite-latest,gemini-3.5-flash-lite,gemini-3.1-flash-lite,gemini-flash-latest,gemini-3.8-flash'
            ))
        ))),

        // Génération d'images (Nano Banana 2 → Nano Banana 2 Lite en secours).
        // Quota gratuit : ~500 images/jour, ~10/min, 1024x1024 (confirmé 2026).
        'image_models' => array_values(array_filter(array_map(
            'trim',
            explode(',', (string) env(
                'GEMINI_IMAGE_MODELS',
                'gemini-3.1-flash-image,gemini-3.1-flash-lite-image'
            ))
        ))),

        // Taille maximale d'un PDF envoyé en entrée visuelle (octets).
        'max_inline_pdf_bytes' => (int) env('GEMINI_MAX_INLINE_PDF_BYTES', 15 * 1024 * 1024),

        'embedding_model' => env('GEMINI_EMBEDDING_MODEL', 'gemini-embedding-001'),
    ],

    // SMS aux membres (« votre compte est activé, consultez votre e-mail »). Voir App\Services\SmsService.
    // SMS_DRIVER : log (écrit dans storage/logs, par défaut) | mapi (envoi réel) | off.
    'sms' => [
        'driver' => env('SMS_DRIVER', 'log'),
        // Identifiants du compte https://messaging.mapi.mg (connexion → jeton de 15 min).
        'mapi' => [
            'url' => env('MAPI_API_URL', 'https://messaging.mapi.mg/api'),
            'username' => env('MAPI_USERNAME'),
            'password' => env('MAPI_PASSWORD'),
        ],
    ],

    // « Générer une couverture par IA » (formulaire des documents) : génération d'images gratuite ;
    // une couverture dessinée par le serveur est proposée si le service échoue.
    // Sans jeton : accès anonyme (limité, filigrane). Jeton gratuit sur https://enter.pollinations.ai :
    // API authentifiée (gen_url), sans filigrane.
    'pollinations' => [
        'base_url' => env('POLLINATIONS_BASE_URL', 'https://image.pollinations.ai'),
        'gen_url' => env('POLLINATIONS_GEN_URL', 'https://gen.pollinations.ai'),
        // Service de texte : décrit le document en une scène visuelle avant de la dessiner.
        'text_url' => env('POLLINATIONS_TEXT_URL', 'https://text.pollinations.ai'),
        'text_model' => env('POLLINATIONS_TEXT_MODEL', 'openai'),
        // Vide : modèle d'image par défaut du service.
        'model' => env('POLLINATIONS_MODEL'),
        'token' => env('POLLINATIONS_TOKEN'),
        // Délai maximal d'une image ; la tâche entière reste sous 90 s (voir GenerateAiCoverJob).
        'timeout' => (int) env('POLLINATIONS_TIMEOUT', 60),
        // Attente avant de réessayer quand le service est saturé (secondes).
        'retry_delay' => (int) env('POLLINATIONS_RETRY_DELAY', 8),
    ],

];
