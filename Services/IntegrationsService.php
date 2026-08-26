<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Addons\Burrow\Integrations\Forms\FreeformNextAdapter;

class IntegrationsService
{
    public function isFreeformInstalled(): bool
    {
        return $this->isModuleInstalled('freeform_next');
    }

    public function isCartthrobInstalled(): bool
    {
        return $this->isModuleInstalled('cartthrob');
    }

    /**
     * True only when the EE module row exists (ignores leftover fieldtypes).
     */
    private function isModuleInstalled(string $shortname): bool
    {
        try {
            $row = ee()->db
                ->select('module_id')
                ->where('LOWER(module_name)', strtolower($shortname))
                ->limit(1)
                ->get('modules')
                ->row_array();

            return is_array($row) && $row !== [];
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Fixed provider order (Craft-parity). Selected integrations are intersected with this.
     *
     * @return list<string>
     */
    public function integrationOrder(): array
    {
        return ['freeform', 'cartthrob'];
    }

    /**
     * @param array<int|string,mixed> $selected
     * @return list<string>
     */
    public function normalizeSelectedIntegrations(array $selected, bool $requireInstalled = false): array
    {
        $selected = array_values(array_filter(array_map('strval', $selected), static fn (string $id): bool => $id !== ''));
        $allowed = [];
        foreach ($this->integrationOrder() as $id) {
            if (!in_array($id, $selected, true)) {
                continue;
            }
            if ($requireInstalled) {
                if ($id === 'freeform' && !$this->isFreeformInstalled()) {
                    continue;
                }
                if ($id === 'cartthrob' && !$this->isCartthrobInstalled()) {
                    continue;
                }
            }
            $allowed[] = $id;
        }

        return $allowed;
    }

    /**
     * Read integration checkboxes from the wizard POST (Craft uses integrations[]).
     *
     * @return list<string>
     */
    public function readPostedIntegrations(): array
    {
        $posted = [];

        // Always-submitted CSV hidden field (JS-synced; survives EE checkbox quirks)
        $csv = trim((string) ($_POST['burrow_integrations'] ?? ee()->input->post('burrow_integrations') ?: ''));
        if ($csv !== '') {
            foreach (explode(',', $csv) as $part) {
                $part = trim((string) $part);
                if ($part !== '') {
                    $posted[] = $part;
                }
            }
        }

        // Preferred: integrations[] (Craft-parity)
        $fromArray = $_POST['integrations'] ?? ee()->input->post('integrations');
        if (is_array($fromArray)) {
            $posted = array_merge($posted, $fromArray);
        }

        // Legacy / alternate name
        $legacy = $_POST['selectedIntegrations'] ?? ee()->input->post('selectedIntegrations');
        if (is_array($legacy)) {
            $posted = array_merge($posted, $legacy);
        }

        // Discrete checkbox fields
        $freeform = $_POST['integration_freeform'] ?? ee()->input->post('integration_freeform');
        $cartthrob = $_POST['integration_cartthrob'] ?? ee()->input->post('integration_cartthrob');
        if ($freeform === 'y' || $freeform === '1' || $freeform === 1 || $freeform === true) {
            $posted[] = 'freeform';
        }
        if ($cartthrob === 'y' || $cartthrob === '1' || $cartthrob === 1 || $cartthrob === true) {
            $posted[] = 'cartthrob';
        }

        return $this->normalizeSelectedIntegrations($posted, true);
    }

    /**
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public function buildCapabilities(array $state): array
    {
        $selected = $this->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
        $formsEnabled = in_array('freeform', $selected, true) && $this->isFreeformInstalled();
        $commerceEnabled = $this->isCartthrobTrackingEnabled($state);
        $funnel = $commerceEnabled && !empty($settings['cartthrob']['ecommerceFunnel']);

        return [
            'forms' => $formsEnabled ? ['freeform_next' => true] : [],
            'ecommerce' => $commerceEnabled ? ['cartthrob' => true] : [],
            'ecommerce_funnel' => $funnel,
        ];
    }

    /**
     * CartThrob tracking is on when selected, installed, and mode is not off.
     *
     * @param array<string,mixed> $state
     */
    public function isCartthrobTrackingEnabled(array $state): bool
    {
        $selected = $this->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        if (!in_array('cartthrob', $selected, true) || !$this->isCartthrobInstalled()) {
            return false;
        }

        $settings = is_array($state['integrationSettings']['cartthrob'] ?? null)
            ? $state['integrationSettings']['cartthrob']
            : [];
        $mode = isset($settings['mode']) ? trim((string) $settings['mode']) : null;
        if ($mode === null || $mode === '') {
            // Legacy checkbox shape.
            return array_key_exists('enabled', $settings) ? !empty($settings['enabled']) : true;
        }

        return $mode !== 'off';
    }

    /**
     * Order statuses from the CartThrob orders channel (EE statuses).
     *
     * @return array<int,array{id:string,handle:string,name:string,color:string}>
     */
    public function discoverCartthrobOrderStatuses(): array
    {
        if (!$this->isCartthrobInstalled() || !ee()->db->table_exists('cartthrob_settings')) {
            return [];
        }

        $channelRow = ee()->db
            ->select('value')
            ->where('`key`', 'orders_channel')
            ->limit(1)
            ->get('cartthrob_settings')
            ->row_array();
        $channelId = (int) ($channelRow['value'] ?? 0);
        if ($channelId <= 0 || !ee()->db->table_exists('statuses') || !ee()->db->table_exists('channels_statuses')) {
            return [];
        }

        $rows = ee()->db
            ->select('s.status_id, s.status, s.highlight')
            ->from('statuses s')
            ->join('channels_statuses cs', 'cs.status_id = s.status_id', 'inner')
            ->where('cs.channel_id', $channelId)
            ->order_by('s.status_order', 'ASC')
            ->get()
            ->result_array();

        $statuses = [];
        foreach ($rows as $row) {
            $name = trim((string) ($row['status'] ?? ''));
            if ($name === '') {
                continue;
            }
            $color = trim((string) ($row['highlight'] ?? ''));
            if ($color !== '' && $color[0] !== '#') {
                $color = '#' . $color;
            }
            $statuses[] = [
                'id' => (string) ($row['status_id'] ?? $name),
                'handle' => $name,
                'name' => $name,
                'color' => $color,
            ];
        }

        return $statuses;
    }

    /**
     * @param array<string,mixed> $body
     * @return array{mode:string,enabled:bool,ecommerceFunnel:bool,orderStatusMap:array<string,array<int,string>>}
     */
    public function normalizeCartthrobSettingsFromRequest(array $body): array
    {
        $mode = trim((string) ($body['commerceMode'] ?? $body['cartthrobMode'] ?? 'track'));
        if (!in_array($mode, ['track', 'off'], true)) {
            $mode = 'track';
        }

        $funnel = false;
        if ($mode === 'track') {
            $funnelRaw = $body['ecommerceFunnel'] ?? $body['cartthrob_funnel'] ?? null;
            $funnel = $funnelRaw === '1' || $funnelRaw === 'y' || $funnelRaw === 1 || $funnelRaw === true;
        }

        $orderStatusMap = [];
        foreach (['fulfilled', 'refunded', 'cancelled'] as $lifecycleState) {
            $raw = $body['orderStatusMap_' . $lifecycleState] ?? [];
            $handles = [];
            if (is_array($raw)) {
                foreach ($raw as $handle) {
                    $h = trim((string) $handle);
                    if ($h !== '') {
                        $handles[] = $h;
                    }
                }
            }
            $orderStatusMap[$lifecycleState] = array_values(array_unique($handles));
        }

        return [
            'mode' => $mode,
            'enabled' => $mode === 'track',
            'ecommerceFunnel' => $funnel,
            'orderStatusMap' => $orderStatusMap,
        ];
    }

    /**
     * @param array<string,mixed> $state
     * @return array<int,array<string,mixed>>
     */
    public function buildFormsContracts(array $state): array
    {
        $selected = $this->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        if (!in_array('freeform', $selected, true) || !$this->isFreeformInstalled()) {
            return [];
        }

        return (new FreeformNextAdapter())->buildContracts($state);
    }

    /**
     * @param string[] $selected
     * @return array<string,string>
     */
    public function buildWizardSteps(array $selected): array
    {
        $selected = $this->normalizeSelectedIntegrations($selected, true);
        $steps = [
            'connection' => lang('burrow_connection'),
            'project' => lang('burrow_project'),
            'integrations' => lang('burrow_integrations'),
        ];
        foreach ($selected as $id) {
            if ($id === 'freeform') {
                $steps['freeform'] = lang('burrow_freeform');
            } elseif ($id === 'cartthrob') {
                $steps['cartthrob'] = lang('burrow_cartthrob');
            }
        }
        $steps['review'] = lang('burrow_review');
        $steps['finish'] = lang('burrow_finish');

        return $steps;
    }

    /**
     * @param string[] $selected
     * @return list<string>
     */
    public function wizardStepOrder(array $selected): array
    {
        return array_keys($this->buildWizardSteps($selected));
    }

    /**
     * @param string[] $selected
     */
    public function nextWizardStep(string $fromStep, array $selected): string
    {
        $keys = $this->wizardStepOrder($selected);
        $index = array_search($fromStep, $keys, true);
        if ($index === false) {
            return 'review';
        }

        return (string) ($keys[$index + 1] ?? 'review');
    }

    /**
     * @param string[] $selected
     */
    public function previousWizardStep(string $fromStep, array $selected): ?string
    {
        $keys = $this->wizardStepOrder($selected);
        $index = array_search($fromStep, $keys, true);
        if ($index === false || $index <= 0) {
            return null;
        }

        return (string) $keys[$index - 1];
    }

    /**
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string,contractsCount:int,contractsSynced:bool,snapshotSynced:bool,runtimeState:array<string,mixed>}
     */
    public function syncContracts(array $runtimeState): array
    {
        $siteId = Addon::currentSiteId();
        $runtimeState = Addon::state()->getSiteState($siteId);
        // Ensure install-level fields are present (getSiteState already merges them).
        if (!Addon::canDispatch($runtimeState)) {
            return [
                'ok' => false,
                'error' => lang('burrow_not_linked'),
                'contractsCount' => 0,
                'contractsSynced' => false,
                'snapshotSynced' => false,
                'runtimeState' => $runtimeState,
            ];
        }

        // Prefer a concrete site URL for Burrow payloads (never leave "{base_url}").
        $resolvedSiteUrl = Addon::siteUrl($siteId);
        if ($resolvedSiteUrl !== '' && trim((string) ($runtimeState['siteUrl'] ?? '')) !== $resolvedSiteUrl) {
            $runtimeState['siteUrl'] = $resolvedSiteUrl;
        }

        $contracts = $this->buildFormsContracts($runtimeState);
        $contractsCount = count($contracts);
        $contractsSynced = false;
        $snapshotSynced = false;

        if ($contractsCount > 0) {
            $result = Addon::api()->submitFormsContracts(
                Addon::baseUrl($runtimeState),
                Addon::apiKey($runtimeState),
                $runtimeState,
                $contracts
            );
            if (!$result['ok']) {
                Addon::logs()->log('error', 'Forms contract sync failed', 'settings', 'system', null, [
                    'error' => $result['error'] ?? '',
                ]);

                return [
                    'ok' => false,
                    'error' => (string) ($result['error'] ?? lang('burrow_action_failed')),
                    'contractsCount' => $contractsCount,
                    'contractsSynced' => false,
                    'snapshotSynced' => false,
                    'runtimeState' => $runtimeState,
                ];
            }

            $runtimeState['sdkState'] = is_array($result['sdkState'] ?? null)
                ? $result['sdkState']
                : (array) ($runtimeState['sdkState'] ?? []);
            $contractMappings = is_array($result['contractMappings'] ?? null) ? $result['contractMappings'] : [];
            if ($contractMappings !== []) {
                $runtimeState['sdkState']['contractMappings'] = $contractMappings;
            }

            $projectSourceId = trim((string) ($result['projectSourceId'] ?? ''));
            if ($projectSourceId === '') {
                $projectSourceId = trim((string) ($runtimeState['sdkState']['formsProjectSourceId'] ?? ''));
            }
            if ($projectSourceId !== '') {
                $runtimeState['projectSourceId'] = $projectSourceId;
                $runtimeState['sdkState']['formsProjectSourceId'] = $projectSourceId;
                $sourceIds = is_array($runtimeState['sourceIds'] ?? null) ? $runtimeState['sourceIds'] : [];
                $sourceIds['forms'] = $projectSourceId;
                if (trim((string) ($sourceIds['ecommerce'] ?? '')) === '') {
                    $sourceIds['ecommerce'] = $projectSourceId;
                }
                if (trim((string) ($sourceIds['system'] ?? '')) === '') {
                    $sourceIds['system'] = $projectSourceId;
                }
                $runtimeState['sourceIds'] = $sourceIds;
            }

            $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null)
                ? $runtimeState['integrationSettings']
                : [];
            $integrationSettings['contractSync'] = [
                'version' => trim((string) ($result['contractsVersion'] ?? '')),
                'syncedAt' => gmdate('c'),
                'mappingCount' => count($contractMappings),
                'projectSourceId' => $projectSourceId,
            ];
            $runtimeState['integrationSettings'] = $integrationSettings;
            $contractsSynced = true;

            Addon::logs()->log('info', 'Forms contracts synced to Burrow', 'settings', 'system', null, [
                'contractsCount' => $contractsCount,
                'contractsVersion' => trim((string) ($result['contractsVersion'] ?? '')),
                'projectSourceId' => $projectSourceId,
            ]);

            // Persist source IDs before snapshot so publish/backfill can resolve channels.
            Addon::state()->saveSiteState($siteId, [
                'projectSourceId' => (string) ($runtimeState['projectSourceId'] ?? ''),
                'sourceIds' => (array) ($runtimeState['sourceIds'] ?? []),
                'sdkState' => (array) ($runtimeState['sdkState'] ?? []),
            ], [
                'integrationSettings' => (array) ($runtimeState['integrationSettings'] ?? []),
            ]);
        }

        $snapshotResult = Addon::snapshot()->publishSnapshot($runtimeState, true);
        if (!empty($snapshotResult['ok'])) {
            $snapshotSynced = true;
            $integrationSettings = is_array($runtimeState['integrationSettings'] ?? null)
                ? $runtimeState['integrationSettings']
                : [];
            $systemJobs = is_array($integrationSettings['systemJobs'] ?? null)
                ? $integrationSettings['systemJobs']
                : [];
            $systemJobs['snapshotLastRunAt'] = gmdate('c');
            $systemJobs['snapshotQueuedAt'] = '';
            $systemJobs['snapshotLastError'] = '';
            $integrationSettings['systemJobs'] = $systemJobs;
            $runtimeState['integrationSettings'] = $integrationSettings;
        } elseif ($contractsCount === 0) {
            // Nothing to sync and snapshot failed — still surface the error.
            return [
                'ok' => false,
                'error' => (string) ($snapshotResult['error'] ?? lang('burrow_action_failed')),
                'contractsCount' => 0,
                'contractsSynced' => false,
                'snapshotSynced' => false,
                'runtimeState' => $runtimeState,
            ];
        }

        Addon::state()->saveSiteState($siteId, [
            'enabled' => true,
            'linked' => true,
            'siteUrl' => (string) ($runtimeState['siteUrl'] ?? $resolvedSiteUrl),
            'projectId' => (string) ($runtimeState['projectId'] ?? ''),
            'clientId' => (string) ($runtimeState['clientId'] ?? ''),
            'organizationId' => (string) ($runtimeState['organizationId'] ?? ''),
            'projectSourceId' => (string) ($runtimeState['projectSourceId'] ?? ''),
            'sourceIds' => (array) ($runtimeState['sourceIds'] ?? []),
            'sdkState' => (array) ($runtimeState['sdkState'] ?? []),
            'ingestionKey' => (array) ($runtimeState['ingestionKey'] ?? []),
            'burrowProject' => (array) ($runtimeState['burrowProject'] ?? []),
            'lastSnapshot' => (array) ($runtimeState['lastSnapshot'] ?? []),
        ], [
            'selectedIntegrations' => (array) ($runtimeState['selectedIntegrations'] ?? []),
            'capabilities' => (array) ($runtimeState['capabilities'] ?? []),
            'integrationSettings' => (array) ($runtimeState['integrationSettings'] ?? []),
            'connectionBaseUrl' => (string) ($runtimeState['connectionBaseUrl'] ?? ''),
            'connectionApiKey' => (string) ($runtimeState['connectionApiKey'] ?? ''),
        ]);

        return [
            'ok' => true,
            'error' => $snapshotSynced ? '' : (string) ($snapshotResult['error'] ?? ''),
            'contractsCount' => $contractsCount,
            'contractsSynced' => $contractsSynced,
            'snapshotSynced' => $snapshotSynced,
            'runtimeState' => $runtimeState,
        ];
    }

    /**
     * Ensure projectSourceId / channel sourceIds exist (required for snapshot + backfill).
     * Re-syncs forms contracts when freeform is configured and IDs are missing.
     *
     * @param array<string,mixed> $runtimeState
     * @return array{ok:bool,error:string,runtimeState:array<string,mixed>}
     */
    public function ensureSourceIds(array $runtimeState): array
    {
        $normalize = static function (array $state): array {
            $formsSource = trim((string) ($state['projectSourceId'] ?? ''));
            if ($formsSource === '') {
                $formsSource = trim((string) ($state['sdkState']['formsProjectSourceId'] ?? ''));
            }
            if ($formsSource === '') {
                return $state;
            }
            $state['projectSourceId'] = $formsSource;
            $sourceIds = is_array($state['sourceIds'] ?? null) ? $state['sourceIds'] : [];
            foreach (['forms', 'ecommerce', 'system'] as $channel) {
                if (trim((string) ($sourceIds[$channel] ?? '')) === '') {
                    $sourceIds[$channel] = $formsSource;
                }
            }
            $state['sourceIds'] = $sourceIds;
            $sdkState = is_array($state['sdkState'] ?? null) ? $state['sdkState'] : [];
            $sdkState['formsProjectSourceId'] = $formsSource;
            $state['sdkState'] = $sdkState;

            return $state;
        };

        $runtimeState = $normalize($runtimeState);
        $formsSource = trim((string) ($runtimeState['projectSourceId'] ?? ''));
        if ($formsSource !== '') {
            Addon::state()->saveSiteState(Addon::currentSiteId(), [
                'projectSourceId' => $formsSource,
                'sourceIds' => (array) ($runtimeState['sourceIds'] ?? []),
                'sdkState' => (array) ($runtimeState['sdkState'] ?? []),
            ]);

            return ['ok' => true, 'error' => '', 'runtimeState' => $runtimeState];
        }

        $runtimeState = $normalize(Addon::state()->getSiteState(Addon::currentSiteId()));
        $formsSource = trim((string) ($runtimeState['projectSourceId'] ?? ''));
        if ($formsSource !== '') {
            Addon::state()->saveSiteState(Addon::currentSiteId(), [
                'projectSourceId' => $formsSource,
                'sourceIds' => (array) ($runtimeState['sourceIds'] ?? []),
                'sdkState' => (array) ($runtimeState['sdkState'] ?? []),
            ]);

            return ['ok' => true, 'error' => '', 'runtimeState' => $runtimeState];
        }

        $selected = $this->normalizeSelectedIntegrations((array) ($runtimeState['selectedIntegrations'] ?? []), false);
        if (!in_array('freeform', $selected, true)) {
            return [
                'ok' => false,
                'error' => 'Missing Burrow projectSourceId. Sync forms contracts (or select Freeform and sync) before snapshot/backfill.',
                'runtimeState' => $runtimeState,
            ];
        }

        $sync = $this->syncContracts($runtimeState);
        $fresh = $normalize(Addon::state()->getSiteState(Addon::currentSiteId()));
        $ok = trim((string) ($fresh['projectSourceId'] ?? '')) !== '';

        return [
            'ok' => $ok,
            'error' => $ok ? '' : (string) ($sync['error'] ?? 'Could not obtain projectSourceId from contract sync.'),
            'runtimeState' => $fresh,
        ];
    }

    /**
     * Craft-parity payload for the Review wizard step.
     *
     * @param array<string,mixed> $state
     * @return array{
     *     integrationCount:int,
     *     configuredCount:int,
     *     contractCount:int,
     *     mappedFieldTotal:int,
     *     readinessRows:array<int,array{name:string,status:string}>,
     *     contractRows:array<int,array{provider:string,formName:string,externalFormId:string,siteName:string,mode:string,mappingCount:int}>,
     *     lastSyncAt:string,
     *     lastSyncVersion:string
     * }
     */
    public function buildReviewData(array $state): array
    {
        $selected = $this->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        $contracts = $this->buildFormsContracts($state);
        $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];

        $contractCountByIntegration = [
            'freeform' => 0,
        ];
        $contractRows = [];
        $mappedFieldTotal = 0;
        $siteName = trim((string) (ee()->config->item('site_name') ?: 'Site'));

        foreach ($contracts as $contract) {
            $providerKey = trim((string) ($contract['provider'] ?? ''));
            if ($providerKey === 'ee-freeform' || $providerKey === 'freeform') {
                $contractCountByIntegration['freeform']++;
            }
            $mode = trim((string) ($contract['mode'] ?? 'count_only'));
            $modeLabel = $mode === 'custom_fields'
                ? lang('burrow_mode_custom_fields')
                : ($mode === 'off' ? lang('burrow_mode_off') : lang('burrow_mode_count_only'));
            $mappingCount = is_array($contract['fieldMappings'] ?? null)
                ? count($contract['fieldMappings'])
                : 0;
            $mappedFieldTotal += $mappingCount;
            $contractRows[] = [
                'provider' => lang('burrow_freeform'),
                'formName' => trim((string) ($contract['formName'] ?? '')) ?: '—',
                'externalFormId' => trim((string) ($contract['externalFormId'] ?? '')) ?: '—',
                'siteName' => $siteName,
                'mode' => $modeLabel,
                'mappingCount' => $mappingCount,
            ];
        }

        $readinessRows = [];
        foreach ($selected as $integration) {
            $status = lang('burrow_status_configured');
            if ($integration === 'freeform') {
                $status = $contractCountByIntegration['freeform'] > 0
                    ? lang('burrow_status_configured')
                    : lang('burrow_status_needs_setup');
            } elseif ($integration === 'cartthrob') {
                $ct = is_array($settings['cartthrob'] ?? null) ? $settings['cartthrob'] : [];
                $mode = trim((string) ($ct['mode'] ?? ''));
                if ($mode === 'off') {
                    $status = lang('burrow_status_off');
                } elseif ($mode === 'track' || !empty($ct['enabled']) || array_key_exists('mode', $ct)) {
                    $status = lang('burrow_status_configured');
                } else {
                    $status = lang('burrow_status_needs_setup');
                }
            }
            $readinessRows[] = [
                'name' => $integration === 'freeform'
                    ? lang('burrow_freeform')
                    : ($integration === 'cartthrob' ? lang('burrow_cartthrob') : $integration),
                'status' => $status,
            ];
        }

        $configuredCount = 0;
        foreach ($readinessRows as $row) {
            $normalized = strtolower((string) ($row['status'] ?? ''));
            if (str_contains($normalized, 'configured') || str_contains($normalized, 'ready')) {
                $configuredCount++;
            }
        }

        $sdkState = is_array($state['sdkState'] ?? null) ? $state['sdkState'] : [];
        $contractMeta = is_array($settings['contractSync'] ?? null) ? $settings['contractSync'] : [];
        if ($contractMeta === [] && is_array($sdkState['formsContracts'] ?? null)) {
            $contractMeta = $sdkState['formsContracts'];
        }

        return [
            'integrationCount' => count($readinessRows),
            'configuredCount' => $configuredCount,
            'contractCount' => count($contractRows),
            'mappedFieldTotal' => $mappedFieldTotal,
            'readinessRows' => $readinessRows,
            'contractRows' => $contractRows,
            'lastSyncAt' => trim((string) ($contractMeta['syncedAt'] ?? $contractMeta['updatedAt'] ?? '')),
            'lastSyncVersion' => trim((string) ($contractMeta['version'] ?? '')),
        ];
    }

    /**
     * Craft-parity finish summary for the wizard Finish step.
     *
     * @param array<string,mixed> $state
     * @return array{
     *     projectId:string,
     *     projectUrl:string,
     *     siteUrl:string,
     *     integrationSummaryRows:array<int,array{key:string,label:string,detail:string}>,
     *     contractRows:array<int,array{provider:string,formName:string,externalFormId:string,mode:string,mappingCount:int}>,
     *     contractSyncMeta:array<string,mixed>,
     *     hasFormsIntegration:bool,
     *     hasEcommerceIntegration:bool,
     *     ecommerceTracking:bool,
     *     availableBackfillSources:list<string>,
     *     backfillPresets:array<string,string>,
     *     backfillSources:list<string>,
     *     backfillState:array<string,mixed>,
     *     backfillStatus:string
     * }
     */
    public function buildFinishData(array $state): array
    {
        $selected = $this->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
        $review = $this->buildReviewData($state);
        $contracts = $this->buildFormsContracts($state);

        $contractsByProvider = [];
        foreach ($contracts as $contract) {
            if (empty($contract['enabled'])) {
                continue;
            }
            $providerKey = trim((string) ($contract['provider'] ?? ''));
            if ($providerKey === 'ee-freeform' || $providerKey === 'freeform') {
                $providerKey = 'freeform';
            }
            if ($providerKey === '') {
                continue;
            }
            $contractsByProvider[$providerKey] = (int) ($contractsByProvider[$providerKey] ?? 0) + 1;
        }

        $integrationSummaryRows = [];
        foreach ($selected as $integrationKey) {
            $detail = '';
            if ($integrationKey === 'freeform') {
                $count = (int) ($contractsByProvider['freeform'] ?? 0);
                $detail = $count . ' form' . ($count === 1 ? '' : 's');
            } elseif ($integrationKey === 'cartthrob') {
                $ct = is_array($settings['cartthrob'] ?? null) ? $settings['cartthrob'] : [];
                $mode = (string) ($ct['mode'] ?? 'track');
                $funnel = !empty($ct['ecommerceFunnel']);
                $statusMap = is_array($ct['orderStatusMap'] ?? null) ? $ct['orderStatusMap'] : [];
                $mappedCount = 0;
                foreach ($statusMap as $handles) {
                    if (is_array($handles)) {
                        $mappedCount += count($handles);
                    }
                }
                if ($mode !== 'track') {
                    $detail = 'Off';
                } elseif ($funnel && $mappedCount > 0) {
                    $detail = 'Orders + Funnel + ' . $mappedCount . ' status mapping' . ($mappedCount === 1 ? '' : 's');
                } elseif ($funnel) {
                    $detail = 'Orders and line items + Funnel';
                } elseif ($mappedCount > 0) {
                    $detail = 'Orders + ' . $mappedCount . ' status mapping' . ($mappedCount === 1 ? '' : 's');
                } else {
                    $detail = 'Orders and line items';
                }
            }
            $integrationSummaryRows[] = [
                'key' => $integrationKey,
                'label' => $integrationKey === 'freeform'
                    ? lang('burrow_freeform')
                    : ($integrationKey === 'cartthrob' ? lang('burrow_cartthrob') : $integrationKey),
                'detail' => $detail,
            ];
        }

        $availableBackfillSources = Addon::backfill()->availableSources($state);
        $backfillState = is_array($settings['backfill'] ?? null) ? $settings['backfill'] : [];
        $backfillSources = array_values(array_filter(array_map('strval', (array) ($backfillState['sources'] ?? $availableBackfillSources))));
        $backfillSources = array_values(array_intersect($backfillSources, $availableBackfillSources));
        if ($backfillSources === []) {
            $backfillSources = $availableBackfillSources;
        }

        $ct = is_array($settings['cartthrob'] ?? null) ? $settings['cartthrob'] : [];
        $contractMeta = is_array($settings['contractSync'] ?? null) ? $settings['contractSync'] : [];
        if ($contractMeta === [] && !empty($review['lastSyncAt'])) {
            $contractMeta = [
                'syncedAt' => $review['lastSyncAt'],
                'version' => $review['lastSyncVersion'] ?? '',
            ];
        }

        return [
            'projectId' => trim((string) ($state['projectId'] ?? '')),
            'projectUrl' => $this->resolveProjectUrl($state),
            'baseUrl' => Addon::baseUrl($state),
            'siteUrl' => Addon::siteUrl(),
            'integrationSummaryRows' => $integrationSummaryRows,
            'contractRows' => $review['contractRows'],
            'contractSyncMeta' => $contractMeta,
            'hasFormsIntegration' => in_array('freeform', $selected, true),
            'hasEcommerceIntegration' => in_array('cartthrob', $selected, true),
            'ecommerceTracking' => (string) ($ct['mode'] ?? 'off') === 'track',
            'availableBackfillSources' => $availableBackfillSources,
            'backfillPresets' => Addon::backfill()->presetOptions(),
            'backfillSources' => $backfillSources,
            'backfillState' => $backfillState,
            'backfillStatus' => trim((string) ($backfillState['status'] ?? '')),
        ];
    }

    /**
     * @param array<string,mixed> $runtimeState
     */
    public function resolveProjectUrl(array $runtimeState): string
    {
        $projectUrl = trim((string) ($runtimeState['burrowProject']['url'] ?? ''));
        if ($projectUrl !== '') {
            return $projectUrl;
        }

        $path = trim((string) ($runtimeState['burrowProject']['path'] ?? ''));
        $baseUrl = Addon::baseUrl($runtimeState);
        if ($path === '' || $baseUrl === '') {
            return '';
        }

        $parts = parse_url($baseUrl);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            return '';
        }

        $host = (string) $parts['host'];
        if (str_starts_with($host, 'api.')) {
            $host = 'app.' . substr($host, 4);
        }

        return (string) $parts['scheme'] . '://' . $host . '/' . ltrim($path, '/');
    }

    /**
     * @return array<int,array{id:int,name:string,handle:string}>
     */
    public function discoverFreeformForms(): array
    {
        return (new FreeformNextAdapter())->discoverForms();
    }

    /**
     * @return array{
     *     forms: array<int,array{id:int,name:string,handle:string,submissionCount120d:int,lastSubmittedAt:string}>,
     *     fieldsByFormId: array<string,array<int,array<string,string>>>,
     *     defaultPrefix: string
     * }
     */
    public function freeformSetupData(): array
    {
        return (new FreeformNextAdapter())->getSetupData();
    }
}
