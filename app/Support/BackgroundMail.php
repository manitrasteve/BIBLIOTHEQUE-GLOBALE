<?php

namespace App\Support;

use App\Models\User;
use App\Services\NotificationService;

/**
 * Envoi d'un e-mail hors de la requête HTTP.
 *
 * Un envoi SMTP (Gmail) prend plusieurs secondes : fait pendant la requête, il bloque le bouton
 * jusqu'à la réponse du serveur de messagerie. Ici, la requête répond aussitôt et l'e-mail part
 * en arrière-plan (QueueKicker). Si l'envoi échoue, la personne ayant fait l'action ($notify)
 * reçoit une notification « E-mail non envoyé » ; sans $notify, l'échec est seulement journalisé.
 */
class BackgroundMail
{
    public static function send(\Closure $send, ?User $notify = null, ?string $failureMessage = null, ?object $related = null): void
    {
        QueueKicker::dispatch(static function () use ($send, $notify, $failureMessage, $related) {
            try {
                $send();
            } catch (\Throwable $e) {
                report($e);

                if ($notify && $failureMessage) {
                    NotificationService::send($notify, 'envoi_email_echoue', 'E-mail non envoyé', $failureMessage, $related);
                }
            }
        });
    }
}
