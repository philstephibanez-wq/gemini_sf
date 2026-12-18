<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Whitelist/blacklist déclarative des domaines sources (contracts/PROFILE_SOURCES.json).
 *
 * - whitelist non vide : seuls les domaines qui matchent (exact ou sous-domaines)
 *   sont retenus comme références.
 * - blacklist : mode "exclude" = l'URL est rejetée ; mode "penalize" = conservée
 *   mais pénalisée (non prioritaire dans l'affichage).
 */
final class ProfileSourcesContract
{
    /** @var array<string, array{whitelist: list<array{domain:string,match:string}>, blacklist: list<array{domain:string,match:string,mode:string}>, domains: list<string>}> */
    private static array $cache = [];

    /** true si l'URL est une référence acceptable (whitelist + pas de blacklist exclude) */
    public static function isAllowed(string $file, string $url): bool
    {
        $host = self::host($url);
        return $host !== null && self::isAllowedHost($file, $host);
    }

    /** true si le host (déjà résolu, sans redirect) est acceptable */
    public static function isAllowedHost(string $file, string $host): bool
    {
        $host = strtolower($host);
        $data = self::load($file);
        foreach ($data['blacklist'] as $b) {
            if ($b['mode'] !== 'exclude') {
                continue;
            }
            if (self::matches($host, $b['domain'], $b['match'])) {
                return false;
            }
        }
        if ($data['whitelist'] === []) {
            return true;
        }
        foreach ($data['whitelist'] as $w) {
            if (self::matches($host, $w['domain'], $w['match'])) {
                return true;
            }
        }
        return false;
    }

    /** true si le domaine est blacklisté en mode penalize (conservé mais non prioritaire) */
    public static function isPenalized(string $file, string $url): bool
    {
        $host = self::host($url);
        return $host !== null && self::isPenalizedHost($file, $host);
    }

    public static function isPenalizedHost(string $file, string $host): bool
    {
        $host = strtolower($host);
        foreach (self::load($file)['blacklist'] as $b) {
            if ($b['mode'] === 'penalize' && self::matches($host, $b['domain'], $b['match'])) {
                return true;
            }
        }
        return false;
    }

    /** Liste des domaines whitelistes (pour le hint du prompt) */
    public static function domains(string $file): array
    {
        return self::load($file)['domains'];
    }

    private static function host(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && $host !== '' ? strtolower($host) : null;
    }

    private static function matches(string $host, string $domain, string $match): bool
    {
        $domain = strtolower($domain);
        if ($match === 'subdomains') {
            return $host === $domain || str_ends_with($host, '.' . $domain);
        }
        return $host === $domain;
    }

    private static function load(string $file): array
    {
        if (isset(self::$cache[$file])) {
            return self::$cache[$file];
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Contrat sources introuvable ou illisible : ' . $file);
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded) || ($decoded['schema'] ?? null) !== 'ezstudio.profile.sources.v1') {
            throw new RuntimeException('Contrat sources invalide : ' . $file);
        }
        $norm = static function (array $list, array $required): array {
            $out = [];
            foreach ($list as $e) {
                if (!is_array($e) || !is_string($e['domain'] ?? null)) {
                    throw new RuntimeException('Entrée domaine mal formée');
                }
                $entry = ['domain' => strtolower($e['domain']), 'match' => $e['match'] ?? 'exact'];
                foreach ($required as $k) {
                    if (!isset($e[$k]) || !is_string($e[$k])) {
                        throw new RuntimeException("Champ $k requis pour " . $e['domain']);
                    }
                    $entry[$k] = $e[$k];
                }
                $out[] = $entry;
            }
            return $out;
        };
        $whitelist = $norm(is_array($decoded['whitelist'] ?? null) ? $decoded['whitelist'] : [], []);
        $blacklist = $norm(is_array($decoded['blacklist'] ?? null) ? $decoded['blacklist'] : [], ['mode']);

        return self::$cache[$file] = [
            'whitelist' => $whitelist,
            'blacklist' => $blacklist,
            'domains' => array_map(static fn (array $w) => $w['domain'], $whitelist),
        ];
    }
}
