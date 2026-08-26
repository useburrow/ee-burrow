<?php

namespace Burrow\Addons\Burrow\Services;

final class Addon
{
    public static function state(): StateService
    {
        return ee('burrow:State');
    }

    public static function api(): BurrowApiService
    {
        return ee('burrow:BurrowApi');
    }

    public static function queue(): QueueService
    {
        return ee('burrow:Queue');
    }

    public static function logs(): EventLogService
    {
        return ee('burrow:EventLog');
    }

    public static function integrations(): IntegrationsService
    {
        return ee('burrow:Integrations');
    }

    public static function forms(): FormTrackingService
    {
        return ee('burrow:FormTracking');
    }

    public static function commerce(): CommerceTrackingService
    {
        return ee('burrow:CommerceTracking');
    }

    public static function snapshot(): SystemSnapshotService
    {
        return ee('burrow:SystemSnapshot');
    }

    public static function backfill(): BackfillService
    {
        return ee('burrow:Backfill');
    }

    public static function queueBridge(): QueueBridge
    {
        return ee('burrow:QueueBridge');
    }

    public static function baseUrl(?array $state = null): string
    {
        $state ??= self::state()->getState();
        $url = trim((string) ($state['connectionBaseUrl'] ?? ''));

        return $url !== '' ? rtrim($url, '/') : BURROW_DEFAULT_BASE_URL;
    }

    public static function apiKey(?array $state = null): string
    {
        $state ??= self::state()->getState();

        return trim((string) ($state['connectionApiKey'] ?? ''));
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{key:string,projectId:string,keyPrefix:string}
     */
    public static function resolveIngestionKey(array $runtimeState): array
    {
        $ingestion = is_array($runtimeState['ingestionKey'] ?? null) ? $runtimeState['ingestionKey'] : [];
        $key = trim((string) ($ingestion['key'] ?? ''));
        if ($key === '') {
            $sdk = is_array($runtimeState['sdkState'] ?? null) ? $runtimeState['sdkState'] : [];
            $key = trim((string) ($sdk['ingestionKey'] ?? ''));
        }

        return [
            'key' => $key,
            'projectId' => trim((string) ($ingestion['projectId'] ?? $runtimeState['projectId'] ?? '')),
            'keyPrefix' => trim((string) ($ingestion['keyPrefix'] ?? '')),
        ];
    }

    /**
     * @param array<string,mixed>|null $runtimeState
     */
    public static function canDispatch(?array $runtimeState = null): bool
    {
        $runtimeState ??= self::state()->getSiteState((int) ee()->config->item('site_id'));
        if (empty($runtimeState['onboardingCompleted']) && empty($runtimeState['linked'])) {
            return false;
        }
        if (trim((string) ($runtimeState['projectId'] ?? '')) === '') {
            return false;
        }
        if (self::apiKey($runtimeState) === '' && self::resolveIngestionKey($runtimeState)['key'] === '') {
            return false;
        }

        return true;
    }

    public static function currentSiteId(): int
    {
        return (int) ee()->config->item('site_id');
    }

    public static function siteUrl(?int $siteId = null): string
    {
        $siteId ??= self::currentSiteId();
        $prefs = [];
        try {
            $prefs = ee()->config->get_cached_site_prefs($siteId);
        } catch (\Throwable) {
            $prefs = [];
        }

        if (!is_array($prefs) || $prefs === []) {
            $prefs = is_array(ee()->config->config ?? null) ? ee()->config->config : [];
        }

        foreach (['site_url', 'base_url'] as $key) {
            $value = trim((string) ($prefs[$key] ?? ''));
            if ($value === '' && (int) ee()->config->item('site_id') === $siteId) {
                $value = trim((string) (ee()->config->item($key) ?: ''));
            }
            if ($value === '') {
                continue;
            }
            $value = self::expandConfigUrl($value, $prefs);

            return rtrim($value, '/');
        }

        return '';
    }

    /**
     * @param array<string,mixed> $prefs
     */
    private static function expandConfigUrl(string $value, array $prefs): string
    {
        if (!str_contains($value, '{')) {
            return $value;
        }

        $baseUrl = trim((string) ($prefs['base_url'] ?? ee()->config->item('base_url') ?: ''));
        if ($baseUrl !== '' && !str_contains($baseUrl, '{')) {
            $value = str_replace('{base_url}', rtrim($baseUrl, '/') . '/', $value);
        }

        // EE config variables like {base_url} / {site_url}.
        if (function_exists('parse_config_variables')) {
            try {
                $parsed = parse_config_variables($value);
                if (is_string($parsed) && $parsed !== '') {
                    $value = $parsed;
                }
            } catch (\Throwable) {
            }
        }

        // Last resort: absolute URL from current request host.
        if (str_contains($value, '{') && !empty($_SERVER['HTTP_HOST'])) {
            $scheme = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
            $origin = $scheme . '://' . $_SERVER['HTTP_HOST'] . '/';
            $value = str_replace(['{base_url}', '{site_url}'], $origin, $value);
        }

        return $value;
    }
}
