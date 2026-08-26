<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Addons\Burrow\Helpers\CredentialCrypto;

class StateService
{
    private const TABLE = 'burrow_runtime_state';

    /**
     * @return array<string,mixed>
     */
    public function getState(): array
    {
        $row = ee()->db->limit(1)->get(self::TABLE)->row_array();
        if (!is_array($row) || $row === []) {
            return $this->defaultState();
        }

        $install = $this->readInstallFields($row);
        $siteStates = $this->decodeJson($row['siteStates'] ?? '[]', []);
        if ($siteStates === [] && trim((string) ($row['projectId'] ?? '')) !== '') {
            $siteStates = $this->synthesizeLegacySiteStates($row);
        }
        // Drop any install-level keys that were incorrectly nested into siteStates.
        foreach ($siteStates as $siteKey => $siteState) {
            if (is_array($siteState)) {
                $siteStates[$siteKey] = $this->siteOnlyFields($siteState);
            }
        }

        $flattened = $this->flattenPrimarySiteView($install, $siteStates);

        return array_merge($this->defaultState(), $flattened, [
            'siteStates' => $siteStates,
        ]);
    }

    /**
     * @return array<string,mixed>
     */
    public function getSiteState(int $siteId): array
    {
        $state = $this->getState();
        $siteKey = (string) $siteId;
        $siteStates = is_array($state['siteStates'] ?? null) ? $state['siteStates'] : [];
        $sitePatch = is_array($siteStates[$siteKey] ?? null)
            ? $siteStates[$siteKey]
            : $this->defaultSiteState($siteId);

        return $this->mergeInstallAndSite($state, $sitePatch);
    }

    /**
     * @param array<string,mixed> $sitePatch
     * @param array<string,mixed>|null $installState
     */
    public function saveSiteState(int $siteId, array $sitePatch, ?array $installState = null): bool
    {
        $current = $this->getState();
        $installState = is_array($installState) ? $installState : [];

        // Call sites often pass install keys in $sitePatch by mistake; route them correctly
        // so they are not stripped by siteOnlyFields() and silently discarded.
        foreach ($this->installFieldKeys() as $key) {
            if (array_key_exists($key, $sitePatch)) {
                if (!array_key_exists($key, $installState)) {
                    $installState[$key] = $sitePatch[$key];
                }
                unset($sitePatch[$key]);
            }
        }

        foreach ($this->installFieldKeys() as $key) {
            if (array_key_exists($key, $installState)) {
                $current[$key] = $installState[$key];
            }
        }

        $siteStates = is_array($current['siteStates'] ?? null) ? $current['siteStates'] : [];
        $siteKey = (string) $siteId;
        $existing = is_array($siteStates[$siteKey] ?? null)
            ? $siteStates[$siteKey]
            : $this->defaultSiteState($siteId);
        $mergedSite = array_merge($existing, $sitePatch, ['siteId' => $siteId]);
        $siteMeta = $this->siteMeta($siteId);
        if ($siteMeta !== null) {
            $mergedSite['siteLabel'] = $siteMeta['label'];
            if (!array_key_exists('siteUrl', $sitePatch) || trim((string) $sitePatch['siteUrl']) === '') {
                $mergedSite['siteUrl'] = $siteMeta['url'];
            }
        }
        $siteStates[$siteKey] = $this->normalizeSiteState($mergedSite, $siteId);
        $current['siteStates'] = $siteStates;

        return $this->saveState($current);
    }

    /**
     * Update install-level fields only, reloading siteStates from DB so a stale
     * in-memory snapshot cannot wipe projectSourceId / sdkState after sync.
     *
     * @param array<string,mixed> $patch
     */
    public function patchInstallState(array $patch): bool
    {
        $current = $this->getState();
        foreach ($this->installFieldKeys() as $key) {
            if (array_key_exists($key, $patch)) {
                $current[$key] = $patch[$key];
            }
        }

        return $this->saveState($current);
    }

    /**
     * @param array<string,mixed> $state
     */
    public function saveState(array $state): bool
    {
        $siteStates = is_array($state['siteStates'] ?? null) ? $state['siteStates'] : [];
        foreach ($siteStates as $siteKey => $siteState) {
            if (!is_array($siteState)) {
                unset($siteStates[$siteKey]);
                continue;
            }
            $siteId = (int) ($siteState['siteId'] ?? $siteKey);
            $resolved = Addon::resolveIngestionKey($siteState);
            if ($resolved['key'] !== '') {
                $siteState['ingestionKey'] = $resolved;
            }
            $siteStates[$siteKey] = $this->normalizeSiteState($siteState, $siteId);
        }

        $flattened = $this->flattenPrimarySiteView($state, $siteStates);
        $resolvedFlat = Addon::resolveIngestionKey($flattened);
        if ($resolvedFlat['key'] !== '') {
            $flattened['ingestionKey'] = $resolvedFlat;
        }

        $now = gmdate('Y-m-d H:i:s');
        $row = ee()->db->limit(1)->get(self::TABLE)->row_array();
        $ingestionPlain = is_array($flattened['ingestionKey'] ?? null) ? $flattened['ingestionKey'] : [];

        $data = [
            'projectId' => (string) ($flattened['projectId'] ?? ''),
            'clientId' => (string) ($flattened['clientId'] ?? ''),
            'organizationId' => (string) ($flattened['organizationId'] ?? ''),
            'projectSourceId' => (string) ($flattened['projectSourceId'] ?? ''),
            'sourceIds' => json_encode((array) ($flattened['sourceIds'] ?? []), JSON_THROW_ON_ERROR),
            'sdkState' => json_encode((array) ($flattened['sdkState'] ?? []), JSON_THROW_ON_ERROR),
            'ingestionKey' => json_encode([
                'key' => CredentialCrypto::seal(trim((string) ($ingestionPlain['key'] ?? '')), CredentialCrypto::INFO_INGESTION_KEY),
                'projectId' => (string) ($ingestionPlain['projectId'] ?? ''),
                'keyPrefix' => (string) ($ingestionPlain['keyPrefix'] ?? ''),
            ], JSON_THROW_ON_ERROR),
            'burrowProject' => json_encode((array) ($flattened['burrowProject'] ?? []), JSON_THROW_ON_ERROR),
            'selectedIntegrations' => json_encode(array_values(array_map('strval', (array) ($state['selectedIntegrations'] ?? []))), JSON_THROW_ON_ERROR),
            'capabilities' => json_encode((array) ($state['capabilities'] ?? []), JSON_THROW_ON_ERROR),
            'integrationSettings' => json_encode((array) ($state['integrationSettings'] ?? []), JSON_THROW_ON_ERROR),
            'lastSnapshot' => json_encode((array) ($flattened['lastSnapshot'] ?? []), JSON_THROW_ON_ERROR),
            'onboardingStep' => (string) ($state['onboardingStep'] ?? 'connection'),
            'onboardingCompleted' => !empty($state['onboardingCompleted']) ? 1 : 0,
            'connectionBaseUrl' => (string) ($state['connectionBaseUrl'] ?? ''),
            'connectionApiKey' => CredentialCrypto::seal(trim((string) ($state['connectionApiKey'] ?? '')), CredentialCrypto::INFO_CONNECTION_API_KEY),
            'siteStates' => json_encode($this->encodeSiteStatesForStorage($siteStates), JSON_THROW_ON_ERROR),
            'dateUpdated' => $now,
        ];

        if (!is_array($row) || $row === []) {
            $data['dateCreated'] = $now;
            ee()->db->insert(self::TABLE, $data);
        } else {
            ee()->db->where('id', (int) $row['id'])->update(self::TABLE, $data);
        }

        return true;
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    public function listSites(): array
    {
        $rows = [];
        foreach (ee('Model')->get('Site')->all() as $site) {
            $siteId = (int) $site->site_id;
            $rows[] = [
                'id' => $siteId,
                'label' => (string) $site->site_label,
                'url' => Addon::siteUrl($siteId),
            ];
        }

        return $rows;
    }

    /**
     * @return array<string,array<string,mixed>>
     */
    public function getLinkedSiteStates(): array
    {
        $state = $this->getState();
        $linked = [];
        foreach ((array) ($state['siteStates'] ?? []) as $siteKey => $siteState) {
            if (!is_array($siteState)) {
                continue;
            }
            if (!empty($siteState['linked']) && trim((string) ($siteState['projectId'] ?? '')) !== '') {
                $linked[(string) $siteKey] = $siteState;
            }
        }

        return $linked;
    }

    public function resolveRuntimeStateForDelivery(?string $projectId, ?int $siteId): array
    {
        if ($siteId !== null && $siteId > 0) {
            return $this->getSiteState($siteId);
        }
        if ($projectId !== null && $projectId !== '') {
            foreach ($this->getLinkedSiteStates() as $siteState) {
                if (trim((string) ($siteState['projectId'] ?? '')) === $projectId) {
                    return $this->mergeInstallAndSite($this->getState(), $siteState);
                }
            }
        }

        return $this->getSiteState(Addon::currentSiteId());
    }

    /**
     * @return array<string,mixed>
     */
    public function defaultState(): array
    {
        $siteId = Addon::currentSiteId();

        return [
            'connectionBaseUrl' => BURROW_DEFAULT_BASE_URL,
            'connectionApiKey' => '',
            'selectedIntegrations' => [],
            'capabilities' => [
                'forms' => [],
                'ecommerce' => [],
                'ecommerce_funnel' => false,
            ],
            'integrationSettings' => [
                'freeform' => ['prefix' => 'EFF', 'forms' => []],
                'cartthrob' => [
                    'mode' => 'track',
                    'enabled' => true,
                    'ecommerceFunnel' => false,
                    'orderStatusMap' => [
                        'fulfilled' => [],
                        'refunded' => [],
                        'cancelled' => [],
                    ],
                ],
                'systemJobs' => [],
                'backfill' => [],
            ],
            'onboardingStep' => 'connection',
            'onboardingCompleted' => false,
            'siteStates' => [
                (string) $siteId => $this->defaultSiteState($siteId),
            ],
            'projectId' => '',
            'clientId' => '',
            'organizationId' => '',
            'projectSourceId' => '',
            'sourceIds' => ['forms' => '', 'ecommerce' => '', 'system' => ''],
            'sdkState' => [],
            'ingestionKey' => ['key' => '', 'projectId' => '', 'keyPrefix' => ''],
            'burrowProject' => ['name' => '', 'path' => '', 'url' => ''],
            'lastSnapshot' => [],
            'linked' => false,
            'enabled' => false,
            'siteId' => $siteId,
            'siteUrl' => Addon::siteUrl($siteId),
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function defaultSiteState(int $siteId): array
    {
        $meta = $this->siteMeta($siteId);

        return [
            'siteId' => $siteId,
            'siteLabel' => (string) ($meta['label'] ?? ('Site ' . $siteId)),
            'siteUrl' => (string) ($meta['url'] ?? ''),
            'projectId' => '',
            'clientId' => '',
            'organizationId' => '',
            'projectSourceId' => '',
            'sourceIds' => ['forms' => '', 'ecommerce' => '', 'system' => ''],
            'sdkState' => [],
            'ingestionKey' => ['key' => '', 'projectId' => '', 'keyPrefix' => ''],
            'burrowProject' => ['name' => '', 'path' => '', 'url' => ''],
            'lastSnapshot' => [],
            'linked' => false,
            'enabled' => false,
        ];
    }

    /**
     * @return list<string>
     */
    private function installFieldKeys(): array
    {
        return [
            'connectionBaseUrl',
            'connectionApiKey',
            'selectedIntegrations',
            'capabilities',
            'integrationSettings',
            'onboardingStep',
            'onboardingCompleted',
        ];
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function readInstallFields(array $row): array
    {
        return [
            'connectionBaseUrl' => (string) ($row['connectionBaseUrl'] ?? BURROW_DEFAULT_BASE_URL),
            'connectionApiKey' => CredentialCrypto::unseal((string) ($row['connectionApiKey'] ?? ''), CredentialCrypto::INFO_CONNECTION_API_KEY),
            'selectedIntegrations' => $this->decodeJson($row['selectedIntegrations'] ?? '[]', []),
            'capabilities' => $this->decodeJson($row['capabilities'] ?? '[]', []),
            'integrationSettings' => $this->decodeJson($row['integrationSettings'] ?? '[]', []),
            'onboardingStep' => (string) ($row['onboardingStep'] ?? 'connection'),
            'onboardingCompleted' => !empty($row['onboardingCompleted']),
        ];
    }

    /**
     * @param array<string,mixed> $install
     * @param array<string,array<string,mixed>> $siteStates
     * @return array<string,mixed>
     */
    private function flattenPrimarySiteView(array $install, array $siteStates): array
    {
        $siteId = Addon::currentSiteId();
        $siteKey = (string) $siteId;
        $siteState = is_array($siteStates[$siteKey] ?? null)
            ? $siteStates[$siteKey]
            : $this->defaultSiteState($siteId);

        return $this->mergeInstallAndSite($install, $siteState);
    }

    /**
     * @param array<string,mixed> $install
     * @param array<string,mixed> $siteState
     * @return array<string,mixed>
     */
    private function mergeInstallAndSite(array $install, array $siteState): array
    {
        $ingestion = $this->decodeJson(is_string($siteState['ingestionKey'] ?? null) ? $siteState['ingestionKey'] : json_encode($siteState['ingestionKey'] ?? []), []);
        if (!is_array($ingestion)) {
            $ingestion = [];
        }
        if (isset($ingestion['key'])) {
            $ingestion['key'] = CredentialCrypto::unseal((string) $ingestion['key'], CredentialCrypto::INFO_INGESTION_KEY);
        }

        // Install fields stay authoritative; siteOnly has install keys stripped.
        $siteOnly = $this->siteOnlyFields($siteState);

        return array_merge($install, $siteOnly, [
            'ingestionKey' => [
                'key' => (string) ($ingestion['key'] ?? ''),
                'projectId' => (string) ($ingestion['projectId'] ?? $siteOnly['projectId'] ?? ''),
                'keyPrefix' => (string) ($ingestion['keyPrefix'] ?? ''),
            ],
            'sourceIds' => is_array($siteOnly['sourceIds'] ?? null) ? $siteOnly['sourceIds'] : ['forms' => '', 'ecommerce' => '', 'system' => ''],
            'sdkState' => is_array($siteOnly['sdkState'] ?? null) ? $siteOnly['sdkState'] : [],
            'burrowProject' => is_array($siteOnly['burrowProject'] ?? null) ? $siteOnly['burrowProject'] : ['name' => '', 'path' => '', 'url' => ''],
            'lastSnapshot' => is_array($siteOnly['lastSnapshot'] ?? null) ? $siteOnly['lastSnapshot'] : [],
        ]);
    }

    /**
     * @param array<string,mixed> $siteState
     * @return array<string,mixed>
     */
    private function siteOnlyFields(array $siteState): array
    {
        foreach ($this->installFieldKeys() as $key) {
            unset($siteState[$key]);
        }
        unset($siteState['siteStates'], $siteState['connectionApiKey'], $siteState['connectionBaseUrl']);

        return $siteState;
    }

    /**
     * @param array<string,mixed> $siteState
     * @return array<string,mixed>
     */
    private function normalizeSiteState(array $siteState, int $siteId): array
    {
        $siteState = $this->siteOnlyFields($siteState);
        $ingestion = is_array($siteState['ingestionKey'] ?? null) ? $siteState['ingestionKey'] : [];
        $plainKey = trim((string) ($ingestion['key'] ?? ''));
        if ($plainKey !== '' && !str_starts_with($plainKey, 'b1:')) {
            $ingestion['key'] = CredentialCrypto::seal($plainKey, CredentialCrypto::INFO_INGESTION_KEY);
        }

        return array_merge($this->defaultSiteState($siteId), $siteState, [
            'siteId' => $siteId,
            'ingestionKey' => $ingestion,
            'linked' => !empty($siteState['linked']),
            'enabled' => !empty($siteState['enabled']),
        ]);
    }

    /**
     * @param array<string,array<string,mixed>> $siteStates
     * @return array<string,array<string,mixed>>
     */
    private function encodeSiteStatesForStorage(array $siteStates): array
    {
        $encoded = [];
        foreach ($siteStates as $key => $siteState) {
            if (!is_array($siteState)) {
                continue;
            }
            $siteId = (int) ($siteState['siteId'] ?? $key);
            $encoded[(string) $key] = $this->normalizeSiteState($siteState, $siteId);
        }

        return $encoded;
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,array<string,mixed>>
     */
    private function synthesizeLegacySiteStates(array $row): array
    {
        $siteId = Addon::currentSiteId();
        $ingestion = $this->decodeJson($row['ingestionKey'] ?? '[]', []);
        if (is_array($ingestion) && isset($ingestion['key'])) {
            $ingestion['key'] = CredentialCrypto::unseal((string) $ingestion['key'], CredentialCrypto::INFO_INGESTION_KEY);
        }

        return [
            (string) $siteId => [
                'siteId' => $siteId,
                'siteUrl' => Addon::siteUrl($siteId),
                'projectId' => (string) ($row['projectId'] ?? ''),
                'clientId' => (string) ($row['clientId'] ?? ''),
                'organizationId' => (string) ($row['organizationId'] ?? ''),
                'projectSourceId' => (string) ($row['projectSourceId'] ?? ''),
                'sourceIds' => $this->decodeJson($row['sourceIds'] ?? '[]', []),
                'sdkState' => $this->decodeJson($row['sdkState'] ?? '[]', []),
                'ingestionKey' => is_array($ingestion) ? $ingestion : [],
                'burrowProject' => $this->decodeJson($row['burrowProject'] ?? '[]', []),
                'lastSnapshot' => $this->decodeJson($row['lastSnapshot'] ?? '[]', []),
                'linked' => trim((string) ($row['projectId'] ?? '')) !== '',
                'enabled' => trim((string) ($row['projectId'] ?? '')) !== '',
            ],
        ];
    }

    /**
     * @return array{label:string,url:string}|null
     */
    private function siteMeta(int $siteId): ?array
    {
        $site = ee('Model')->get('Site', $siteId)->first();
        if ($site === null) {
            return null;
        }

        return [
            'label' => (string) $site->site_label,
            'url' => Addon::siteUrl($siteId),
        ];
    }

    /**
     * @return array<mixed>
     */
    private function decodeJson(mixed $value, array $default): array
    {
        if (is_array($value)) {
            return $value;
        }
        if (!is_string($value) || trim($value) === '') {
            return $default;
        }
        $decoded = json_decode($value, true);

        return is_array($decoded) ? $decoded : $default;
    }
}
