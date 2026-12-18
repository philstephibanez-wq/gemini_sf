<?php

declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Source de vérité déclarative des items de la fiche (contracts/PROFILE_ITEMS.json).
 *
 * - items : liste ordonnée avec libellé + type JSONL + flag enabled.
 * - whitelist (non vide) : seuls ces items sont actifs.
 * - blacklist : retirés ensuite.
 * - flag "llm": false (ex. item 1) : l'item est normalisé/affiché mais
 *   JAMAIS demandé au LLM (le prompt ne contient que les items llm=true).
 */
final class ProfileItemsContract
{
    /** @var array<string, array{items: array, ids: list<string>, labels: array<string,string>, llmIds: list<string>}> */
    private static array $cache = [];

    /** @return list<string> ids actifs, dans l'ordre du contrat */
    public static function ids(string $file): array
    {
        return self::load($file)['ids'];
    }

    /** @return array<string, string> id => libellé (pour la table Twig) */
    public static function rubriques(string $file): array
    {
        return self::load($file)['labels'];
    }

    /** @return list<string> ids demandés au LLM (llm != false, actifs) */
    public static function llmIds(string $file): array
    {
        return self::load($file)['llmIds'];
    }

    /** Liste des clés pour le prompt : "1a", "1b", ... */
    public static function promptKeys(string $file): string
    {
        return implode(', ', array_map(static fn (string $id) => '"' . $id . '"', self::llmIds($file)));
    }

    /** Lignes de définition pour le prompt : - "5a" : 5a — Capo (...) */
    public static function promptDefinitions(string $file): string
    {
        $data = self::load($file);
        $out = [];
        foreach ($data['llmIds'] as $id) {
            $out[] = '- ' . json_encode($id, JSON_UNESCAPED_UNICODE) . ' : ' . $data['items'][$id]['description'];
        }
        return implode("\n", $out);
    }

    private static function load(string $file): array
    {
        if (isset(self::$cache[$file])) {
            return self::$cache[$file];
        }
        if (!is_file($file) || !is_readable($file)) {
            throw new RuntimeException('Contrat items introuvable ou illisible : ' . $file);
        }
        $decoded = json_decode((string) file_get_contents($file), true);
        if (!is_array($decoded) || ($decoded['schema'] ?? null) !== 'ezstudio.profile.items.v1' || !is_array($decoded['items'] ?? null)) {
            throw new RuntimeException('Contrat items invalide : ' . $file);
        }

        $all = [];
        foreach ($decoded['items'] as $it) {
            if (!is_array($it) || !isset($it['id'], $it['label']) || !is_string($it['id']) || !is_string($it['label'])) {
                throw new RuntimeException('Item mal formé dans ' . $file);
            }
            $all[$it['id']] = [
                'label' => $it['label'],
                'description' => is_string($it['description'] ?? null) ? $it['description'] : $it['label'],
                'enabled' => ($it['enabled'] ?? true) !== false,
                'llm' => ($it['llm'] ?? true) !== false,
            ];
        }

        $whitelist = array_values(array_filter(array_map('strval', $decoded['whitelist'] ?? [])));
        $blacklist = array_values(array_filter(array_map('strval', $decoded['blacklist'] ?? [])));
        foreach (array_merge($whitelist, $blacklist) as $id) {
            if (!isset($all[$id])) {
                throw new RuntimeException("Item inconnu dans whitelist/blacklist de $file : $id");
            }
        }

        $active = $all;
        if ($whitelist !== []) {
            $active = array_intersect_key($all, array_flip($whitelist));
        }
        foreach ($blacklist as $id) {
            unset($active[$id]);
        }
        $active = array_filter($active, static fn (array $it) => $it['enabled']);

        // array_keys caste les clés numériques ("5") en int : on force string
        $ids = array_map('strval', array_keys($active));
        $labels = array_map(static fn (array $it) => $it['label'], $active);
        $llmIds = array_values(array_filter($ids, static fn (string $id) => $active[$id]['llm']));

        return self::$cache[$file] = ['items' => $all, 'ids' => $ids, 'labels' => $labels, 'llmIds' => $llmIds];
    }
}
