<?php
declare(strict_types=1);

namespace App\Service;

use RuntimeException;
use stdClass;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Throwable;

/**
 * Service métier d'interrogation de l'API Gemini (Google Search Grounding + cache SHA-256).
 */
final readonly class ProfileExpertiseEngine
{
    public function __construct(
        private HttpClientInterface $httpClient,
        private PromptLoader $promptLoader,
        private StatsTracker $statsTracker,
        private string $apiKey,
        private string $defaultModel,
        private string $cacheDir,
        private string $itemsFile,
        private string $sourcesFile,
    ) {
    }

    /** @var list<non-empty-string> — items actifs, ordre du contrat déclaratif contracts/PROFILE_ITEMS.json */
    private function cles(): array
    {
        return ProfileItemsContract::ids($this->itemsFile);
    }

    public function getDefaultModel(): string
    {
        return $this->defaultModel;
    }

    /**
     * Liste les modèles Gemini compatibles generateContent (mise en cache 24h).
     *
     * @return array<string, string>
     */
    public function listAvailableModels(bool $forceRefresh = false): array
    {
        $this->statsTracker->ensureCacheDir();
        $cacheFile = $this->cacheDir . '/models.json';

        if (!$forceRefresh && is_file($cacheFile) && (time() - filemtime($cacheFile)) < 86400) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && count($cached) > 0) {
                return $cached;
            }
        }

        if ($this->apiKey === '') {
            return [$this->defaultModel => 'Gemini 4 Hydrogen (' . $this->defaultModel . ')'];
        }

        try {
            $response = $this->httpClient->request(
                'GET',
                'https://generativelanguage.googleapis.com/v1beta/models?pageSize=100',
                [
                    'headers' => ['x-goog-api-key' => $this->apiKey],
                    'timeout' => 15,
                ]
            );

            if ($response->getStatusCode() !== 200) {
                return [$this->defaultModel => 'Gemini 4 Hydrogen (' . $this->defaultModel . ')'];
            }

            $data = $response->toArray(false);
            $models = [];
            foreach (($data['models'] ?? []) as $m) {
                $name = (string) ($m['name'] ?? '');
                $methods = $m['supportedGenerationMethods'] ?? [];
                if (!str_starts_with($name, 'models/gemini-')) {
                    continue;
                }
                if (!in_array('generateContent', $methods, true)) {
                    continue;
                }
                $shortId = substr($name, strlen('models/'));
                // Modèles incompatibles avec notre expert (grounding seul) :
                // computer-use exige l'outil Computer Use -> HTTP 400, on les exclut.
                if (preg_match('/(embedding|imagen|veo|lyria|aqa|tts|computer-use)/i', $shortId)) {
                    continue;
                }
                $display = (string) ($m['displayName'] ?? $shortId);
                $models[$shortId] = sprintf('%s (%s)', $display, $shortId);
            }

            if (!isset($models[$this->defaultModel])) {
                $models = [$this->defaultModel => 'Gemini 4 Hydrogen (' . $this->defaultModel . ')'] + $models;
            }

            ksort($models);
            file_put_contents($cacheFile, json_encode($models, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));

            return $models;
        } catch (Throwable) {
            return [$this->defaultModel => 'Gemini 4 Hydrogen (' . $this->defaultModel . ')'];
        }
    }

    /**
     * Analyse une chanson via Gemini ou retourne le résultat mis en cache.
     *
     * @return array<string, mixed>
     */
    public function expertiser(
        string $titre,
        string $interprete,
        string $duree = '',
        ?string $model = null,
        bool $bypassCache = false,
        ?string $audioSha = null,
        ?string $audioFingerprint = null
    ): array {
        if ($this->apiKey === '') {
            throw new RuntimeException("Variable d'environnement GEMINI_API_KEY manquante dans .env ou .env.local.");
        }

        $selectedModel = ($model !== null && $model !== '') ? $model : $this->defaultModel;
        $promptText    = $this->promptLoader->load();
        $cacheFile     = $this->getCacheFilePath($titre, $interprete, $duree, $selectedModel, $promptText, $audioSha ?? '');

        if (!$bypassCache && is_file($cacheFile)) {
            $cached = json_decode((string) file_get_contents($cacheFile), true);
            if (is_array($cached) && isset($cached['items']) && is_array($cached['items'])) {
                $cached['from_cache'] = true;
                $cached['usage'] = [
                    'prompt_tokens'     => 0,
                    'candidates_tokens' => 0,
                    'thoughts_tokens'   => 0,
                    'total_tokens'      => 0,
                ];
                return $cached;
            }
        }

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode($selectedModel)
        );

        $payload = [
            'systemInstruction' => [
                'parts' => [
                    ['text' => $promptText],
                ],
            ],
            'contents' => [
                [
                    'role' => 'user',
                    'parts' => [
                        [
                            'text' => json_encode([
                                'titre'      => $titre,
                                'interprete' => $interprete,
                                'duree'      => $duree !== '' ? $duree : null,
                                // ancre catalogue plateforme (lecture seule) : version exacte de l'enregistrement
                                'audio_sha256' => $audioSha,
                                'audio_fingerprint' => $audioFingerprint !== null ? mb_substr($audioFingerprint, 0, 64) . '…' : null,
                            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                        ],
                    ],
                ],
            ],
            'tools' => [
                ['google_search' => new stdClass()],
            ],
            'generationConfig' => [
                'temperature'      => 0.1,
                'responseMimeType' => 'application/json',
                'thinkingConfig'   => [
                    'thinkingBudget' => 2048,
                ],
            ],
        ];

        $response = $this->httpClient->request('POST', $url, [
            'headers' => [
                'Content-Type'   => 'application/json',
                'x-goog-api-key' => $this->apiKey,
            ],
            'json'         => $payload,
            'timeout'      => 240,
            'max_duration' => 240,
        ]);

        $httpCode = $response->getStatusCode();
        $rawBody  = $response->getContent(false);
        $decoded  = json_decode($rawBody, true);

        if ($httpCode < 200 || $httpCode >= 300) {
            $msg = is_array($decoded) ? ($decoded['error']['message'] ?? $rawBody) : $rawBody;
            throw new RuntimeException("Erreur API Gemini (HTTP $httpCode) : $msg");
        }

        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
        $jsonText = null;
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text']) && trim($part['text']) !== '') {
                $jsonText = $part['text'];
                break;
            }
        }

        if ($jsonText === null) {
            throw new RuntimeException('Réponse Gemini inattendue : contenu texte absent.');
        }

        $cleanJson = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($jsonText)) ?? trim($jsonText);
        $fiche = json_decode($cleanJson, true);
        if (!is_array($fiche)) {
            throw new RuntimeException("Le texte retourné n'est pas un JSON valide : $jsonText");
        }

        $resultatNormalise = [];
        foreach ($this->cles() as $cle) {
            $item = $fiche[$cle] ?? null;
            $rawUrls = (is_array($item) && isset($item['urls']) && is_array($item['urls'])) ? $item['urls'] : [];
            $rawValeur = is_array($item) && array_key_exists('valeur', $item) ? $item['valeur'] : null;

            $resultatNormalise[$cle] = [
                'valeur' => $this->formatValeur($cle, $rawValeur),
                'detail' => is_array($item) && isset($item['detail']) ? (string) $item['detail'] : 'Information non renseignée.',
                'urls'   => $rawUrls,
            ];
        }

        $enriched = is_array($decoded)
            ? $this->enrichGrounding($decoded, $resultatNormalise)
            : ['sources' => [], 'items' => $resultatNormalise];

        $um = is_array($decoded['usageMetadata'] ?? null) ? $decoded['usageMetadata'] : [];
        $pTok  = (int) ($um['promptTokenCount'] ?? 0);
        $cTok  = (int) ($um['candidatesTokenCount'] ?? 0);
        $thTok = (int) ($um['thoughtsTokenCount'] ?? 0);
        $tTok  = (int) ($um['totalTokenCount'] ?? ($pTok + $cTok + $thTok));

        $bundle = [
            'titre'      => $titre,
            'interprete' => $interprete,
            'items'      => $enriched['items'],
            'sources'    => $enriched['sources'],
            'sources_filtrees' => $enriched['sources_filtrees'] ?? [],
            'sources_stats' => $enriched['sources_stats'] ?? ['grounding_chunks' => 0, 'urls_modele' => 0, 'retenues' => 0, 'filtrees' => 0],
            'usage'      => [
                'prompt_tokens'     => $pTok,
                'candidates_tokens' => $cTok,
                'thoughts_tokens'   => $thTok,
                'total_tokens'      => $tTok,
            ],
            'from_cache' => false,
            'cached_at'  => gmdate('c'),
            'model'      => $selectedModel,
            'audio_sha256' => $audioSha,
            'audio_fingerprint' => $audioFingerprint,
        ];

        file_put_contents(
            $cacheFile,
            json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $bundle;
    }

    /**
     * Sérialise la fiche en une ligne JSONL unique.
     *
     * @param array<string, mixed> $bundle
     */
    public function formatJsonl(string $titre, string $interprete, string $duree, array $bundle): string
    {
        $enregistrement = [
            'titre'      => $titre,
            'interprete' => $interprete,
            'duree'      => $duree !== '' ? $duree : null,
            'audio_sha256' => $bundle['audio_sha256'] ?? null,
            'audio_fingerprint' => $bundle['audio_fingerprint'] ?? null,
            'model'      => $bundle['model'],
            'from_cache' => $bundle['from_cache'],
            'usage'      => $bundle['usage'],
            'timestamp'  => $bundle['cached_at'],
            'items'      => $bundle['items'],
            'sources'    => $bundle['sources'],
            'sources_filtrees' => $bundle['sources_filtrees'] ?? [],
            'sources_stats' => $bundle['sources_stats'] ?? null,
        ];

        return json_encode($enregistrement, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }

    private function getCacheFilePath(
        string $titre,
        string $interprete,
        string $duree,
        string $model,
        string $systemInstruction,
        string $audioSha = ''
    ): string {
        $this->statsTracker->ensureCacheDir();
        $norm = static fn(string $s): string => mb_strtolower(trim(preg_replace('/\s+/', ' ', $s) ?? $s), 'UTF-8');
        $key = implode('|', [
            'agnostique-v3', // v2 : hash sources.json dans la clé ; v3 : résolution des redirects vertexaisearch avant filtrage
            hash('sha256', $systemInstruction),
            is_file($this->sourcesFile) ? hash_file('sha256', $this->sourcesFile) : 'no-sources',
            $norm($model),
            $norm($titre),
            $norm($interprete),
            $norm($duree),
            $norm($audioSha), // ancre catalogue : une autre version = un autre cache
        ]);

        return $this->cacheDir . '/' . hash('sha256', $key) . '.json';
    }

    private function formatValeur(string $cle, mixed $valeur): string
    {
        if ($valeur === null) {
            return 'Non renseigné';
        }

        if (is_string($valeur)) {
            $trimmed = trim($valeur);
            return $trimmed !== '' ? $trimmed : 'Non renseigné';
        }

        if (is_int($valeur) || is_float($valeur)) {
            if ($cle === '2') {
                $sec = (int) round((float) $valeur);
                $min = intdiv($sec, 60);
                $rem = $sec % 60;
                return sprintf('%d s (%d:%02d)', $sec, $min, $rem);
            }
            return (string) $valeur;
        }

        if (is_array($valeur)) {
            if ($cle === '1') {
                $title = trim((string) ($valeur['title'] ?? ''));
                $artist = trim((string) ($valeur['artist'] ?? ''));
                $ver = trim((string) ($valeur['recording_version'] ?? ''));
                $base = trim($title . ($artist !== '' ? ' — ' . $artist : ''));
                if ($ver !== '') {
                    $base .= ' (' . $ver . ')';
                }
                return $base !== '' ? $base : 'Non renseigné';
            }

            if ($cle === '3') {
                $num = $valeur['numerator'] ?? null;
                $den = $valeur['denominator'] ?? null;
                if ($num !== null && $den !== null) {
                    return sprintf('%s/%s', (string) $num, (string) $den);
                }
            }

            if ($cle === '4') {
                $bpm = $valeur['bpm'] ?? null;
                $unit = trim((string) ($valeur['unit'] ?? 'noire'));
                if ($bpm !== null) {
                    return sprintf('%s BPM (%s)', (string) $bpm, $unit !== '' ? $unit : 'noire');
                }
            }

            if ($cle === '5') {
                $tonic = trim((string) ($valeur['tonic'] ?? ''));
                $mode = trim((string) ($valeur['mode'] ?? ''));
                $combined = trim($tonic . ' ' . $mode);
                return $combined !== '' ? $combined : 'Non renseigné';
            }

            $parts = [];
            foreach ($valeur as $entry) {
                if (is_scalar($entry) && (string) $entry !== '') {
                    $parts[] = (string) $entry;
                } elseif (is_array($entry)) {
                    $parts[] = json_encode($entry, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?: '';
                }
            }
            $parts = array_values(array_filter($parts, static fn(string $s): bool => $s !== ''));
            return count($parts) > 0 ? implode(', ', $parts) : 'Non renseigné';
        }

        return 'Non renseigné';
    }

    private function formatLinkLabel(string $url, string $title = ''): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $host = preg_replace('/^www\./i', '', $host) ?? $host;

        if ($host === '' || str_contains($host, 'vertexaisearch.cloud.google.com')) {
            $fromTitle = $this->extractSiteNameFromTitle($title);
            if ($fromTitle !== null) {
                return $fromTitle;
            }

            $resolvedHost = $this->resolveRedirectHost($url);
            if ($resolvedHost !== null) {
                return $resolvedHost;
            }

            $cleanTitle = trim($title);
            if ($cleanTitle !== '') {
                return mb_strlen($cleanTitle) > 42 ? mb_substr($cleanTitle, 0, 39) . '…' : $cleanTitle;
            }

            return 'Lien non résolu';
        }

        return $host;
    }

    private function extractSiteNameFromTitle(string $title): ?string
    {
        $clean = trim($title);
        if ($clean === '') {
            return null;
        }

        if (preg_match('/(?:\s+[|\-–—]\s+)([^|\-–—]{2,45})$/u', $clean, $m)) {
            $candidate = trim($m[1]);
            if ($candidate !== '' && mb_strtolower($candidate, 'UTF-8') !== 'source web') {
                return $candidate;
            }
        }

        return mb_strlen($clean) > 42 ? mb_substr($clean, 0, 39) . '…' : $clean;
    }

    private function resolveRedirectHost(string $url): ?string
    {
        $this->statsTracker->ensureCacheDir();
        $mapFile = $this->cacheDir . '/resolved_hosts.json';
        $map = [];
        if (is_file($mapFile)) {
            $decoded = json_decode((string) file_get_contents($mapFile), true);
            if (is_array($decoded)) {
                $map = $decoded;
            }
        }

        if (array_key_exists($url, $map)) {
            return is_string($map[$url]) && $map[$url] !== '' ? $map[$url] : null;
        }

        $resolvedHost = null;
        try {
            $resp = $this->httpClient->request('HEAD', $url, [
                'max_redirects' => 0,
                'timeout'       => 5,
            ]);
            $headers = $resp->getHeaders(false);
            $location = $headers['location'][0] ?? null;
            if (is_string($location) && $location !== '') {
                $targetHost = (string) (parse_url($location, PHP_URL_HOST) ?? '');
                $targetHost = preg_replace('/^www\./i', '', $targetHost) ?? $targetHost;
                if ($targetHost !== '' && !str_contains($targetHost, 'vertexaisearch.cloud.google.com')) {
                    $resolvedHost = $targetHost;
                }
            }
        } catch (Throwable) {
            $resolvedHost = null;
        }

        $map[$url] = $resolvedHost;
        file_put_contents(
            $mapFile,
            json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
        );

        return $resolvedHost;
    }

    /**
     * @param array<string, mixed> $decodedResponse
     * @param array<string, array<string, mixed>> $items
     * @return array{sources: array<int, array{title: string, label: string, url: string}>, items: array<string, array<string, mixed>>}
     */
    /**
     * Host effectif d'une URL de source : les redirects Google
     * (vertexaisearch.cloud.google.com/grounding-api-redirect/...) sont résolus
     * (HEAD + cache resolved_hosts.json) pour matcher la whitelist sur le VRAI domaine.
     */
    private function effectiveHost(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        if (str_contains($host, 'vertexaisearch.cloud.google.com')) {
            return $this->resolveRedirectHost($uri) ?? $host;
        }
        return $host;
    }

    private function enrichGrounding(array $decodedResponse, array $items): array
    {
        $meta     = $decodedResponse['candidates'][0]['groundingMetadata'] ?? [];
        $chunks   = $meta['groundingChunks'] ?? [];
        $supports = $meta['groundingSupports'] ?? [];

        $indexedChunks = [];
        $sources = [];
        $sourcesFiltrees = [];
        $groundingTotal = count($chunks);
        $urlsModeleTotal = 0;
        $seenGlobalUrl = [];
        $labelCountsGlobal = [];

        $appendGlobalSource = static function (string $url, string $baseLabel, string $title = '') use (
            &$sources,
            &$seenGlobalUrl,
            &$labelCountsGlobal
        ): void {
            if ($url === '' || isset($seenGlobalUrl[$url])) {
                return;
            }
            $seenGlobalUrl[$url] = true;
            $labelCountsGlobal[$baseLabel] = ($labelCountsGlobal[$baseLabel] ?? 0) + 1;
            $uniqueLabel = $labelCountsGlobal[$baseLabel] === 1
                ? $baseLabel
                : sprintf('%s (%d)', $baseLabel, $labelCountsGlobal[$baseLabel]);

            $sources[] = [
                'title' => $title !== '' ? $title : $uniqueLabel,
                'label' => $uniqueLabel,
                'url'   => $url,
            ];
        };

        foreach ($chunks as $idx => $chunk) {
            $uri   = trim((string) ($chunk['web']['uri'] ?? ''));
            $title = trim((string) ($chunk['web']['title'] ?? ''));
            // Whitelist/blacklist déclarative des domaines sources (contracts/PROFILE_SOURCES.json).
            // Consulté mais NON retenu -> gardé à part (liste exhaustive "consultés").
            if ($uri === '') {
                continue;
            }
            $effHost = $this->effectiveHost($uri);
            if ($effHost === null || !ProfileSourcesContract::isAllowedHost($this->sourcesFile, $effHost)) {
                if (!isset($seenGlobalUrl[$uri])) {
                    $seenGlobalUrl[$uri] = true;
                    $sourcesFiltrees[] = [
                        'title' => $title !== '' ? $title : $uri,
                        'label' => $this->formatLinkLabel($uri, $title),
                        'url'   => $uri,
                        'motif' => ($effHost !== null && ProfileSourcesContract::isPenalizedHost($this->sourcesFile, $effHost)) ? 'blacklist (pénalisé)' : 'hors whitelist',
                    ];
                }
                continue;
            }
            $baseLabel = $this->formatLinkLabel($uri, $title);
            $indexedChunks[(int) $idx] = [
                'title' => $title !== '' ? $title : $baseLabel,
                'label' => $baseLabel,
                'url'   => $uri,
            ];

            $appendGlobalSource($uri, $baseLabel, $title);
        }

        $urlsParCle = [];
        foreach ($supports as $sup) {
            $segText  = (string) ($sup['segment']['text'] ?? '');
            $chunkIds = $sup['groundingChunkIndices'] ?? [];
            if ($segText === '' || !is_array($chunkIds)) {
                continue;
            }
            if (preg_match_all('/"(1a|1b|1c|5a|5b|[1-9])"\s*:/', $segText, $m)) {
                foreach ($m[1] as $cleDetectee) {
                    foreach ($chunkIds as $cid) {
                        if (isset($indexedChunks[(int) $cid])) {
                            $urlsParCle[$cleDetectee][] = $indexedChunks[(int) $cid];
                        }
                    }
                }
            }
        }

        $itemsEnrichis = [];
        foreach ($this->cles() as $cle) {
            if (!isset($items[$cle])) {
                continue;
            }
            $item = $items[$cle];
            $refs = [];
            $seenItemUrl = [];
            $labelCountsItem = [];

            $appendRef = static function (string $url, string $baseLabel) use (
                &$refs,
                &$seenItemUrl,
                &$labelCountsItem,
                $appendGlobalSource
            ): void {
                if ($url === '' || isset($seenItemUrl[$url])) {
                    return;
                }
                $seenItemUrl[$url] = true;
                $labelCountsItem[$baseLabel] = ($labelCountsItem[$baseLabel] ?? 0) + 1;
                $uniqueLabel = $labelCountsItem[$baseLabel] === 1
                    ? $baseLabel
                    : sprintf('%s (%d)', $baseLabel, $labelCountsItem[$baseLabel]);

                $refs[] = [
                    'label' => $uniqueLabel,
                    'url'   => $url,
                ];

                $appendGlobalSource($url, $baseLabel);
            };

            foreach (($urlsParCle[$cle] ?? []) as $ref) {
                $appendRef((string) $ref['url'], (string) $ref['label']);
            }

            $urlsModele = is_array($item['urls'] ?? null) ? $item['urls'] : [];
            $urlsModeleTotal += count($urlsModele);
            foreach ($urlsModele as $rawUrl) {
                $u = trim((string) $rawUrl);
                if ($u === '' || !filter_var($u, FILTER_VALIDATE_URL)) {
                    continue;
                }
                $effHost = $this->effectiveHost($u);
                if ($effHost === null || !ProfileSourcesContract::isAllowedHost($this->sourcesFile, $effHost)) {
                    if (!isset($seenGlobalUrl[$u])) {
                        $seenGlobalUrl[$u] = true;
                        $sourcesFiltrees[] = [
                            'title' => $u,
                            'label' => $this->formatLinkLabel($u),
                            'url'   => $u,
                            'motif' => ($effHost !== null && ProfileSourcesContract::isPenalizedHost($this->sourcesFile, $effHost)) ? 'blacklist (pénalisé)' : 'hors whitelist',
                        ];
                    }
                    continue;
                }
                $appendRef($u, $this->formatLinkLabel($u));
            }

            $itemsEnrichis[$cle] = [
                'valeur' => $item['valeur'],
                'detail' => $item['detail'],
                'refs'   => $refs,
            ];
        }

        return [
            'sources' => $sources,
            'sources_filtrees' => $sourcesFiltrees,
            'sources_stats' => [
                'grounding_chunks' => $groundingTotal,
                'urls_modele' => $urlsModeleTotal,
                'retenues' => count($sources),
                'filtrees' => count($sourcesFiltrees),
            ],
            'items'   => $itemsEnrichis,
        ];
    }
}