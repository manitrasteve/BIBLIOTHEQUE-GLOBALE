<?php

namespace App\Support;

/**
 * Fuseau horaire réglé sur la machine qui fait tourner l'application.
 *
 * Les heures affichées par le serveur (assistant IA, exports, e-mails, notifications) suivent ainsi l'horloge
 * du PC, comme celles du navigateur. Un fuseau fixe (Indian/Antananarivo) donnait 2 h d'avance sur un PC
 * dont l'horloge affiche l'heure de Madagascar mais dont le fuseau Windows est resté sur Paris.
 */
final class SystemTimezone
{
    // Identifiants Windows (tzutil /g) → IANA, d'après la table windowsZones du CLDR (zones courantes).
    // L'extension intl, qui fait cette conversion, n'est pas activée dans XAMPP.
    private const WINDOWS = [
        'E. Africa Standard Time' => 'Africa/Nairobi',
        'Romance Standard Time' => 'Europe/Paris',
        'W. Europe Standard Time' => 'Europe/Berlin',
        'Central Europe Standard Time' => 'Europe/Budapest',
        'Central European Standard Time' => 'Europe/Warsaw',
        'GMT Standard Time' => 'Europe/London',
        'Greenwich Standard Time' => 'Atlantic/Reykjavik',
        'UTC' => 'UTC',
        'Coordinated Universal Time' => 'UTC',
        'Morocco Standard Time' => 'Africa/Casablanca',
        'W. Central Africa Standard Time' => 'Africa/Lagos',
        'South Africa Standard Time' => 'Africa/Johannesburg',
        'Egypt Standard Time' => 'Africa/Cairo',
        'E. Europe Standard Time' => 'Europe/Chisinau',
        'FLE Standard Time' => 'Europe/Kiev',
        'GTB Standard Time' => 'Europe/Bucharest',
        'Turkey Standard Time' => 'Europe/Istanbul',
        'Russian Standard Time' => 'Europe/Moscow',
        'Arab Standard Time' => 'Asia/Riyadh',
        'Arabian Standard Time' => 'Asia/Dubai',
        'Mauritius Standard Time' => 'Indian/Mauritius',
        'Pakistan Standard Time' => 'Asia/Karachi',
        'India Standard Time' => 'Asia/Calcutta',
        'SE Asia Standard Time' => 'Asia/Bangkok',
        'China Standard Time' => 'Asia/Shanghai',
        'Singapore Standard Time' => 'Asia/Singapore',
        'Tokyo Standard Time' => 'Asia/Tokyo',
        'AUS Eastern Standard Time' => 'Australia/Sydney',
        'Eastern Standard Time' => 'America/New_York',
        'Central Standard Time' => 'America/Chicago',
        'Mountain Standard Time' => 'America/Denver',
        'Pacific Standard Time' => 'America/Los_Angeles',
        'E. South America Standard Time' => 'America/Sao_Paulo',
        'SA Pacific Standard Time' => 'America/Bogota',
    ];

    /** Fuseau IANA de la machine, ou null s'il ne peut pas être déterminé. */
    public static function detect(): ?string
    {
        $zone = PHP_OS_FAMILY === 'Windows' ? self::windows() : self::unix();

        return $zone !== null && in_array($zone, timezone_identifiers_list(), true) ? $zone : null;
    }

    private static function windows(): ?string
    {
        if (!function_exists('exec')) {
            return null;
        }

        $output = [];
        @exec('tzutil /g 2>NUL', $output, $status);
        $id = trim(implode('', $output));

        // « Romance Standard Time_dstoff » : heure d'été désactivée, même fuseau de base.
        $id = preg_replace('/_dstoff$/', '', $id);

        return $status === 0 ? (self::WINDOWS[$id] ?? null) : null;
    }

    private static function unix(): ?string
    {
        if (is_readable('/etc/timezone') && ($zone = trim((string) file_get_contents('/etc/timezone'))) !== '') {
            return $zone;
        }

        // /etc/localtime → /usr/share/zoneinfo/Indian/Antananarivo
        $target = @readlink('/etc/localtime');
        if ($target && preg_match('#zoneinfo/(.+)$#', $target, $m)) {
            return $m[1];
        }

        return null;
    }
}
