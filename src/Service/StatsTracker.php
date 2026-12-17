<?php
declare(strict_types=1);

namespace App\Service;

use RuntimeException;

/**
 * Gère le suivi local de consommation de tokens et d'appels API (stats.json).
 */
final readonly class StatsTracker
{
    public function __construct(
        private string $cacheDir,
        private string $statsFile,
        private string $jsonlFile,
        private string $defaultModel,
    ) {
    }

    public function ensureCacheDir(): void
    {
        if (!is_dir($this->cacheDir)) {
            if (!mkdir($this->cacheDir, 0775, true) && !is_dir($this->cacheDir)) {
                throw new RuntimeException('Impossible de créer le dossier de cache : ' . $this->cacheDir);
            }
        }
    }

    /**
     * @return array{
     *   totals: array{api_calls: int, cache_hits: int, prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int},
     *   by_model: array<string, array{api_calls: int, cache_hits: int, prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int}>,
     *   history: array<int, array<string, mixed>>,
     *   imported_keys: array<string, bool>
     * }
     */
    public function load(): array
    {
        $this->ensureCacheDir();
        $default = $this->emptyState();

        if (!is_file($this->statsFile)) {
            return $default;
        }

        $raw = json_decode((string) file_get_contents($this->statsFile), true);
        if (!is_array($raw) || !isset($raw['totals'])) {
            return $default;
        }

        return [
            'totals'        => array_merge($default['totals'], is_array($raw['totals'] ?? null) ? $raw['totals'] : []),
            'by_model'      => is_array($raw['by_model'] ?? null) ? $raw['by_model'] : [],
            'history'       => is_array($raw['history'] ?? null) ? $raw['history'] : [],
            'imported_keys' => is_array($raw['imported_keys'] ?? null) ? $raw['imported_keys'] : [],
        ];
    }

    /**
     * @param array<string, mixed> $stats
     */
    public function save(array $stats): void
    {
        $this->ensureCacheDir();
        file_put_contents(
            $this->statsFile,
            json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );
    }

    public function reset(): void
    {
        $this->save($this->emptyState());
    }

    /**
     * @param array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int} $usage
     * @return array<string, mixed>
     */
    public function record(
        string $model,
        string $titre,
        string $interprete,
        bool $fromCache,
        array $usage,
        ?string $timestamp = null
    ): array {
        $stats = $this->load();
        $mBucket = array_merge($this->emptyModelBucket(), $stats['by_model'][$model] ?? []);

        $pTok  = $fromCache ? 0 : (int) ($usage['prompt_tokens'] ?? 0);
        $cTok  = $fromCache ? 0 : (int) ($usage['candidates_tokens'] ?? 0);
        $thTok = $fromCache ? 0 : (int) ($usage['thoughts_tokens'] ?? 0);
        $tTok  = $fromCache ? 0 : (int) ($usage['total_tokens'] ?? ($pTok + $cTok + $thTok));

        if ($fromCache) {
            $stats['totals']['cache_hits']++;
            $mBucket['cache_hits']++;
        } else {
            $stats['totals']['api_calls']++;
            $stats['totals']['prompt_tokens']     += $pTok;
            $stats['totals']['candidates_tokens'] += $cTok;
            $stats['totals']['thoughts_tokens']   += $thTok;
            $stats['totals']['total_tokens']      += $tTok;

            $mBucket['api_calls']++;
            $mBucket['prompt_tokens']     += $pTok;
            $mBucket['candidates_tokens'] += $cTok;
            $mBucket['thoughts_tokens']   += $thTok;
            $mBucket['total_tokens']      += $tTok;
        }

        $stats['by_model'][$model] = $mBucket;

        array_unshift($stats['history'], [
            'timestamp'         => $timestamp ?? gmdate('c'),
            'titre'             => $titre,
            'interprete'        => $interprete,
            'model'             => $model,
            'from_cache'        => $fromCache,
            'prompt_tokens'     => $pTok,
            'candidates_tokens' => $cTok,
            'thoughts_tokens'   => $thTok,
            'total_tokens'      => $tTok,
        ]);

        $stats['history'] = array_slice($stats['history'], 0, 100);
        $this->save($stats);

        return $stats;
    }

    /**
     * @return array{stats: array<string, mixed>, imported_count: int}
     */
    public function importExistingCache(): array
    {
        $this->ensureCacheDir();
        $stats = $this->load();
        $importedCount = 0;

        $files = glob($this->cacheDir . '/*.json') ?: [];
        foreach ($files as $file) {
            $base = basename($file);
            if ($base === 'models.json' || $base === 'stats.json') {
                continue;
            }
            $importKey = 'cache_file:' . $base;
            if (isset($stats['imported_keys'][$importKey])) {
                continue;
            }

            $data = json_decode((string) file_get_contents($file), true);
            if (!is_array($data) || !isset($data['items']) || !is_array($data['items'])) {
                continue;
            }

            $model = (string) ($data['model'] ?? $this->defaultModel);
            if ($model === '') {
                $model = $this->defaultModel;
            }
            $ts = (string) ($data['cached_at'] ?? gmdate('c', (int) @filemtime($file)));
            $titre = (string) ($data['titre'] ?? '');
            $interprete = (string) ($data['interprete'] ?? '');
            $labelSong = ($titre !== '' || $interprete !== '')
                ? trim($titre . ' — ' . $interprete, ' —')
                : ('Fiche cache ' . substr(pathinfo($base, PATHINFO_FILENAME), 0, 10));

            $mBucket = array_merge($this->emptyModelBucket(), $stats['by_model'][$model] ?? []);
            $stats['totals']['cache_hits']++;
            $mBucket['cache_hits']++;
            $stats['by_model'][$model] = $mBucket;

            array_unshift($stats['history'], [
                'timestamp'         => $ts,
                'titre'             => $labelSong,
                'interprete'        => '',
                'model'             => $model,
                'from_cache'        => true,
                'prompt_tokens'     => 0,
                'candidates_tokens' => 0,
                'thoughts_tokens'   => 0,
                'total_tokens'      => 0,
            ]);

            $stats['imported_keys'][$importKey] = true;
            $importedCount++;
        }

        if (is_file($this->jsonlFile)) {
            $lines = file($this->jsonlFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
            foreach ($lines as $idx => $line) {
                $importKey = 'jsonl_line:' . hash('sha256', $idx . '|' . $line);
                if (isset($stats['imported_keys'][$importKey])) {
                    continue;
                }
                $row = json_decode($line, true);
                if (!is_array($row) || !isset($row['titre'])) {
                    continue;
                }

                $model = (string) ($row['model'] ?? $this->defaultModel);
                if ($model === '') {
                    $model = $this->defaultModel;
                }
                $titre = (string) ($row['titre'] ?? '');
                $interprete = (string) ($row['interprete'] ?? '');
                $ts = (string) ($row['timestamp'] ?? gmdate('c'));

                $mBucket = array_merge($this->emptyModelBucket(), $stats['by_model'][$model] ?? []);
                $stats['totals']['cache_hits']++;
                $mBucket['cache_hits']++;
                $stats['by_model'][$model] = $mBucket;

                array_unshift($stats['history'], [
                    'timestamp'         => $ts,
                    'titre'             => $titre,
                    'interprete'        => $interprete,
                    'model'             => $model,
                    'from_cache'        => true,
                    'prompt_tokens'     => 0,
                    'candidates_tokens' => 0,
                    'thoughts_tokens'   => 0,
                    'total_tokens'      => 0,
                ]);

                $stats['imported_keys'][$importKey] = true;
                $importedCount++;
            }
        }

        $stats['history'] = array_slice($stats['history'], 0, 100);
        $this->save($stats);

        return ['stats' => $stats, 'imported_count' => $importedCount];
    }

    /**
     * @return array<string, mixed>
     */
    private function emptyState(): array
    {
        return [
            'totals'        => $this->emptyModelBucket(),
            'by_model'      => [],
            'history'       => [],
            'imported_keys' => [],
        ];
    }

    /**
     * @return array{api_calls: int, cache_hits: int, prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int}
     */
    private function emptyModelBucket(): array
    {
        return [
            'api_calls'         => 0,
            'cache_hits'        => 0,
            'prompt_tokens'     => 0,
            'candidates_tokens' => 0,
            'thoughts_tokens'   => 0,
            'total_tokens'      => 0,
        ];
    }
}
