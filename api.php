<?php
/**
 * GitHub Repositories Manager & Explorer - Backend API
 * Target: https://github.com/khaledtaha-tech/All_Repos
 *
 * Handles:
 * - GitHub REST API authentication and communication
 * - Complete pagination (fetching all pages without truncation)
 * - Rate limit inspection and reporting
 * - Secure token handling from config.php or environment
 * - Local file caching for performance and rate-limit conservation
 */

// Set JSON output headers
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');

// Disable error display in JSON stream; errors are returned as JSON
error_reporting(E_ALL);
ini_set('display_errors', '0');

// Load configuration
$configFile = __DIR__ . '/config.php';
$exampleConfigFile = __DIR__ . '/config.example.php';

if (file_exists($configFile)) {
    $config = require $configFile;
} elseif (file_exists($exampleConfigFile)) {
    $config = require $exampleConfigFile;
} else {
    echo json_encode([
        'success' => false,
        'error' => 'Configuration file missing. Please create config.php based on config.example.php.',
        'code' => 'CONFIG_MISSING'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Token validation
$token = trim($config['github_token'] ?? '');
if (empty($token) || $token === 'YOUR_GITHUB_PERSONAL_ACCESS_TOKEN_HERE') {
    $envToken = getenv('GITHUB_TOKEN');
    if (!empty($envToken)) {
        $token = trim($envToken);
    }
}

$action = $_GET['action'] ?? 'repos';
$forceRefresh = isset($_GET['refresh']) && ($_GET['refresh'] === '1' || $_GET['refresh'] === 'true');

// Persistent Metadata Storage (data/metadata.json with fallback to cache/metadata.json)
$metadataDir = __DIR__ . '/data';
$metadataFile = $metadataDir . '/metadata.json';
$fallbackMetadataFile = __DIR__ . '/cache/metadata.json';

function getStoredMetadata(): array {
    global $metadataFile, $fallbackMetadataFile;

    $fileToRead = file_exists($metadataFile) ? $metadataFile : (file_exists($fallbackMetadataFile) ? $fallbackMetadataFile : null);
    if ($fileToRead) {
        $raw = @file_get_contents($fileToRead);
        if ($raw) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                return [
                    'database' => (array)($decoded['database'] ?? []),
                    'auth' => (array)($decoded['auth'] ?? []),
                    'ai_tool' => (array)($decoded['ai_tool'] ?? []),
                    'prompt_tool' => (array)($decoded['prompt_tool'] ?? []),
                    'live_url' => (array)($decoded['live_url'] ?? []),
                    'deployed_branch' => (array)($decoded['deployed_branch'] ?? []),
                    'extra_deployments' => (array)($decoded['extra_deployments'] ?? []),
                    'notes' => (array)($decoded['notes'] ?? ['completed' => '', 'next_steps' => '']),
                    'updated_at' => $decoded['updated_at'] ?? null,
                ];
            }
        }
    }

    return [
        'database' => [],
        'auth' => [],
        'ai_tool' => [],
        'prompt_tool' => [],
        'live_url' => [],
        'deployed_branch' => [],
        'extra_deployments' => [],
        'notes' => ['completed' => '', 'next_steps' => ''],
        'updated_at' => null,
    ];
}

function saveStoredMetadata(array $metadata): bool {
    global $metadataDir, $metadataFile, $fallbackMetadataFile;

    if (!is_dir($metadataDir)) {
        @mkdir($metadataDir, 0755, true);
    }

    $targetFile = (is_dir($metadataDir) && is_writable($metadataDir)) ? $metadataFile : $fallbackMetadataFile;
    if ($targetFile === $fallbackMetadataFile) {
        $fallbackDir = dirname($fallbackMetadataFile);
        if (!is_dir($fallbackDir)) {
            @mkdir($fallbackDir, 0755, true);
        }
    }

    $payload = [
        'version' => 1,
        'updated_at' => date('c'),
        'database' => (array)($metadata['database'] ?? []),
        'auth' => (array)($metadata['auth'] ?? []),
        'ai_tool' => (array)($metadata['ai_tool'] ?? []),
        'prompt_tool' => (array)($metadata['prompt_tool'] ?? []),
        'live_url' => (array)($metadata['live_url'] ?? []),
        'deployed_branch' => (array)($metadata['deployed_branch'] ?? []),
        'extra_deployments' => (array)($metadata['extra_deployments'] ?? []),
        'notes' => [
            'completed' => (string)($metadata['notes']['completed'] ?? ''),
            'next_steps' => (string)($metadata['notes']['next_steps'] ?? ''),
        ],
    ];

    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    return @file_put_contents($targetFile, $json, LOCK_EX) !== false;
}

// Metadata read/write endpoint (persistent file-based storage)
if ($action === 'metadata' || $action === 'save_metadata' || $action === 'sync_metadata') {
    $metadata = getStoredMetadata();

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $rawInput = file_get_contents('php://input');
        $input = json_decode($rawInput, true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        // Case 1: Batch / Full synchronization
        if (!empty($input['batch']) || isset($input['metadata']) || !empty($input['full_sync']) || $action === 'save_metadata' || $action === 'sync_metadata') {
            $batchData = $input['metadata'] ?? $input;
            if (is_array($batchData)) {
                $isFullSync = !empty($input['full_sync']) || ($action === 'save_metadata' && isset($input['metadata']));
                foreach (['database', 'auth', 'ai_tool', 'prompt_tool', 'live_url', 'deployed_branch', 'extra_deployments'] as $field) {
                    if (isset($batchData[$field]) && is_array($batchData[$field])) {
                        if ($isFullSync) {
                            $metadata[$field] = $batchData[$field];
                        } else {
                            $metadata[$field] = array_merge($metadata[$field] ?? [], $batchData[$field]);
                        }
                    }
                }
                if (isset($batchData['notes']) && is_array($batchData['notes'])) {
                    $metadata['notes'] = [
                        'completed' => (string)($batchData['notes']['completed'] ?? ''),
                        'next_steps' => (string)($batchData['notes']['next_steps'] ?? ''),
                    ];
                }
                saveStoredMetadata($metadata);
                echo json_encode([
                    'success' => true,
                    'message' => 'Metadata synced and persisted successfully',
                    'metadata' => $metadata,
                    'saved_at' => date('c'),
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
                exit;
            }
        }

        // Case 2: Single field update
        $repoName = trim((string)($input['repo'] ?? $input['name'] ?? ''));
        $repoId = !empty($input['repo_id']) ? (string)$input['repo_id'] : null;
        $field = trim((string)($input['field'] ?? ''));
        $rawVal = $input['value'] ?? '';
        $value = is_array($rawVal) ? $rawVal : trim((string)$rawVal);

        // Normalize field names
        if ($field === 'db' || $field === 'db_tracker') $field = 'database';
        if ($field === 'auth_tracker') $field = 'auth';
        if ($field === 'ai' || $field === 'ai_tools') $field = 'ai_tool';
        if ($field === 'prompt' || $field === 'prompt_tools') $field = 'prompt_tool';
        if ($field === 'custom_live_url' || $field === 'live' || $field === 'live_app') $field = 'live_url';
        if ($field === 'branch' || $field === 'publish_branch' || $field === 'deploy_branch') $field = 'deployed_branch';
        if ($field === 'deployments' || $field === 'branch_deployments') $field = 'extra_deployments';

        $validFields = ['database', 'auth', 'ai_tool', 'prompt_tool', 'live_url', 'deployed_branch', 'extra_deployments'];
        if (empty($repoName) || !in_array($field, $validFields, true)) {
            http_response_code(400);
            echo json_encode([
                'success' => false,
                'error' => 'Invalid parameters. "repo" and a valid "field" (database, auth, ai_tool, prompt_tool, live_url, deployed_branch, extra_deployments) are required.',
                'code' => 'INVALID_PARAMS',
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            exit;
        }

        if (!isset($metadata[$field]) || !is_array($metadata[$field])) {
            $metadata[$field] = [];
        }

        if ($field === 'extra_deployments') {
            if (is_string($value)) {
                $decodedVal = json_decode($value, true);
                $value = is_array($decodedVal) ? $decodedVal : [];
            }
            if (empty($value)) {
                unset($metadata['extra_deployments'][$repoName]);
                if ($repoId) {
                    unset($metadata['extra_deployments'][$repoId]);
                }
            } else {
                $cleanList = array_values((array)$value);
                $metadata['extra_deployments'][$repoName] = $cleanList;
                if ($repoId) {
                    $metadata['extra_deployments'][$repoId] = $cleanList;
                }
            }
        } else {
            if ($value === '' || $value === 'none') {
                unset($metadata[$field][$repoName]);
                if ($repoId) {
                    unset($metadata[$field][$repoId]);
                }
            } else {
                $metadata[$field][$repoName] = $value;
                if ($repoId) {
                    $metadata[$field][$repoId] = $value;
                }
            }
        }

        saveStoredMetadata($metadata);

        echo json_encode([
            'success' => true,
            'updated' => [
                'repo' => $repoName,
                'repo_id' => $repoId,
                'field' => $field,
                'value' => $value,
            ],
            'metadata' => $metadata,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    // GET request: Return all stored metadata
    echo json_encode([
        'success' => true,
        'metadata' => $metadata,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// If action is checking status/health
if ($action === 'status') {
    $isConfigured = !empty($token) && $token !== 'YOUR_GITHUB_PERSONAL_ACCESS_TOKEN_HERE';
    echo json_encode([
        'success' => true,
        'configured' => $isConfigured,
        'cache_enabled' => !empty($config['cache_enabled']),
        'cache_ttl' => $config['cache_ttl'] ?? 300,
        'target_repo' => 'https://github.com/khaledtaha-tech/All_Repos'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// If token is still unconfigured
if (empty($token) || $token === 'YOUR_GITHUB_PERSONAL_ACCESS_TOKEN_HERE') {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'GitHub Personal Access Token is not configured. Please add your token to config.php or set the GITHUB_TOKEN environment variable.',
        'code' => 'TOKEN_REQUIRED',
        'help' => 'Generate a token at https://github.com/settings/tokens with "repo" scope, then paste it in config.php.'
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// Cache setup
$cacheDir = __DIR__ . '/cache';
$cacheFile = $cacheDir . '/repos_cache.json';
$cacheEnabled = !empty($config['cache_enabled']);
$cacheTtl = (int)($config['cache_ttl'] ?? 300);

if ($cacheEnabled && !$forceRefresh && file_exists($cacheFile)) {
    $cacheMtime = filemtime($cacheFile);
    if ((time() - $cacheMtime) < $cacheTtl) {
        $cachedData = file_get_contents($cacheFile);
        $decodedCache = json_decode($cachedData, true);
        if (is_array($decodedCache) && isset($decodedCache['repositories'])) {
            $currentMetadata = getStoredMetadata();
            $decodedCache['metadata'] = $currentMetadata;

            if (is_array($decodedCache['repositories'])) {
                foreach ($decodedCache['repositories'] as &$cRepo) {
                    $rName = $cRepo['name'] ?? '';
                    $rId = isset($cRepo['id']) ? (string)$cRepo['id'] : '';
                    if (!isset($cRepo['branches']) || !is_array($cRepo['branches']) || empty($cRepo['branches'])) {
                        $cRepo['branches'] = [$cRepo['default_branch'] ?? 'main'];
                    }
                    $cRepo['user_metadata'] = [
                        'database' => $currentMetadata['database'][$rName] ?? ($currentMetadata['database'][$rId] ?? null),
                        'auth' => $currentMetadata['auth'][$rName] ?? ($currentMetadata['auth'][$rId] ?? null),
                        'ai_tool' => $currentMetadata['ai_tool'][$rName] ?? ($currentMetadata['ai_tool'][$rId] ?? null),
                        'prompt_tool' => $currentMetadata['prompt_tool'][$rName] ?? ($currentMetadata['prompt_tool'][$rId] ?? null),
                        'live_url' => $currentMetadata['live_url'][$rName] ?? ($currentMetadata['live_url'][$rId] ?? null),
                        'deployed_branch' => $currentMetadata['deployed_branch'][$rName] ?? ($currentMetadata['deployed_branch'][$rId] ?? null),
                        'extra_deployments' => (array)($currentMetadata['extra_deployments'][$rName] ?? ($currentMetadata['extra_deployments'][$rId] ?? [])),
                    ];
                }
                unset($cRepo);
            }

            $decodedCache['cached'] = true;
            $decodedCache['cached_age_seconds'] = time() - $cacheMtime;
            $decodedCache['cached_at'] = date('c', $cacheMtime);
            echo json_encode($decodedCache, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
            exit;
        }
    }
}

/**
 * Execute a GitHub API cURL request
 *
 * @param string $endpoint Full API URL or relative path
 * @param string $token GitHub PAT
 * @param array $config Configuration settings
 * @return array [ 'status' => int, 'body' => string, 'headers' => array, 'error' => string ]
 */
function makeGitHubRequest(string $endpoint, string $token, array $config): array {
    $url = (strpos($endpoint, 'http') === 0) ? $endpoint : rtrim($config['api_base_url'] ?? 'https://api.github.com', '/') . '/' . ltrim($endpoint, '/');

    $ch = curl_init();
    $responseHeaders = [];

    curl_setopt($ch, CURLOPT_URL, $url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_TIMEOUT, (int)($config['timeout'] ?? 30));
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
    curl_setopt($ch, CURLOPT_USERAGENT, $config['user_agent'] ?? 'All-Repos-Explorer/1.0');
    
    // HTTP Headers for GitHub REST API v3 / 2022-11-28
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ]);

    // Parse header fields into an associative array
    curl_setopt($ch, CURLOPT_HEADERFUNCTION, function($curl, $headerLine) use (&$responseHeaders) {
        $len = strlen($headerLine);
        $parts = explode(':', $headerLine, 2);
        if (count($parts) === 2) {
            $key = strtolower(trim($parts[0]));
            $val = trim($parts[1]);
            // If duplicate header (like Link), preserve or concatenate
            if (isset($responseHeaders[$key])) {
                $responseHeaders[$key] .= ', ' . $val;
            } else {
                $responseHeaders[$key] = $val;
            }
        }
        return $len;
    });

    $body = curl_exec($ch);
    $curlError = curl_error($ch);
    $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    return [
        'status' => $statusCode,
        'body' => $body,
        'headers' => $responseHeaders,
        'error' => $curlError,
    ];
}

/**
 * Format rate limit information from GitHub response headers
 */
function parseRateLimits(array $headers): array {
    $limit = isset($headers['x-ratelimit-limit']) ? (int)$headers['x-ratelimit-limit'] : null;
    $remaining = isset($headers['x-ratelimit-remaining']) ? (int)$headers['x-ratelimit-remaining'] : null;
    $reset = isset($headers['x-ratelimit-reset']) ? (int)$headers['x-ratelimit-reset'] : null;
    $used = isset($headers['x-ratelimit-used']) ? (int)$headers['x-ratelimit-used'] : null;

    $resetFormatted = null;
    $secondsUntilReset = null;
    if ($reset) {
        $resetFormatted = gmdate('Y-m-d H:i:s \U\T\C', $reset);
        $secondsUntilReset = max(0, $reset - time());
    }

    return [
        'limit' => $limit,
        'remaining' => $remaining,
        'reset' => $reset,
        'reset_formatted' => $resetFormatted,
        'seconds_until_reset' => $secondsUntilReset,
        'used' => $used,
    ];
}

/**
 * Fetch real branches for multiple repositories in parallel using curl_multi
 *
 * @param array &$repositories List of repository items (modified in-place)
 * @param string $token GitHub PAT
 * @param array $config Configuration settings
 * @param int $batchSize Number of parallel requests per batch (default 20)
 */
function fetchRepositoriesBranchesParallel(array &$repositories, string $token, array $config, int $batchSize = 20): void {
    if (empty($repositories)) {
        return;
    }

    $apiBaseUrl = rtrim($config['api_base_url'] ?? 'https://api.github.com', '/');
    $timeout = min(15, max(5, (int)($config['timeout'] ?? 15)));
    $userAgent = $config['user_agent'] ?? 'All-Repos-Explorer/1.0';

    $headers = [
        'Authorization: Bearer ' . $token,
        'Accept: application/vnd.github+json',
        'X-GitHub-Api-Version: 2022-11-28',
    ];

    // Batch repositories into groups of $batchSize (e.g. 20)
    $repoIndices = array_keys($repositories);
    $chunks = array_chunk($repoIndices, $batchSize);

    foreach ($chunks as $chunk) {
        $mh = curl_multi_init();
        $curlHandles = [];

        foreach ($chunk as $idx) {
            $repo = $repositories[$idx];
            $defaultBranch = !empty($repo['default_branch']) ? (string)$repo['default_branch'] : 'main';

            // Resolve repository owner
            $owner = !empty($repo['owner']) ? (string)$repo['owner'] : '';
            if (empty($owner) && !empty($repo['full_name']) && strpos($repo['full_name'], '/') !== false) {
                $parts = explode('/', $repo['full_name'], 2);
                $owner = $parts[0];
            }
            $repoName = !empty($repo['name']) ? (string)$repo['name'] : '';

            if (empty($owner) || empty($repoName)) {
                $repositories[$idx]['branches'] = [$defaultBranch];
                continue;
            }

            $endpoint = sprintf('/repos/%s/%s/branches?per_page=100', rawurlencode($owner), rawurlencode($repoName));
            $url = $apiBaseUrl . '/' . ltrim($endpoint, '/');

            $ch = curl_init();
            curl_setopt($ch, CURLOPT_URL, $url);
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_TIMEOUT, $timeout);
            curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
            curl_setopt($ch, CURLOPT_USERAGENT, $userAgent);
            curl_setopt($ch, CURLOPT_HTTPHEADER, $headers);

            curl_multi_add_handle($mh, $ch);
            $curlHandles[$idx] = $ch;
        }

        if (empty($curlHandles)) {
            curl_multi_close($mh);
            continue;
        }

        // Execute batch in parallel
        $running = null;
        do {
            $status = curl_multi_exec($mh, $running);
            if ($running > 0) {
                if (curl_multi_select($mh, 0.2) === -1) {
                    usleep(10000); // 10ms sleep to avoid CPU spin
                }
            }
        } while ($running > 0 && $status === CURLM_OK);

        // Process results
        foreach ($curlHandles as $idx => $ch) {
            $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $responseBody = curl_multi_getcontent($ch);
            $defaultBranch = !empty($repositories[$idx]['default_branch']) ? (string)$repositories[$idx]['default_branch'] : 'main';
            $branchesList = [];

            if ($httpCode === 200 && !empty($responseBody)) {
                $decoded = json_decode($responseBody, true);
                if (is_array($decoded)) {
                    foreach ($decoded as $b) {
                        if (!empty($b['name']) && is_string($b['name'])) {
                            $bName = trim($b['name']);
                            if (!empty($bName)) {
                                $branchesList[] = $bName;
                            }
                        }
                    }
                }
            }

            if (!empty($branchesList)) {
                // Ensure default branch is first
                if (in_array($defaultBranch, $branchesList, true)) {
                    $otherBranches = array_values(array_filter($branchesList, function($b) use ($defaultBranch) {
                        return $b !== $defaultBranch;
                    }));
                    array_unshift($otherBranches, $defaultBranch);
                    $branchesList = $otherBranches;
                } else {
                    array_unshift($branchesList, $defaultBranch);
                }
            } else {
                // Fall back safely to [repo.default_branch]
                $branchesList = [$defaultBranch];
            }

            $repositories[$idx]['branches'] = $branchesList;

            curl_multi_remove_handle($mh, $ch);
            curl_close($ch);
        }

        curl_multi_close($mh);
    }
}

/**
 * Automated Feature & Architecture Detection via GitHub API
 *
 * Inspects:
 * 1. Database: .sql files, migrations folder, schema.prisma, sqlite, or DB packages
 * 2. Login / Auth: login.*, auth.*, signin.*, or auth dependencies
 * 3. Tech Stack: runtime & frameworks (React, Next.js, Express, Native PHP, Vite, etc.)
 *
 * Caches results to cache/inspections/{repo}.json to conserve API rate limits.
 */
function inspectRepository(string $owner, string $repoName, string $branch, string $pushedAt, string $token, array $config, bool $forceRefresh = false): array {
    $inspectionsDir = __DIR__ . '/cache/inspections';
    if (!is_dir($inspectionsDir)) {
        @mkdir($inspectionsDir, 0755, true);
    }

    $cleanRepoName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $repoName);
    $cacheFile = $inspectionsDir . '/' . $cleanRepoName . '.json';

    if (!$forceRefresh && file_exists($cacheFile)) {
        $raw = @file_get_contents($cacheFile);
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && isset($decoded['database'])) {
            if (empty($pushedAt) || empty($decoded['pushed_at']) || $decoded['pushed_at'] === $pushedAt) {
                $decoded['cached'] = true;
                return $decoded;
            }
        }
    }

    // Attempt to fetch git tree recursively
    $targetBranch = !empty($branch) ? $branch : 'main';
    $treeEndpoint = sprintf('/repos/%s/%s/git/trees/%s?recursive=1', urlencode($owner), urlencode($repoName), urlencode($targetBranch));
    $treeRes = makeGitHubRequest($treeEndpoint, $token, $config);

    // If main returned 404, fallback to master
    if ($treeRes['status'] === 404 && $targetBranch === 'main') {
        $targetBranch = 'master';
        $treeEndpoint = sprintf('/repos/%s/%s/git/trees/%s?recursive=1', urlencode($owner), urlencode($repoName), urlencode($targetBranch));
        $treeRes = makeGitHubRequest($treeEndpoint, $token, $config);
    }

    // If empty repo or not found
    if ($treeRes['status'] !== 200) {
        $emptyResult = [
            'repo' => $repoName,
            'pushed_at' => $pushedAt,
            'inspected_at' => date('c'),
            'cached' => false,
            'branches' => [$targetBranch],
            'latest_active_branch' => $targetBranch,
            'pages_branch' => null,
            'database' => [
                'detected' => false,
                'type' => 'No',
                'evidence' => '',
            ],
            'auth' => [
                'detected' => false,
                'evidence' => '',
            ],
            'tech_stack' => [
                'name' => 'None',
                'framework' => 'None',
                'runtime' => 'None',
                'evidence' => 'No tree or empty repository',
            ],
        ];
        return $emptyResult;
    }

    $treeData = json_decode($treeRes['body'], true);
    $treeList = is_array($treeData) && isset($treeData['tree']) && is_array($treeData['tree']) ? $treeData['tree'] : [];

    $filePaths = [];
    $hasPackageJson = false;
    $hasComposerJson = false;

    foreach ($treeList as $item) {
        $p = $item['path'] ?? '';
        if ($p) {
            $filePaths[] = $p;
            if ($p === 'package.json') $hasPackageJson = true;
            if ($p === 'composer.json') $hasComposerJson = true;
        }
    }

    $packageDeps = [];
    if ($hasPackageJson) {
        $pkgRes = makeGitHubRequest(sprintf('/repos/%s/%s/contents/package.json', urlencode($owner), urlencode($repoName)), $token, $config);
        if ($pkgRes['status'] === 200) {
            $pkgData = json_decode($pkgRes['body'], true);
            if (!empty($pkgData['content'])) {
                $pkgJson = json_decode(base64_decode($pkgData['content']), true);
                if (is_array($pkgJson)) {
                    $packageDeps = array_merge(
                        array_keys($pkgJson['dependencies'] ?? []),
                        array_keys($pkgJson['devDependencies'] ?? [])
                    );
                }
            }
        }
    }

    $composerDeps = [];
    if ($hasComposerJson) {
        $compRes = makeGitHubRequest(sprintf('/repos/%s/%s/contents/composer.json', urlencode($owner), urlencode($repoName)), $token, $config);
        if ($compRes['status'] === 200) {
            $compData = json_decode($compRes['body'], true);
            if (!empty($compData['content'])) {
                $compJson = json_decode(base64_decode($compData['content']), true);
                if (is_array($compJson)) {
                    $composerDeps = array_merge(
                        array_keys($compJson['require'] ?? []),
                        array_keys($compJson['require-dev'] ?? [])
                    );
                }
            }
        }
    }

    $allDeps = array_map('strtolower', array_merge($packageDeps, $composerDeps));

    // 1. Analyze Database
    $dbDetected = false;
    $dbType = 'No';
    $dbEvidence = '';

    if (in_array('@prisma/client', $allDeps) || in_array('prisma', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Prisma';
        $dbEvidence = 'Prisma ORM dependency';
    } elseif (in_array('drizzle-orm', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Drizzle';
        $dbEvidence = 'Drizzle ORM dependency';
    } elseif (in_array('better-sqlite3', $allDeps) || in_array('sqlite3', $allDeps)) {
        $dbDetected = true;
        $dbType = 'SQLite';
        $dbEvidence = 'SQLite driver dependency';
    } elseif (in_array('@supabase/supabase-js', $allDeps) || in_array('supabase', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Supabase';
        $dbEvidence = 'Supabase client';
    } elseif (in_array('firebase', $allDeps) || in_array('firebase-admin', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Firebase';
        $dbEvidence = 'Firebase / Firestore dependency';
    } elseif (in_array('mongoose', $allDeps) || in_array('mongodb', $allDeps)) {
        $dbDetected = true;
        $dbType = 'MongoDB';
        $dbEvidence = 'MongoDB / Mongoose dependency';
    } elseif (in_array('pg', $allDeps) || in_array('postgres', $allDeps)) {
        $dbDetected = true;
        $dbType = 'PostgreSQL';
        $dbEvidence = 'PostgreSQL pg client';
    } elseif (in_array('mysql', $allDeps) || in_array('mysql2', $allDeps)) {
        $dbDetected = true;
        $dbType = 'MySQL';
        $dbEvidence = 'MySQL driver dependency';
    } elseif (in_array('sequelize', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Sequelize';
        $dbEvidence = 'Sequelize ORM';
    } elseif (in_array('illuminate/database', $allDeps)) {
        $dbDetected = true;
        $dbType = 'Eloquent';
        $dbEvidence = 'Laravel / Eloquent ORM';
    }

    if (!$dbDetected) {
        foreach ($filePaths as $path) {
            $lower = strtolower($path);
            $base = basename($lower);
            if ($base === 'schema.prisma') {
                $dbDetected = true;
                $dbType = 'Prisma';
                $dbEvidence = 'schema.prisma';
                break;
            } elseif (preg_match('/\.sqlite3?$/i', $lower) || preg_match('/\.db$/i', $lower)) {
                $dbDetected = true;
                $dbType = 'SQLite';
                $dbEvidence = basename($path);
                break;
            } elseif (strpos($base, 'drizzle.config') !== false) {
                $dbDetected = true;
                $dbType = 'Drizzle';
                $dbEvidence = basename($path);
                break;
            } elseif (strpos($lower, 'supabase/') === 0) {
                $dbDetected = true;
                $dbType = 'Supabase';
                $dbEvidence = 'supabase/ schema';
                break;
            } elseif ($base === 'firestore.rules') {
                $dbDetected = true;
                $dbType = 'Firestore';
                $dbEvidence = 'firestore.rules';
                break;
            } elseif (preg_match('/(^|\/)(migrations?|database\/migrations)\//i', $lower)) {
                $dbDetected = true;
                $dbType = 'Migrations';
                $dbEvidence = 'migrations/ folder';
                break;
            } elseif (preg_match('/\.sql$/i', $lower)) {
                $dbDetected = true;
                $dbType = 'SQL';
                $dbEvidence = basename($path);
                break;
            } elseif (strpos($lower, 'alembic') !== false) {
                $dbDetected = true;
                $dbType = 'Alembic';
                $dbEvidence = 'alembic migrations';
                break;
            }
        }
    }

    // 2. Analyze Login / Auth
    $authDetected = false;
    $authEvidence = '';

    $authDepsList = ['next-auth', '@auth/core', 'passport', 'jsonwebtoken', 'bcrypt', 'bcryptjs', '@clerk/nextjs', 'lucia', 'auth0', '@auth0/nextjs-auth0', 'supertokens-node', 'laravel/sanctum', 'laravel/breeze', 'laravel/jetstream', 'firebase/php-jwt'];
    foreach ($authDepsList as $ad) {
        if (in_array(strtolower($ad), $allDeps)) {
            $authDetected = true;
            $authEvidence = $ad . ' package';
            break;
        }
    }

    if (!$authDetected) {
        foreach ($filePaths as $path) {
            $lower = strtolower($path);
            $base = basename($lower);
            if (preg_match('/^(login|signin|signup|register|logout|auth|oauth|session)\.[a-z0-9]+$/i', $base)) {
                $authDetected = true;
                $authEvidence = basename($path);
                break;
            }
            if (preg_match('/[\/\._](auth|login|signin|session|oauth|jwt)[\/\._]/i', $lower) || preg_match('/(^|\/)(auth|login|sessions)\//i', $lower)) {
                $authDetected = true;
                $authEvidence = $path;
                break;
            }
        }
    }

    // 3. Analyze Tech Stack
    $techName = 'HTML5 / JS';
    $techFramework = 'Vanilla';
    $techRuntime = 'Web';
    $techEvidence = '';

    if (in_array('next', $allDeps)) {
        $techName = 'Next.js';
        $techFramework = 'Next.js';
        $techRuntime = 'Node.js';
        $techEvidence = 'next dependency';
    } elseif (in_array('nuxt', $allDeps)) {
        $techName = 'Nuxt';
        $techFramework = 'Nuxt';
        $techRuntime = 'Node.js';
        $techEvidence = 'nuxt dependency';
    } elseif (in_array('astro', $allDeps)) {
        $techName = 'Astro';
        $techFramework = 'Astro';
        $techRuntime = 'Node.js';
        $techEvidence = 'astro dependency';
    } elseif (in_array('@remix-run/react', $allDeps)) {
        $techName = 'Remix';
        $techFramework = 'Remix';
        $techRuntime = 'Node.js';
        $techEvidence = 'remix dependency';
    } elseif (in_array('@sveltejs/kit', $allDeps) || in_array('svelte', $allDeps)) {
        $techName = 'Svelte';
        $techFramework = 'SvelteKit';
        $techRuntime = 'Node.js';
        $techEvidence = 'svelte dependency';
    } elseif (in_array('laravel/framework', $allDeps)) {
        $techName = 'Laravel';
        $techFramework = 'Laravel';
        $techRuntime = 'PHP';
        $techEvidence = 'laravel/framework';
    } elseif (in_array('express', $allDeps)) {
        $techName = 'Express';
        $techFramework = 'Express';
        $techRuntime = 'Node.js';
        $techEvidence = 'express dependency';
    } elseif (in_array('fastify', $allDeps)) {
        $techName = 'Fastify';
        $techFramework = 'Fastify';
        $techRuntime = 'Node.js';
        $techEvidence = 'fastify dependency';
    } elseif (in_array('@nestjs/core', $allDeps)) {
        $techName = 'NestJS';
        $techFramework = 'NestJS';
        $techRuntime = 'Node.js';
        $techEvidence = '@nestjs/core';
    } elseif (in_array('react', $allDeps)) {
        $techName = in_array('vite', $allDeps) ? 'Vite / React' : 'React';
        $techFramework = 'React';
        $techRuntime = 'Browser';
        $techEvidence = 'react dependency';
    } elseif (in_array('vue', $allDeps)) {
        $techName = in_array('vite', $allDeps) ? 'Vite / Vue' : 'Vue';
        $techFramework = 'Vue';
        $techRuntime = 'Browser';
        $techEvidence = 'vue dependency';
    } elseif (in_array('vite', $allDeps)) {
        $techName = 'Vite';
        $techFramework = 'Vite';
        $techRuntime = 'Browser';
        $techEvidence = 'vite dependency';
    }

    if ($techName === 'HTML5 / JS') {
        foreach ($filePaths as $path) {
            $lower = strtolower($path);
            $base = basename($lower);
            if (strpos($base, 'next.config.') === 0) {
                $techName = 'Next.js';
                $techFramework = 'Next.js';
                $techRuntime = 'Node.js';
                $techEvidence = $base;
                break;
            } elseif (strpos($base, 'vite.config.') === 0) {
                $techName = 'Vite';
                $techFramework = 'Vite';
                $techRuntime = 'Browser';
                $techEvidence = $base;
                break;
            } elseif (strpos($base, 'nuxt.config.') === 0) {
                $techName = 'Nuxt';
                $techFramework = 'Nuxt';
                $techRuntime = 'Node.js';
                $techEvidence = $base;
                break;
            } elseif ($base === 'artisan') {
                $techName = 'Laravel';
                $techFramework = 'Laravel';
                $techRuntime = 'PHP';
                $techEvidence = 'artisan file';
                break;
            } elseif ($base === 'pubspec.yaml') {
                $techName = 'Flutter';
                $techFramework = 'Flutter';
                $techRuntime = 'Dart';
                $techEvidence = 'pubspec.yaml';
                break;
            } elseif ($base === 'cargo.toml') {
                $techName = 'Rust';
                $techFramework = 'Cargo';
                $techRuntime = 'Rust';
                $techEvidence = 'Cargo.toml';
                break;
            } elseif ($base === 'go.mod') {
                $techName = 'Go';
                $techFramework = 'Go Modules';
                $techRuntime = 'Go';
                $techEvidence = 'go.mod';
                break;
            } elseif ($base === 'manage.py') {
                $techName = 'Django';
                $techFramework = 'Django';
                $techRuntime = 'Python';
                $techEvidence = 'manage.py';
                break;
            } elseif ($base === 'requirements.txt' || $base === 'pyproject.toml') {
                $techName = 'Python';
                $techFramework = 'Python';
                $techRuntime = 'Python';
                $techEvidence = $base;
            }
        }
    }

    if ($techName === 'HTML5 / JS') {
        $hasPhp = false;
        foreach ($filePaths as $path) {
            if (preg_match('/\.php$/i', $path)) {
                $hasPhp = true;
                break;
            }
        }
        if ($hasPhp) {
            $techName = 'Native PHP';
            $techFramework = 'PHP';
            $techRuntime = 'PHP';
            $techEvidence = 'PHP scripts';
        }
    }

    // Fetch repository branches
    $branchesList = [$targetBranch];
    $pagesBranch = null;
    $branchesRes = makeGitHubRequest(sprintf('/repos/%s/%s/branches?per_page=100', urlencode($owner), urlencode($repoName)), $token, $config);
    if ($branchesRes['status'] === 200) {
        $branchesData = json_decode($branchesRes['body'], true);
        if (is_array($branchesData)) {
            $names = [];
            foreach ($branchesData as $b) {
                if (!empty($b['name'])) {
                    $names[] = $b['name'];
                }
            }
            if (!empty($names)) {
                if (in_array($targetBranch, $names, true)) {
                    $otherBranches = array_values(array_filter($names, function($b) use ($targetBranch) {
                        return $b !== $targetBranch;
                    }));
                    array_unshift($otherBranches, $targetBranch);
                    $branchesList = $otherBranches;
                } else {
                    array_unshift($names, $targetBranch);
                    $branchesList = $names;
                }
            }
        }
    }
    if (in_array('gh-pages', $branchesList, true)) {
        $pagesBranch = 'gh-pages';
    }

    // Detect latest active branch from recent PushEvents
    $latestActiveBranch = $targetBranch;
    $eventsRes = makeGitHubRequest(sprintf('/repos/%s/%s/events?per_page=10', urlencode($owner), urlencode($repoName)), $token, $config);
    if ($eventsRes['status'] === 200) {
        $eventsData = json_decode($eventsRes['body'], true);
        if (is_array($eventsData)) {
            foreach ($eventsData as $ev) {
                if (($ev['type'] ?? '') === 'PushEvent') {
                    $ref = $ev['payload']['ref'] ?? '';
                    if (strpos($ref, 'refs/heads/') === 0) {
                        $bName = substr($ref, strlen('refs/heads/'));
                        if (!empty($bName)) {
                            $latestActiveBranch = $bName;
                            if (!in_array($bName, $branchesList, true)) {
                                $branchesList[] = $bName;
                            }
                            break;
                        }
                    }
                }
            }
        }
    }

    $inspectionResult = [
        'repo' => $repoName,
        'pushed_at' => $pushedAt,
        'inspected_at' => date('c'),
        'cached' => false,
        'branches' => $branchesList,
        'latest_active_branch' => $latestActiveBranch,
        'pages_branch' => $pagesBranch,
        'database' => [
            'detected' => $dbDetected,
            'type' => $dbType,
            'evidence' => $dbEvidence,
        ],
        'auth' => [
            'detected' => $authDetected,
            'evidence' => $authEvidence,
        ],
        'tech_stack' => [
            'name' => $techName,
            'framework' => $techFramework,
            'runtime' => $techRuntime,
            'evidence' => $techEvidence,
        ],
    ];

    @file_put_contents($cacheFile, json_encode($inspectionResult, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

    return $inspectionResult;
}

// 1. Fetch authenticated user profile
$userRes = makeGitHubRequest('/user', $token, $config);

if ($userRes['status'] === 401) {
    http_response_code(401);
    echo json_encode([
        'success' => false,
        'error' => 'Authentication failed: Invalid or expired GitHub token. Please verify your token in config.php.',
        'code' => 'BAD_CREDENTIALS',
        'rate_limit' => parseRateLimits($userRes['headers']),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($userRes['status'] === 403) {
    $rateLimit = parseRateLimits($userRes['headers']);
    http_response_code(403);
    echo json_encode([
        'success' => false,
        'error' => 'GitHub API Access Forbidden: Rate limit exceeded or insufficient token permissions.',
        'code' => 'RATE_LIMITED_OR_FORBIDDEN',
        'rate_limit' => $rateLimit,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

if ($userRes['status'] !== 200 || !empty($userRes['error'])) {
    http_response_code(502);
    echo json_encode([
        'success' => false,
        'error' => 'Unable to connect to GitHub API: ' . ($userRes['error'] ?: 'HTTP ' . $userRes['status']),
        'code' => 'NETWORK_ERROR',
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

$userData = json_decode($userRes['body'], true);
$userProfile = [
    'login' => $userData['login'] ?? 'Unknown',
    'name' => $userData['name'] ?? $userData['login'] ?? 'GitHub User',
    'avatar_url' => $userData['avatar_url'] ?? '',
    'html_url' => $userData['html_url'] ?? '',
    'bio' => $userData['bio'] ?? '',
    'public_repos' => $userData['public_repos'] ?? 0,
    'total_private_repos' => $userData['total_private_repos'] ?? 0,
    'owned_private_repos' => $userData['owned_private_repos'] ?? 0,
];

// If action is repository inspection
if ($action === 'inspect') {
    $repoName = trim($_GET['repo'] ?? '');
    if (empty($repoName)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Missing "repo" parameter for inspection.',
            'code' => 'PARAM_MISSING'
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $owner = trim($_GET['owner'] ?? '') ?: ($userProfile['login'] ?? '');
    $branch = trim($_GET['branch'] ?? 'main');
    $pushedAt = trim($_GET['pushed_at'] ?? '');

    $inspection = inspectRepository($owner, $repoName, $branch, $pushedAt, $token, $config, $forceRefresh);
    echo json_encode([
        'success' => true,
        'inspection' => $inspection,
        'rate_limit' => parseRateLimits($userRes['headers'] ?? []),
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// If action is fetching / refreshing branches
if ($action === 'branches') {
    $repoName = trim($_GET['repo'] ?? '');
    if (empty($repoName)) {
        http_response_code(400);
        echo json_encode([
            'success' => false,
            'error' => 'Missing "repo" parameter for branches.',
            'code' => 'PARAM_MISSING'
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $owner = trim($_GET['owner'] ?? '') ?: ($userProfile['login'] ?? '');
    $defaultBranch = trim($_GET['default_branch'] ?? 'main');

    $branchesRes = makeGitHubRequest(sprintf('/repos/%s/%s/branches?per_page=100', urlencode($owner), urlencode($repoName)), $token, $config);
    $branchesList = [];
    if ($branchesRes['status'] === 200) {
        $branchesData = json_decode($branchesRes['body'], true);
        if (is_array($branchesData)) {
            foreach ($branchesData as $b) {
                if (!empty($b['name'])) {
                    $branchesList[] = $b['name'];
                }
            }
        }
    }
    if (empty($branchesList)) {
        $branchesList = [$defaultBranch];
    } else {
        if (in_array($defaultBranch, $branchesList, true)) {
            $otherBranches = array_values(array_filter($branchesList, function($b) use ($defaultBranch) {
                return $b !== $defaultBranch;
            }));
            array_unshift($otherBranches, $defaultBranch);
            $branchesList = $otherBranches;
        } else {
            array_unshift($branchesList, $defaultBranch);
        }
    }

    $latestActiveBranch = $defaultBranch;
    $eventsRes = makeGitHubRequest(sprintf('/repos/%s/%s/events?per_page=10', urlencode($owner), urlencode($repoName)), $token, $config);
    if ($eventsRes['status'] === 200) {
        $eventsData = json_decode($eventsRes['body'], true);
        if (is_array($eventsData)) {
            foreach ($eventsData as $ev) {
                if (($ev['type'] ?? '') === 'PushEvent') {
                    $ref = $ev['payload']['ref'] ?? '';
                    if (strpos($ref, 'refs/heads/') === 0) {
                        $bName = substr($ref, strlen('refs/heads/'));
                        if (!empty($bName)) {
                            $latestActiveBranch = $bName;
                            if (!in_array($bName, $branchesList, true)) {
                                $branchesList[] = $bName;
                            }
                            break;
                        }
                    }
                }
            }
        }
    }

    echo json_encode([
        'success' => true,
        'repo' => $repoName,
        'default_branch' => $defaultBranch,
        'latest_active_branch' => $latestActiveBranch,
        'branches' => $branchesList,
        'pages_branch' => in_array('gh-pages', $branchesList, true) ? 'gh-pages' : null,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    exit;
}

// 2. Fetch all repositories with complete pagination (no truncation)
$perPage = min(100, max(1, (int)($config['per_page'] ?? 100)));
$affiliation = $config['affiliation'] ?? 'owner';
$apiSort = $config['sort'] ?? 'updated';
$apiDirection = $config['direction'] ?? 'desc';

$allRepositories = [];
$page = 1;
$maxPages = 50; // Safety cap allowing up to 5,000 repositories
$lastRateLimitHeaders = [];
$currentMetadata = getStoredMetadata();

while ($page <= $maxPages) {
    $endpoint = sprintf(
        '/user/repos?per_page=%d&affiliation=%s&sort=%s&direction=%s&page=%d',
        $perPage,
        urlencode($affiliation),
        urlencode($apiSort),
        urlencode($apiDirection),
        $page
    );

    $repoRes = makeGitHubRequest($endpoint, $token, $config);
    $lastRateLimitHeaders = $repoRes['headers'];

    if ($repoRes['status'] !== 200) {
        $errorDetails = json_decode($repoRes['body'], true);
        $errorMessage = $errorDetails['message'] ?? ($repoRes['error'] ?: 'HTTP ' . $repoRes['status']);
        
        http_response_code($repoRes['status']);
        echo json_encode([
            'success' => false,
            'error' => 'Error fetching repositories on page ' . $page . ': ' . $errorMessage,
            'code' => 'PAGE_FETCH_ERROR',
            'rate_limit' => parseRateLimits($lastRateLimitHeaders),
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        exit;
    }

    $pageRepos = json_decode($repoRes['body'], true);
    if (!is_array($pageRepos) || empty($pageRepos)) {
        // No more repositories
        break;
    }

    foreach ($pageRepos as $repo) {
        $inspectionsDir = __DIR__ . '/cache/inspections';
        $cleanRepoName = preg_replace('/[^a-zA-Z0-9_\-\.]/', '_', $repo['name']);
        $inspectFile = $inspectionsDir . '/' . $cleanRepoName . '.json';
        $inspectionData = null;
        if (file_exists($inspectFile)) {
            $rawInspect = @file_get_contents($inspectFile);
            $decodedInspect = json_decode($rawInspect, true);
            if (is_array($decodedInspect) && isset($decodedInspect['database'])) {
                if (empty($repo['pushed_at']) || empty($decodedInspect['pushed_at']) || $decodedInspect['pushed_at'] === $repo['pushed_at']) {
                    $decodedInspect['cached'] = true;
                    $inspectionData = $decodedInspect;
                }
            }
        }

        // Build clean and consistent repository entity
        $allRepositories[] = [
            'id' => $repo['id'],
            'name' => $repo['name'],
            'full_name' => $repo['full_name'],
            'description' => $repo['description'] ?? '',
            'private' => (bool)($repo['private'] ?? false),
            'visibility' => $repo['visibility'] ?? ($repo['private'] ? 'private' : 'public'),
            'fork' => (bool)($repo['fork'] ?? false),
            'html_url' => $repo['html_url'],
            'homepage' => !empty($repo['homepage']) ? trim($repo['homepage']) : null,
            'clone_url' => $repo['clone_url'], // HTTPS clone URL
            'ssh_url' => $repo['ssh_url'],     // SSH clone URL
            'owner' => $repo['owner']['login'] ?? ($userProfile['login'] ?? ''),
            'default_branch' => $repo['default_branch'] ?? 'main',
            'branches' => [$repo['default_branch'] ?? 'main'],
            'language' => $repo['language'] ?? null,
            'languages_url' => $repo['languages_url'] ?? '',
            'stargazers_count' => (int)($repo['stargazers_count'] ?? 0),
            'watchers_count' => (int)($repo['watchers_count'] ?? 0),
            'forks_count' => (int)($repo['forks_count'] ?? 0),
            'open_issues_count' => (int)($repo['open_issues_count'] ?? 0),
            'size' => (int)($repo['size'] ?? 0), // in KB
            'archived' => (bool)($repo['archived'] ?? false),
            'disabled' => (bool)($repo['disabled'] ?? false),
            'is_template' => (bool)($repo['is_template'] ?? false),
            'topics' => $repo['topics'] ?? [],
            'inspection' => $inspectionData,
            'user_metadata' => [
                'database' => $currentMetadata['database'][$repo['name']] ?? ($currentMetadata['database'][(string)$repo['id']] ?? null),
                'auth' => $currentMetadata['auth'][$repo['name']] ?? ($currentMetadata['auth'][(string)$repo['id']] ?? null),
                'ai_tool' => $currentMetadata['ai_tool'][$repo['name']] ?? ($currentMetadata['ai_tool'][(string)$repo['id']] ?? null),
                'prompt_tool' => $currentMetadata['prompt_tool'][$repo['name']] ?? ($currentMetadata['prompt_tool'][(string)$repo['id']] ?? null),
                'live_url' => $currentMetadata['live_url'][$repo['name']] ?? ($currentMetadata['live_url'][(string)$repo['id']] ?? null),
                'deployed_branch' => $currentMetadata['deployed_branch'][$repo['name']] ?? ($currentMetadata['deployed_branch'][(string)$repo['id']] ?? null),
                'extra_deployments' => (array)($currentMetadata['extra_deployments'][$repo['name']] ?? ($currentMetadata['extra_deployments'][(string)$repo['id']] ?? [])),
            ],
            'license' => isset($repo['license']) && is_array($repo['license']) ? [
                'key' => $repo['license']['key'] ?? '',
                'name' => $repo['license']['name'] ?? '',
                'spdx_id' => $repo['license']['spdx_id'] ?? '',
            ] : null,
            // Modification chronology timestamps (ISO 8601 strings)
            'created_at' => $repo['created_at'] ?? '',
            'updated_at' => $repo['updated_at'] ?? '',
            'pushed_at' => $repo['pushed_at'] ?? '',
        ];
    }

    // Inspect Link header for next page
    $linkHeader = $repoRes['headers']['link'] ?? '';
    $hasNextPage = (strpos($linkHeader, 'rel="next"') !== false);

    // If fewer items than perPage were returned or no next link, we have reached the end
    if (!$hasNextPage || count($pageRepos) < $perPage) {
        break;
    }

    $page++;
}

// Fetch actual repository branches in parallel using curl_multi
fetchRepositoriesBranchesParallel($allRepositories, $token, $config, 20);

// 3. Compute summary statistics
$totalRepos = count($allRepositories);
$publicCount = 0;
$privateCount = 0;
$forkCount = 0;
$archivedCount = 0;
$totalStars = 0;
$totalForks = 0;
$languagesBreakdown = [];

foreach ($allRepositories as $r) {
    if ($r['private']) {
        $privateCount++;
    } else {
        $publicCount++;
    }
    if ($r['fork']) {
        $forkCount++;
    }
    if ($r['archived']) {
        $archivedCount++;
    }
    $totalStars += $r['stargazers_count'];
    $totalForks += $r['forks_count'];

    $lang = $r['language'] ?: 'Unspecified';
    $languagesBreakdown[$lang] = ($languagesBreakdown[$lang] ?? 0) + 1;
}

arsort($languagesBreakdown);

$rateLimitInfo = parseRateLimits($lastRateLimitHeaders);

$responsePayload = [
    'success' => true,
    'user' => $userProfile,
    'stats' => [
        'total' => $totalRepos,
        'public' => $publicCount,
        'private' => $privateCount,
        'forks' => $forkCount,
        'archived' => $archivedCount,
        'sources' => ($totalRepos - $forkCount),
        'total_stars' => $totalStars,
        'total_forks' => $totalForks,
        'languages' => $languagesBreakdown,
    ],
    'rate_limit' => $rateLimitInfo,
    'metadata' => $currentMetadata,
    'pagination' => [
        'pages_fetched' => $page,
        'per_page' => $perPage,
        'total_repositories' => $totalRepos,
    ],
    'cached' => false,
    'cached_at' => date('c'),
    'cached_age_seconds' => 0,
    'repositories' => $allRepositories,
];

// Save to local cache file if caching is enabled
if ($cacheEnabled) {
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0755, true);
    }
    if (is_dir($cacheDir) && is_writable($cacheDir)) {
        @file_put_contents($cacheFile, json_encode($responsePayload, JSON_UNESCAPED_SLASHES));
    }
}

echo json_encode($responsePayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
