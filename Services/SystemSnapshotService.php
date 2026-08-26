<?php

namespace Burrow\Addons\Burrow\Services;

class SystemSnapshotService
{
    public const RECENT_PUBLISH_WINDOW_SECONDS = 900;

    /** First-party EE modules that are not useful in the plugin inventory. */
    private const CORE_MODULE_HANDLES = [
        'channel',
        'comment',
        'consent',
        'file',
        'filepicker',
        'member',
        'pro',
        'relationship',
        'rte',
        'search',
        'stats',
        'spam',
        'query',
        'email',
        'moblog',
        'pages',
        'rss',
        'simple_commerce',
        'wiki',
    ];

    /**
     * @param array<string,mixed> $runtimeState
     */
    public function snapshotLastRunTimestamp(array $runtimeState): int
    {
        $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
        $systemJobs = is_array($integrationSettings['systemJobs'] ?? null) ? $integrationSettings['systemJobs'] : [];
        $value = trim((string) ($systemJobs['snapshotLastRunAt'] ?? ''));
        if ($value === '') {
            return 0;
        }
        $timestamp = strtotime($value);

        return $timestamp === false ? 0 : (int) $timestamp;
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    public function wasPublishedRecently(array $runtimeState, ?int $windowSeconds = null): bool
    {
        $lastRun = $this->snapshotLastRunTimestamp($runtimeState);
        if ($lastRun === 0) {
            return false;
        }

        return (time() - $lastRun) < ($windowSeconds ?? self::RECENT_PUBLISH_WINDOW_SECONDS);
    }

    /**
     * @return array<string,mixed>
     */
    public function collectSnapshot(): array
    {
        $plugins = $this->collectAddonSnapshot();
        $updateCount = 0;
        foreach ($plugins as $plugin) {
            if (!empty($plugin['updateAvailable'])) {
                $updateCount++;
            }
        }

        $cmsVersion = defined('APP_VER') ? (string) APP_VER : BURROW_VERSION;
        $cmsLatest = $this->resolveCmsLatestVersion($cmsVersion);

        return [
            'cms' => [
                'name' => 'expressionengine',
                'version' => $cmsVersion,
                'latestVersion' => $cmsLatest,
                'updateAvailable' => version_compare($cmsLatest, $cmsVersion, '>'),
            ],
            'runtime' => [
                'php' => PHP_VERSION,
                'database' => (string) ee()->db->version(),
            ],
            'plugins' => $plugins,
            'updatesAvailable' => $updateCount,
            'totalPlugins' => count($plugins),
            'capturedAt' => gmdate('c'),
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string}
     */
    /**
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string}
     */
    public function publishSnapshot(array $runtimeState, bool $skipEnsure = false): array
    {
        if (!$skipEnsure) {
            $ensure = Addon::integrations()->ensureSourceIds($runtimeState);
            if (empty($ensure['ok'])) {
                return ['ok' => false, 'error' => (string) ($ensure['error'] ?? 'Missing projectSourceId.')];
            }
            $runtimeState = $ensure['runtimeState'];
        } else {
            // Mid-sync path: trust caller IDs, but fill channel fallbacks in-memory.
            $formsSource = trim((string) ($runtimeState['projectSourceId'] ?? ''));
            if ($formsSource === '') {
                $formsSource = trim((string) ($runtimeState['sdkState']['formsProjectSourceId'] ?? ''));
            }
            if ($formsSource !== '') {
                $runtimeState['projectSourceId'] = $formsSource;
                $sourceIds = is_array($runtimeState['sourceIds'] ?? null) ? $runtimeState['sourceIds'] : [];
                foreach (['forms', 'ecommerce', 'system'] as $channel) {
                    if (trim((string) ($sourceIds[$channel] ?? '')) === '') {
                        $sourceIds[$channel] = $formsSource;
                    }
                }
                $runtimeState['sourceIds'] = $sourceIds;
                $sdkState = is_array($runtimeState['sdkState'] ?? null) ? $runtimeState['sdkState'] : [];
                $sdkState['formsProjectSourceId'] = $formsSource;
                $runtimeState['sdkState'] = $sdkState;
            }
        }

        $snapshot = $this->collectSnapshot();
        $result = Addon::api()->publishSystemSnapshot(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            $snapshot
        );
        if ($result['ok']) {
            $runtimeState['lastSnapshot'] = $snapshot;
            $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
            $systemJobs = is_array($integrationSettings['systemJobs'] ?? null) ? $integrationSettings['systemJobs'] : [];
            $systemJobs['snapshotLastRunAt'] = gmdate('c');
            $systemJobs['snapshotLastError'] = '';
            $integrationSettings['systemJobs'] = $systemJobs;
            $runtimeState['integrationSettings'] = $integrationSettings;
            Addon::state()->saveSiteState(Addon::currentSiteId(), [
                'lastSnapshot' => $snapshot,
            ], [
                'integrationSettings' => $integrationSettings,
            ]);
        } else {
            $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null) ? $runtimeState['integrationSettings'] : [];
            $systemJobs = is_array($integrationSettings['systemJobs'] ?? null) ? $integrationSettings['systemJobs'] : [];
            $systemJobs['snapshotLastError'] = (string) ($result['error'] ?? 'Snapshot failed.');
            $integrationSettings['systemJobs'] = $systemJobs;
            Addon::state()->saveSiteState(Addon::currentSiteId(), [], [
                'integrationSettings' => $integrationSettings,
            ]);
        }

        return $result;
    }

    /**
     * Craft-parity plugin inventory: handle, name, version, latest, updateAvailable.
     *
     * @return array<int,array{handle:string,name:string,version:string,latest:string,updateAvailable:bool}>
     */
    private function collectAddonSnapshot(): array
    {
        $byHandle = [];

        // Primary: third-party add-on folders (reliable even when EE isInstalled() casing mismatches).
        $thirdPartyRoot = defined('PATH_THIRD') ? PATH_THIRD : '';
        if ($thirdPartyRoot !== '' && is_dir($thirdPartyRoot)) {
            foreach (glob(rtrim($thirdPartyRoot, '/') . '/*', GLOB_ONLYDIR) ?: [] as $dir) {
                $handle = basename((string) $dir);
                if ($handle === '' || $handle === 'index.html') {
                    continue;
                }
                $setup = $dir . '/addon.setup.php';
                $name = $this->humanizeHandle($handle);
                $version = '';
                if (is_readable($setup)) {
                    try {
                        $meta = include $setup;
                        if (is_array($meta)) {
                            $name = trim((string) ($meta['name'] ?? $name)) ?: $name;
                            $version = trim((string) ($meta['version'] ?? ''));
                        }
                    } catch (\Throwable) {
                    }
                }
                $byHandle[strtolower($handle)] = [
                    'handle' => strtolower($handle),
                    'name' => $name,
                    'version' => $version,
                    'latest' => $version,
                    'updateAvailable' => false,
                ];
            }
        }

        // Enrich installed versions from modules / fieldtypes tables.
        if (ee()->db->table_exists('modules')) {
            foreach (ee()->db->select('module_name, module_version')->get('modules')->result_array() as $row) {
                $handle = strtolower(trim((string) ($row['module_name'] ?? '')));
                if ($handle === '' || in_array($handle, self::CORE_MODULE_HANDLES, true)) {
                    continue;
                }
                $version = trim((string) ($row['module_version'] ?? ''));
                if (!isset($byHandle[$handle])) {
                    $byHandle[$handle] = [
                        'handle' => $handle,
                        'name' => $this->humanizeHandle($handle),
                        'version' => $version,
                        'latest' => $version,
                        'updateAvailable' => false,
                    ];
                } elseif ($version !== '') {
                    $byHandle[$handle]['version'] = $version;
                    if ($byHandle[$handle]['latest'] === '') {
                        $byHandle[$handle]['latest'] = $version;
                    }
                }
            }
        }

        if (ee()->db->table_exists('fieldtypes')) {
            foreach (ee()->db->select('name, version')->get('fieldtypes')->result_array() as $row) {
                $handle = strtolower(trim((string) ($row['name'] ?? '')));
                if ($handle === '' || in_array($handle, self::CORE_MODULE_HANDLES, true)) {
                    continue;
                }
                $version = trim((string) ($row['version'] ?? ''));
                if (!isset($byHandle[$handle])) {
                    $byHandle[$handle] = [
                        'handle' => $handle,
                        'name' => $this->humanizeHandle($handle),
                        'version' => $version,
                        'latest' => $version,
                        'updateAvailable' => false,
                    ];
                } elseif ($version !== '' && $byHandle[$handle]['version'] === '') {
                    $byHandle[$handle]['version'] = $version;
                    $byHandle[$handle]['latest'] = $version;
                }
            }
        }

        // Prefer display names / packaged versions from the Addon service when available.
        try {
            foreach (ee('Addon')->all() as $addon) {
                if (!is_object($addon)) {
                    continue;
                }
                $handle = '';
                if (method_exists($addon, 'getPrefix')) {
                    $handle = strtolower(trim((string) $addon->getPrefix()));
                }
                if ($handle === '' || !isset($byHandle[$handle])) {
                    continue;
                }
                try {
                    $name = method_exists($addon, 'getName') ? trim((string) $addon->getName()) : '';
                    if ($name !== '') {
                        $byHandle[$handle]['name'] = $name;
                    }
                } catch (\Throwable) {
                }
                try {
                    $packaged = method_exists($addon, 'getVersion') ? trim((string) $addon->getVersion()) : '';
                    $installed = method_exists($addon, 'getInstalledVersion')
                        ? trim((string) ($addon->getInstalledVersion() ?? ''))
                        : '';
                    if ($installed !== '') {
                        $byHandle[$handle]['version'] = $installed;
                    }
                    if ($packaged !== '') {
                        $byHandle[$handle]['latest'] = $packaged;
                    } elseif ($byHandle[$handle]['latest'] === '') {
                        $byHandle[$handle]['latest'] = $byHandle[$handle]['version'];
                    }
                    $byHandle[$handle]['updateAvailable'] = version_compare(
                        (string) $byHandle[$handle]['latest'],
                        (string) $byHandle[$handle]['version'],
                        '>'
                    );
                } catch (\Throwable) {
                }
            }
        } catch (\Throwable) {
        }

        $plugins = array_values($byHandle);
        usort($plugins, static fn (array $a, array $b): int => strcasecmp((string) $a['name'], (string) $b['name']));

        return $plugins;
    }

    private function resolveCmsLatestVersion(string $current): string
    {
        try {
            if (isset(ee()->el_pings) && method_exists(ee()->el_pings, 'get_version_info')) {
                $info = ee()->el_pings->get_version_info(false);
                $latest = trim((string) ($info['latest_version'] ?? ''));
                if ($latest !== '') {
                    return $latest;
                }
            }
        } catch (\Throwable) {
        }

        return $current;
    }

    private function humanizeHandle(string $handle): string
    {
        $handle = str_replace(['_', '-'], ' ', $handle);

        return ucwords($handle);
    }
}
