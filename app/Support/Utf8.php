<?php

namespace App\Support;

// Messages d'erreur du système (réseau, SMTP…) : sous Windows, PHP les renvoie dans le codage de la console
// (Windows-1252, « H\xF4te inconnu »). MySQL refuse ce texte dans une colonne utf8mb4 et json_encode échoue :
// on le convertit en UTF-8 avant de l'enregistrer ou de le renvoyer.
final class Utf8
{
    public static function clean(?string $text): ?string
    {
        if ($text === null || mb_check_encoding($text, 'UTF-8')) {
            return $text;
        }

        return mb_convert_encoding($text, 'UTF-8', 'Windows-1252');
    }
}
