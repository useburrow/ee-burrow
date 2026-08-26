<?php

require PATH_THIRD . 'burrow/config.php';

use Burrow\Addons\Burrow\Services\Addon;
use Burrow\Addons\Burrow\Support\Assets;

class Burrow_mcp
{
    public string $base = 'addons/settings/burrow';

    public function __construct()
    {
        ee()->lang->loadfile('burrow');
        Assets::loadCp();
    }

    public function index(): array
    {
        $state = Addon::state()->getState();
        if (empty($state['onboardingCompleted'])) {
            return $this->wizard();
        }

        return $this->dashboard();
    }

    public function dashboard(): array
    {
        $state = Addon::state()->getSiteState(Addon::currentSiteId());
        if (ee()->input->post('action')) {
            $this->handleDashboardAction((string) ee()->input->post('action'));
            ee()->functions->redirect(ee('CP/URL')->make($this->base));
        }

        $this->buildSidebar('dashboard');

        $integrations = Addon::integrations();
        $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
        $backfillState = is_array($settings['backfill'] ?? null) ? $settings['backfill'] : [];
        $operations = is_array($settings['operations'] ?? null) ? $settings['operations'] : [];
        $outboxRetentionDays = max(1, min(365, (int) ($operations['outboxRetentionDays'] ?? 30)));
        $availableSources = Addon::backfill()->availableSources($state);
        $backfillSources = array_values(array_filter(array_map('strval', (array) ($backfillState['sources'] ?? $availableSources))));
        $backfillSources = array_values(array_intersect($backfillSources, $availableSources));
        if ($backfillSources === []) {
            $backfillSources = $availableSources;
        }

        $selected = $integrations->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []), false);
        $integrationNames = [];
        foreach ($selected as $key) {
            if ($key === 'freeform') {
                $integrationNames[] = lang('burrow_freeform');
            } elseif ($key === 'cartthrob') {
                $integrationNames[] = lang('burrow_cartthrob');
            } else {
                $integrationNames[] = $key;
            }
        }

        $freeformEditUrl = ee('CP/URL')->make($this->base . '/wizard', ['step' => 'freeform'])->compile();
        $contractRows = [];
        foreach ($integrations->buildFormsContracts($state) as $contract) {
            if (empty($contract['enabled'])) {
                continue;
            }
            $providerKey = trim((string) ($contract['provider'] ?? ''));
            $mode = trim((string) ($contract['mode'] ?? 'count_only'));
            $modeLabel = $mode === 'custom_fields'
                ? lang('burrow_mode_custom_fields')
                : ($mode === 'off' ? lang('burrow_mode_off') : lang('burrow_mode_count_only'));
            $isFreeform = $providerKey === 'ee-freeform' || $providerKey === 'freeform';
            $contractRows[] = [
                'provider' => $isFreeform ? lang('burrow_freeform') : ($providerKey !== '' ? $providerKey : '—'),
                'providerKey' => $providerKey,
                'formName' => trim((string) ($contract['formName'] ?? '')),
                'externalFormId' => trim((string) ($contract['externalFormId'] ?? '')),
                'mode' => $modeLabel,
                'mappingCount' => is_array($contract['fieldMappings'] ?? null) ? count($contract['fieldMappings']) : 0,
                'editUrl' => $isFreeform ? $freeformEditUrl : '',
            ];
        }

        $contractSyncMeta = is_array($settings['contractSync'] ?? null) ? $settings['contractSync'] : [];

        return [
            'heading' => lang('burrow_nav_dashboard'),
            'body' => ee('View')->make('burrow:dashboard')->render([
                'state' => $state,
                'stats' => Addon::queue()->stats(),
                'connected' => Addon::canDispatch($state),
                'contractRows' => $contractRows,
                'contractSyncMeta' => $contractSyncMeta,
                'backfillState' => $backfillState,
                'backfillSources' => $backfillSources,
                'availableBackfillSources' => $availableSources,
                'backfillPresets' => Addon::backfill()->presetOptions(),
                'outboxRetentionDays' => $outboxRetentionDays,
                'integrationNames' => $integrationNames,
                'projectUrl' => $integrations->resolveProjectUrl($state),
                'csrf_token' => defined('CSRF_TOKEN') ? CSRF_TOKEN : '',
            ]),
            'breadcrumb' => [
                ee('CP/URL')->make($this->base)->compile() => lang('burrow_module_name'),
            ],
        ];
    }

    public function outbox(): array
    {
        $state = Addon::state()->getSiteState(Addon::currentSiteId());
        $statusFilter = trim((string) (ee()->input->get_post('status') ?: 'all'));
        if (!in_array($statusFilter, ['all', 'pending', 'retrying', 'sent', 'failed'], true)) {
            $statusFilter = 'all';
        }

        if (ee()->input->post('action')) {
            $this->handleOutboxAction((string) ee()->input->post('action'));
            ee()->functions->redirect(ee('CP/URL')->make($this->base . '/outbox', ['status' => $statusFilter]));
        }

        $this->buildSidebar('outbox');
        $limit = 100;

        return [
            'heading' => lang('burrow_nav_outbox'),
            'body' => ee('View')->make('burrow:outbox')->render([
                'rows' => Addon::queue()->listRows($statusFilter === 'all' ? null : $statusFilter, $limit, 0),
                'total' => Addon::queue()->countRows($statusFilter === 'all' ? null : $statusFilter),
                'stats' => Addon::queue()->stats(),
                'statusFilter' => $statusFilter,
                'connected' => Addon::canDispatch($state),
                'csrf_token' => defined('CSRF_TOKEN') ? CSRF_TOKEN : '',
            ]),
            'breadcrumb' => [
                ee('CP/URL')->make($this->base)->compile() => lang('burrow_module_name'),
                ee('CP/URL')->make($this->base . '/outbox')->compile() => lang('burrow_nav_outbox'),
            ],
        ];
    }

    public function wizard(): array
    {
        $integrations = Addon::integrations();
        $state = Addon::state()->getState();
        $selected = $integrations->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []));
        $allowedSteps = $integrations->wizardStepOrder($selected);
        $furthestStep = (string) ($state['onboardingStep'] ?? 'connection');
        if (!in_array($furthestStep, $allowedSteps, true)) {
            $furthestStep = 'connection';
        }
        $furthestIndex = array_search($furthestStep, $allowedSteps, true);
        if ($furthestIndex === false) {
            $furthestIndex = 0;
            $furthestStep = 'connection';
        }

        $requestedStep = (string) (ee()->input->get('step') ?: $furthestStep);
        $step = $furthestStep;
        if (in_array($requestedStep, $allowedSteps, true)) {
            $requestedIndex = array_search($requestedStep, $allowedSteps, true);
            if ($requestedIndex !== false && $requestedIndex <= $furthestIndex) {
                $step = $requestedStep;
            }
        }

        // Accept POST even if REQUEST_METHOD is atypical (some proxies).
        $isPost = (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) === 'POST')
            || ee()->input->post('burrow_wizard_posted') === '1'
            || ee()->input->post('wizard_step') !== false;

        if ($isPost && ee()->input->post('wizard_step') !== false) {
            $postedStep = trim((string) (ee()->input->post('wizard_step') ?: ($_POST['wizard_step'] ?? '')));
            $knownSteps = ['connection', 'project', 'integrations', 'freeform', 'cartthrob', 'review', 'finish'];
            if ($postedStep !== '' && in_array($postedStep, $knownSteps, true)) {
                $step = $postedStep;
            }

            $step = $this->handleWizardPost($step, $state);
            ee()->functions->redirect(ee('CP/URL')->make($this->base . '/wizard', ['step' => $step]));
        }

        // Site-scoped view state so linked project / org / client prefill correctly.
        $viewState = Addon::state()->getSiteState(Addon::currentSiteId());
        $selected = $integrations->normalizeSelectedIntegrations((array) ($viewState['selectedIntegrations'] ?? $selected));
        $steps = $integrations->buildWizardSteps($selected);
        // Recompute reachability against the saved selection (adds Freeform/CartThrob chips).
        $allowedSteps = $integrations->wizardStepOrder($selected);
        $furthestIndex = array_search($furthestStep, $allowedSteps, true);
        if ($furthestIndex === false) {
            $furthestIndex = 0;
        }
        $discoverProjects = [];
        if ($step === 'project' && Addon::apiKey($viewState) !== '') {
            $discover = Addon::api()->discover(
                Addon::baseUrl($viewState),
                Addon::apiKey($viewState),
                $integrations->buildCapabilities($viewState),
                Addon::siteUrl()
            );
            $discoverProjects = $discover['projects'] ?? [];
        }

        $this->buildSidebar('setup');

        $stepIndex = array_search($step, $allowedSteps, true);
        if ($stepIndex === false) {
            $stepIndex = 0;
        }
        $prevStep = $integrations->previousWizardStep($step, $selected);
        $nextStep = $integrations->nextWizardStep($step, $selected);
        // Already past this step: Continue navigates without re-submitting.
        $canSkipSubmit = $stepIndex < $furthestIndex && $step !== 'finish' && $step !== 'integrations';

        return [
            'heading' => lang('burrow_nav_setup'),
            'body' => ee('View')->make('burrow:wizard')->render([
                'step' => $step,
                'steps' => $steps,
                'furthestStep' => $furthestStep,
                'furthestIndex' => $furthestIndex,
                'prevStep' => $prevStep,
                'nextStep' => $nextStep,
                'canSkipSubmit' => $canSkipSubmit,
                'state' => $viewState,
                'discoverProjects' => $discoverProjects,
                'freeformForms' => $integrations->discoverFreeformForms(),
                'freeformSetupData' => $step === 'freeform' ? $integrations->freeformSetupData() : ['forms' => [], 'fieldsByFormId' => [], 'defaultPrefix' => 'EFF'],
                'freeformInstalled' => $integrations->isFreeformInstalled(),
                'cartthrobInstalled' => $integrations->isCartthrobInstalled(),
                'cartthrobOrderStatuses' => $step === 'cartthrob' ? $integrations->discoverCartthrobOrderStatuses() : [],
                'reviewData' => $step === 'review' ? $integrations->buildReviewData($viewState) : null,
                'finishData' => $step === 'finish' ? $integrations->buildFinishData($viewState) : null,
                'siteUrl' => Addon::siteUrl(),
                'csrf_token' => defined('CSRF_TOKEN') ? CSRF_TOKEN : '',
            ]),
            'breadcrumb' => [
                ee('CP/URL')->make($this->base)->compile() => lang('burrow_module_name'),
                ee('CP/URL')->make($this->base . '/wizard')->compile() => lang('burrow_nav_setup'),
            ],
        ];
    }

    private function buildSidebar(string $active): void
    {
        $sidebar = ee('CP/Sidebar')->make();
        $header = $sidebar->addHeader(lang('burrow_module_name'));
        $list = $header->addBasicList();

        $dashboardItem = $list->addItem(
            lang('burrow_nav_dashboard'),
            ee('CP/URL')->make($this->base)
        );
        if ($active === 'dashboard') {
            $dashboardItem->isActive();
        }

        $outboxItem = $list->addItem(
            lang('burrow_nav_outbox'),
            ee('CP/URL')->make($this->base . '/outbox')
        );
        if ($active === 'outbox') {
            $outboxItem->isActive();
        }

        $setupItem = $list->addItem(
            lang('burrow_nav_setup'),
            ee('CP/URL')->make($this->base . '/wizard')
        );
        if ($active === 'setup') {
            $setupItem->isActive();
        }

        $sidebar->addHeader(lang('burrow_docs'), BURROW_DOCS_URL);
    }

    private function handleDashboardAction(string $action): void
    {
        $state = Addon::state()->getSiteState(Addon::currentSiteId());
        $ok = true;
        $message = lang('burrow_action_success');

        try {
            switch ($action) {
                case 'retry_failed':
                    Addon::queue()->retryAllFailed();
                    break;
                case 'refresh_snapshot':
                    $ensure = Addon::integrations()->ensureSourceIds($state);
                    if (empty($ensure['ok'])) {
                        $ok = false;
                        $message = (string) ($ensure['error'] ?? lang('burrow_action_failed'));
                        break;
                    }
                    $result = Addon::snapshot()->publishSnapshot($ensure['runtimeState']);
                    $ok = !empty($result['ok']);
                    $message = $ok ? lang('burrow_action_success') : (string) ($result['error'] ?? lang('burrow_action_failed'));
                    break;
                case 'start_backfill':
                    $preset = trim((string) ee()->input->post('backfillWindowPreset')) ?: 'last_730_days';
                    $sources = ee()->input->post('backfillSources');
                    if (!is_array($sources)) {
                        $sources = [];
                    }
                    $result = Addon::backfill()->startBackfill($preset, $sources);
                    $ok = !empty($result['ok']);
                    if ($ok) {
                        $message = trim((string) ($result['message'] ?? ''));
                        if ($message === '') {
                            $message = sprintf(
                                'Backfill finished: accepted %d, requested %d, skipped %d, rejected %d.',
                                (int) ($result['accepted'] ?? 0),
                                (int) ($result['requested'] ?? 0),
                                (int) ($result['skippedDuplicates'] ?? 0),
                                (int) ($result['rejected'] ?? 0)
                            );
                        }
                        if (!empty($result['error'])) {
                            $message .= ' ' . $result['error'];
                        }
                    } else {
                        $message = (string) ($result['error'] ?? lang('burrow_action_failed'));
                    }
                    break;
                case 'sync_contracts':
                    $result = Addon::integrations()->syncContracts($state);
                    $ok = !empty($result['ok']);
                    $message = $ok ? lang('burrow_action_success') : (string) ($result['error'] ?? lang('burrow_action_failed'));
                    break;
                case 'save_operations':
                    $settings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
                    $operations = is_array($settings['operations'] ?? null) ? $settings['operations'] : [];
                    $storedRetention = max(1, min(365, (int) ($operations['outboxRetentionDays'] ?? 30)));
                    $requested = max(0, min(365, (int) ee()->input->post('outboxRetentionDays')));

                    if ($requested === 0) {
                        $operations['outboxRetentionDays'] = $storedRetention;
                        $settings['operations'] = $operations;
                        Addon::state()->saveSiteState(Addon::currentSiteId(), [
                            'integrationSettings' => $settings,
                        ]);
                        $deleted = Addon::queue()->cleanupSentAndFailed(0);
                        $message = sprintf(lang('burrow_outbox_purged'), $deleted, $storedRetention);
                        break;
                    }

                    $operations['outboxRetentionDays'] = $requested;
                    $settings['operations'] = $operations;
                    Addon::state()->saveSiteState(Addon::currentSiteId(), [
                        'integrationSettings' => $settings,
                    ]);
                    Addon::queue()->cleanupSentAndFailed($requested);
                    $message = sprintf(lang('burrow_outbox_retention_saved'), $requested);
                    break;
                default:
                    $ok = false;
                    $message = lang('burrow_action_failed');
                    break;
            }
        } catch (\Throwable $e) {
            $ok = false;
            $message = $e->getMessage();
        }

        $alert = ee('CP/Alert')->makeInline('shared-form')->withTitle($message)->addToBody('');
        if ($ok) {
            $alert->asSuccess()->defer();
        } else {
            $alert->asIssue()->defer();
        }
    }

    private function handleOutboxAction(string $action): void
    {
        $ok = true;
        $message = lang('burrow_action_success');

        try {
            switch ($action) {
                case 'retry_failed':
                    $count = Addon::queue()->retryAllFailed();
                    $message = sprintf(lang('burrow_retry_all_failed_done'), $count);
                    break;
                case 'retry_one':
                    $id = trim((string) ee()->input->post('outbox_id'));
                    $ok = Addon::queue()->retryNow($id);
                    $message = $ok ? lang('burrow_retry_queued') : lang('burrow_action_failed');
                    break;
                case 'delete_one':
                    $id = trim((string) ee()->input->post('outbox_id'));
                    $ok = Addon::queue()->deleteRow($id);
                    $message = $ok ? lang('burrow_outbox_deleted') : lang('burrow_action_failed');
                    break;
                default:
                    $ok = false;
                    $message = lang('burrow_action_failed');
                    break;
            }
        } catch (\Throwable $e) {
            $ok = false;
            $message = $e->getMessage();
        }

        $alert = ee('CP/Alert')->makeInline('shared-form')->withTitle($message)->addToBody('');
        if ($ok) {
            $alert->asSuccess()->defer();
        } else {
            $alert->asIssue()->defer();
        }
    }

    /**
     * @param array<string,mixed> $state
     */
    private function handleWizardPost(string $step, array $state): string
    {
        $integrations = Addon::integrations();
        $selected = $integrations->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []));

        if (ee()->input->post('wizard_nav') === 'back') {
            $prev = $integrations->previousWizardStep($step, $selected);

            // Back only changes the view; do not regress furthest progress.
            return $prev ?? $step;
        }

        if (ee()->input->post('wizard_nav') === 'skip') {
            $allowedSteps = $integrations->wizardStepOrder($selected);
            $furthestStep = (string) ($state['onboardingStep'] ?? 'connection');
            $furthestIndex = array_search($furthestStep, $allowedSteps, true);
            $stepIndex = array_search($step, $allowedSteps, true);
            if ($furthestIndex !== false && $stepIndex !== false && $stepIndex < $furthestIndex) {
                return $integrations->nextWizardStep($step, $selected);
            }
        }

        switch ($step) {
            case 'connection':
                $state['connectionBaseUrl'] = trim((string) ee()->input->post('connectionBaseUrl')) ?: BURROW_DEFAULT_BASE_URL;
                $apiKey = trim((string) ee()->input->post('connectionApiKey'));
                if ($apiKey !== '') {
                    $state['connectionApiKey'] = $apiKey;
                }
                $state['onboardingStep'] = 'project';
                Addon::state()->saveState($state);
                ee('CP/Alert')->makeInline('shared-form')
                    ->asSuccess()
                    ->withTitle(lang('burrow_action_success'))
                    ->defer();

                return 'project';

            case 'project':
                $selection = [
                    'organizationId' => (string) ee()->input->post('organizationId'),
                    'clientId' => (string) ee()->input->post('clientId'),
                    'projectId' => (string) ee()->input->post('projectId'),
                ];
                $capabilities = $integrations->buildCapabilities($state);
                $link = Addon::api()->link(
                    Addon::baseUrl($state),
                    Addon::apiKey($state),
                    $selection,
                    $capabilities,
                    $state,
                    Addon::siteUrl()
                );
                if ($link['ok']) {
                    $siteState = Addon::api()->applyLinkResult(Addon::state()->getSiteState(Addon::currentSiteId()), $link);
                    // Persist link + advance step in one write so a follow-up
                    // saveState() cannot overwrite siteStates with a stale snapshot.
                    Addon::state()->saveSiteState(Addon::currentSiteId(), $siteState, [
                        'onboardingStep' => 'integrations',
                    ]);
                    ee('CP/Alert')->makeInline('shared-form')
                        ->asSuccess()
                        ->withTitle(lang('burrow_action_success'))
                        ->defer();

                    return 'integrations';
                }
                ee('CP/Alert')->makeInline('shared-form')
                    ->asIssue()
                    ->withTitle(lang('burrow_action_failed'))
                    ->addToBody($link['error'])
                    ->defer();

                return 'project';

            case 'integrations':
                $selected = $integrations->readPostedIntegrations();
                if ($selected === []) {
                    ee('CP/Alert')->makeInline('shared-form')
                        ->asIssue()
                        ->withTitle(lang('burrow_select_at_least_one_integration'))
                        ->defer();

                    return 'integrations';
                }

                $existingSettings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
                $state['selectedIntegrations'] = $selected;
                $state['integrationSettings'] = array_intersect_key($existingSettings, array_flip($selected));
                $state['capabilities'] = $integrations->buildCapabilities($state);
                // Craft-parity: land on the first selected provider step (Freeform, then CartThrob).
                $nextStep = $integrations->nextWizardStep('integrations', $selected);
                $state['onboardingStep'] = $nextStep;
                Addon::state()->saveState($state);

                return $nextStep;

            case 'freeform':
                $adapter = new \Burrow\Addons\Burrow\Integrations\Forms\FreeformNextAdapter();
                $prefix = (string) (ee()->input->post('freeformPrefix') ?: $adapter->getDefaultPrefix());
                $postedFreeform = ee()->input->post('freeform');
                if (!is_array($postedFreeform)) {
                    $postedFreeform = is_array($_POST['freeform'] ?? null) ? $_POST['freeform'] : [];
                }
                try {
                    $normalized = $adapter->normalizeSettingsFromRequest(
                        ['freeform' => $postedFreeform],
                        $prefix
                    );
                } catch (\InvalidArgumentException $e) {
                    ee('CP/Alert')->makeInline('shared-form')
                        ->asIssue()
                        ->withTitle($e->getMessage())
                        ->defer();

                    return 'freeform';
                }
                $integrationSettings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
                $integrationSettings['freeform'] = $normalized;
                $state['integrationSettings'] = $integrationSettings;
                $selected = $integrations->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []));
                $nextStep = $integrations->nextWizardStep('freeform', $selected);
                $state['onboardingStep'] = $nextStep;
                Addon::state()->saveState($state);

                return $nextStep;

            case 'cartthrob':
                $integrationSettings = is_array($state['integrationSettings'] ?? null) ? $state['integrationSettings'] : [];
                $integrationSettings['cartthrob'] = $integrations->normalizeCartthrobSettingsFromRequest(
                    is_array($_POST) ? $_POST : []
                );
                $state['integrationSettings'] = $integrationSettings;
                $state['capabilities'] = $integrations->buildCapabilities($state);
                $selected = $integrations->normalizeSelectedIntegrations((array) ($state['selectedIntegrations'] ?? []));
                $nextStep = $integrations->nextWizardStep('cartthrob', $selected);
                $state['onboardingStep'] = $nextStep;
                Addon::state()->saveState($state);

                return $nextStep;

            case 'review':
                $syncResult = $integrations->syncContracts(Addon::state()->getSiteState(Addon::currentSiteId()));
                if (empty($syncResult['ok'])) {
                    ee('CP/Alert')->makeInline('shared-form')
                        ->asIssue()
                        ->withTitle(lang('burrow_sync_failed'))
                        ->addToBody((string) ($syncResult['error'] ?? lang('burrow_action_failed')))
                        ->defer();

                    return 'review';
                }

                $successParts = [];
                if (!empty($syncResult['contractsSynced'])) {
                    $successParts[] = sprintf(
                        lang('burrow_sync_contracts_ok'),
                        (int) ($syncResult['contractsCount'] ?? 0)
                    );
                } else {
                    $successParts[] = lang('burrow_sync_no_contracts');
                }
                if (!empty($syncResult['snapshotSynced'])) {
                    $successParts[] = lang('burrow_sync_snapshot_ok');
                } elseif (!empty($syncResult['error'])) {
                    $successParts[] = lang('burrow_sync_snapshot_warn') . ' ' . $syncResult['error'];
                }

                ee('CP/Alert')->makeInline('shared-form')
                    ->asSuccess()
                    ->withTitle(lang('burrow_sync_ok'))
                    ->addToBody(implode(' ', $successParts))
                    ->defer();

                Addon::state()->patchInstallState(['onboardingStep' => 'finish']);

                return 'finish';

            case 'finish':
                $nav = trim((string) ee()->input->post('wizard_nav'));
                if ($nav === 'start_backfill') {
                    $preset = trim((string) ee()->input->post('backfillWindowPreset')) ?: 'last_730_days';
                    $sources = ee()->input->post('backfillSources');
                    if (!is_array($sources)) {
                        $sources = [];
                    }
                    $result = Addon::backfill()->startBackfill($preset, $sources);
                    if (empty($result['ok'])) {
                        ee('CP/Alert')->makeInline('shared-form')
                            ->asIssue()
                            ->withTitle(lang('burrow_backfill_failed'))
                            ->addToBody((string) ($result['error'] ?? lang('burrow_action_failed')))
                            ->defer();

                        return 'finish';
                    }

                    Addon::state()->patchInstallState([
                        'onboardingCompleted' => true,
                        'onboardingStep' => 'finish',
                    ]);
                    $body = trim((string) ($result['message'] ?? lang('burrow_backfill_started')));
                    ee('CP/Alert')->makeInline('shared-form')
                        ->asSuccess()
                        ->withTitle(lang('burrow_onboarding_complete'))
                        ->addToBody($body)
                        ->defer();
                    ee()->functions->redirect(ee('CP/URL')->make($this->base));

                    return 'finish';
                }

                Addon::state()->patchInstallState([
                    'onboardingCompleted' => true,
                    'onboardingStep' => 'finish',
                ]);
                ee('CP/Alert')->makeInline('shared-form')
                    ->asSuccess()
                    ->withTitle(lang('burrow_onboarding_complete'))
                    ->defer();
                ee()->functions->redirect(ee('CP/URL')->make($this->base));

                return 'finish';
        }

        return $step;
    }
}
