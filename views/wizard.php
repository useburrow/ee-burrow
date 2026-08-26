<?php
$stepKeys = array_keys($steps);
$activeIndex = array_search($step, $stepKeys, true);
if ($activeIndex === false) {
    $activeIndex = 0;
}
$furthestIndex = isset($furthestIndex) ? (int) $furthestIndex : $activeIndex;
$canSkipSubmit = !empty($canSkipSubmit);
$prevStep = $prevStep ?? null;
$nextStep = $nextStep ?? null;
$wizardUrl = static function (string $stepKey): string {
    return ee('CP/URL')->make('addons/settings/burrow/wizard', ['step' => $stepKey])->compile();
};

$stepTitle = lang('burrow_step_' . $step . '_title');
$stepIntro = lang('burrow_step_' . $step . '_intro');
if ($stepTitle === 'burrow_step_' . $step . '_title') {
    $stepTitle = (string) ($steps[$step] ?? $step);
}
if ($stepIntro === 'burrow_step_' . $step . '_intro') {
    $stepIntro = '';
}

$nextTitle = '';
if (!empty($nextStep)) {
    $nextTitle = lang('burrow_step_' . $nextStep . '_title');
    if ($nextTitle === 'burrow_step_' . $nextStep . '_title') {
        $nextTitle = (string) ($steps[$nextStep] ?? $nextStep);
    }
}

if ($step === 'finish') {
    $continueLabel = lang('burrow_finish_setup');
} elseif (!$canSkipSubmit && $step === 'connection') {
    $continueLabel = lang('burrow_connect_discover');
} elseif (!$canSkipSubmit && $step === 'project') {
    $continueLabel = lang('burrow_link_project');
} elseif (!$canSkipSubmit && $step === 'integrations') {
    $continueLabel = lang('burrow_save_integrations');
} elseif (!$canSkipSubmit && $step === 'freeform') {
    $continueLabel = lang('burrow_save_forms_continue');
} elseif (!$canSkipSubmit && $step === 'review') {
    $continueLabel = lang('burrow_sync_contracts');
} elseif ($nextTitle !== '') {
    $continueLabel = sprintf(lang('burrow_continue_to'), $nextTitle);
} else {
    $continueLabel = lang('burrow_continue');
}
?>
<div class="burrow-cp">
    <div class="app-notice-wrap"><?= ee('CP/Alert')->getAllInlines() ?></div>
    <section class="burrow-cp__hero">
        <div>
            <h1><?= htmlspecialchars(lang('burrow_nav_setup'), ENT_QUOTES, 'UTF-8') ?></h1>
            <p><?= htmlspecialchars($stepTitle, ENT_QUOTES, 'UTF-8') ?></p>
        </div>
    </section>

    <section class="burrow-cp__panel">
        <ol class="burrow-wizard__steps">
            <?php foreach ($steps as $key => $label): ?>
                <?php
                $index = array_search($key, $stepKeys, true);
                $class = 'burrow-wizard__step';
                $isReachable = $index !== false && $index <= $furthestIndex;
                $isDone = $index !== false && $index < $furthestIndex;
                $isActive = $key === $step;
                if ($isActive) {
                    $class .= ' is-active';
                } elseif ($isDone) {
                    $class .= ' is-done';
                } elseif (!$isReachable) {
                    $class .= ' is-locked';
                }
                $stepUrl = $wizardUrl((string) $key);
                ?>
                <li class="<?= $class ?>">
                    <?php if ($isReachable && !$isActive): ?>
                        <a href="<?= htmlspecialchars($stepUrl, ENT_QUOTES, 'UTF-8') ?>"><?= htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') ?></a>
                    <?php else: ?>
                        <?= htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') ?>
                    <?php endif; ?>
                </li>
            <?php endforeach; ?>
        </ol>

        <div class="burrow-wizard__intro">
            <h2><?= htmlspecialchars($stepTitle, ENT_QUOTES, 'UTF-8') ?></h2>
            <?php if ($stepIntro !== '' && $step !== 'finish'): ?>
                <p class="burrow-wizard__lede"><?= htmlspecialchars($stepIntro, ENT_QUOTES, 'UTF-8') ?></p>
            <?php endif; ?>
        </div>

        <?php if ($step === 'finish'): ?>
            <?php
            $finish = is_array($finishData ?? null) ? $finishData : [];
            $summaryRows = is_array($finish['integrationSummaryRows'] ?? null) ? $finish['integrationSummaryRows'] : [];
            $contractRows = is_array($finish['contractRows'] ?? null) ? $finish['contractRows'] : [];
            $syncMeta = is_array($finish['contractSyncMeta'] ?? null) ? $finish['contractSyncMeta'] : [];
            $availableSources = is_array($finish['availableBackfillSources'] ?? null) ? $finish['availableBackfillSources'] : [];
            $backfillPresets = is_array($finish['backfillPresets'] ?? null) ? $finish['backfillPresets'] : [];
            $backfillSources = is_array($finish['backfillSources'] ?? null) ? $finish['backfillSources'] : $availableSources;
            $backfillState = is_array($finish['backfillState'] ?? null) ? $finish['backfillState'] : [];
            $backfillStatus = (string) ($finish['backfillStatus'] ?? '');
            $selectedPreset = (string) ($backfillState['windowPreset'] ?? 'last_730_days');
            $hasFormsBackfill = in_array('forms', $availableSources, true);
            $hasEcommerceBackfill = in_array('ecommerce', $availableSources, true);
            $wizardPostUrl = ee('CP/URL')->make('addons/settings/burrow/wizard', ['step' => 'finish'])->compile();
            ?>
            <div class="burrow-finish">
                <table class="burrow-finish-summary">
                    <tbody>
                    <tr>
                        <th><?= htmlspecialchars(lang('burrow_connected_project'), ENT_QUOTES, 'UTF-8') ?></th>
                        <td>
                            <code><?= htmlspecialchars((string) ($finish['projectId'] ?? '') ?: '—', ENT_QUOTES, 'UTF-8') ?></code>
                            <?php if (!empty($finish['projectUrl'])): ?>
                                &nbsp;<a href="<?= htmlspecialchars((string) $finish['projectUrl'], ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener noreferrer"><?= htmlspecialchars(lang('burrow_view_in_burrow'), ENT_QUOTES, 'UTF-8') ?></a>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?= htmlspecialchars(lang('burrow_base_url'), ENT_QUOTES, 'UTF-8') ?></th>
                        <td><code><?= htmlspecialchars((string) ($finish['baseUrl'] ?? '') ?: (string) ($finish['siteUrl'] ?? $siteUrl ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
                    </tr>
                    <tr>
                        <th><?= htmlspecialchars(lang('burrow_integrations'), ENT_QUOTES, 'UTF-8') ?></th>
                        <td>
                            <?php if ($summaryRows === []): ?>
                                <span class="burrow-muted"><?= htmlspecialchars(lang('burrow_none_selected'), ENT_QUOTES, 'UTF-8') ?></span>
                            <?php else: ?>
                                <?php foreach ($summaryRows as $row): ?>
                                    <span class="burrow-setup-icon">
                                        <span class="burrow-icon-dot"><?= htmlspecialchars(strtoupper(substr((string) ($row['label'] ?? '?'), 0, 1)), ENT_QUOTES, 'UTF-8') ?></span>
                                        <strong><?= htmlspecialchars((string) ($row['label'] ?? ''), ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if (!empty($row['detail'])): ?>
                                            <span class="burrow-muted"><?= htmlspecialchars((string) $row['detail'], ENT_QUOTES, 'UTF-8') ?></span>
                                        <?php endif; ?>
                                    </span>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                    </tr>
                    <tr>
                        <th><?= htmlspecialchars(lang('burrow_contracts_synced'), ENT_QUOTES, 'UTF-8') ?></th>
                        <td><?= htmlspecialchars((string) ($syncMeta['syncedAt'] ?? '') ?: lang('burrow_not_yet_synced'), ENT_QUOTES, 'UTF-8') ?></td>
                    </tr>
                    </tbody>
                </table>

                <?php if (!empty($finish['hasFormsIntegration'])): ?>
                    <h3 class="burrow-finish-heading"><?= htmlspecialchars(lang('burrow_active_contracts'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <div class="burrow-table-wrap">
                        <table class="burrow-review-table">
                            <thead>
                            <tr>
                                <th><?= htmlspecialchars(lang('burrow_provider'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_form_col'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_form_id'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_mode'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_mapped_fields'), ENT_QUOTES, 'UTF-8') ?></th>
                            </tr>
                            </thead>
                            <tbody>
                            <?php if ($contractRows === []): ?>
                                <tr><td colspan="5"><?= htmlspecialchars(lang('burrow_no_active_contracts'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: ?>
                                <?php foreach ($contractRows as $row): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($row['provider'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($row['formName'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><code><?= htmlspecialchars((string) ($row['externalFormId'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
                                        <td><?= htmlspecialchars((string) ($row['mode'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= (int) ($row['mappingCount'] ?? 0) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

                <?php if (!empty($finish['hasEcommerceIntegration'])): ?>
                    <h3 class="burrow-finish-heading"><?= htmlspecialchars(lang('burrow_cartthrob'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <?php if (!empty($finish['ecommerceTracking'])): ?>
                        <p><?= htmlspecialchars(lang('burrow_cartthrob_tracking_on'), ENT_QUOTES, 'UTF-8') ?></p>
                    <?php else: ?>
                        <p class="burrow-muted"><?= htmlspecialchars(lang('burrow_cartthrob_tracking_off'), ENT_QUOTES, 'UTF-8') ?></p>
                    <?php endif; ?>
                <?php endif; ?>

                <div class="burrow-finish-backfill">
                    <h3 class="burrow-finish-heading"><?= htmlspecialchars(lang('burrow_import_historical_data'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <?php
                    if ($hasFormsBackfill && $hasEcommerceBackfill) {
                        $backfillIntro = lang('burrow_backfill_intro_both');
                    } elseif ($hasFormsBackfill) {
                        $backfillIntro = lang('burrow_backfill_intro_forms');
                    } elseif ($hasEcommerceBackfill) {
                        $backfillIntro = lang('burrow_backfill_intro_ecommerce');
                    } else {
                        $backfillIntro = lang('burrow_backfill_intro_none');
                    }
                    ?>
                    <p class="burrow-muted burrow-finish-backfill-intro"><?= htmlspecialchars($backfillIntro, ENT_QUOTES, 'UTF-8') ?></p>

                    <?php if ($backfillStatus === 'queued' || $backfillStatus === 'running'): ?>
                        <p class="burrow-muted"><?= htmlspecialchars(sprintf(lang('burrow_backfill_already_running'), $backfillStatus), ENT_QUOTES, 'UTF-8') ?></p>
                        <div class="burrow-finish-actions">
                            <a class="button button--primary" href="<?= htmlspecialchars(ee('CP/URL')->make('addons/settings/burrow')->compile(), ENT_QUOTES, 'UTF-8') ?>">
                                <?= htmlspecialchars(lang('burrow_go_to_dashboard'), ENT_QUOTES, 'UTF-8') ?>
                            </a>
                            <form method="post" action="<?= htmlspecialchars($wizardPostUrl, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : '')), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="wizard_step" value="finish">
                                <input type="hidden" name="burrow_wizard_posted" value="1">
                                <button class="button button--secondary" type="submit" name="wizard_nav" value="continue">
                                    <?= htmlspecialchars(lang('burrow_finish_setup'), ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
                        </div>
                    <?php elseif ($availableSources === []): ?>
                        <p class="burrow-muted"><?= htmlspecialchars(lang('burrow_backfill_no_sources'), ENT_QUOTES, 'UTF-8') ?></p>
                        <div class="burrow-finish-actions">
                            <form method="post" action="<?= htmlspecialchars($wizardPostUrl, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : '')), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="wizard_step" value="finish">
                                <input type="hidden" name="burrow_wizard_posted" value="1">
                                <button class="button button--primary" type="submit" name="wizard_nav" value="continue">
                                    <?= htmlspecialchars(lang('burrow_finish_setup'), ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
                        </div>
                    <?php else: ?>
                        <form method="post" action="<?= htmlspecialchars($wizardPostUrl, ENT_QUOTES, 'UTF-8') ?>" class="burrow-finish-backfill-form" id="burrow-finish-start-backfill">
                            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : '')), ENT_QUOTES, 'UTF-8') ?>">
                            <input type="hidden" name="wizard_step" value="finish">
                            <input type="hidden" name="burrow_wizard_posted" value="1">
                            <input type="hidden" name="fromSetup" value="1">
                            <div class="burrow-finish-backfill-controls">
                                <div class="select">
                                    <select name="backfillWindowPreset" aria-label="<?= htmlspecialchars(lang('burrow_backfill_window'), ENT_QUOTES, 'UTF-8') ?>">
                                        <?php foreach ($backfillPresets as $preset => $label): ?>
                                            <option value="<?= htmlspecialchars((string) $preset, ENT_QUOTES, 'UTF-8') ?>"<?= $preset === $selectedPreset ? ' selected' : '' ?>>
                                                <?= htmlspecialchars((string) $label, ENT_QUOTES, 'UTF-8') ?>
                                            </option>
                                        <?php endforeach; ?>
                                    </select>
                                </div>
                                <span><?= htmlspecialchars(lang('burrow_backfill_sources'), ENT_QUOTES, 'UTF-8') ?></span>
                                <?php foreach ($availableSources as $source): ?>
                                    <label>
                                        <input type="checkbox" name="backfillSources[]" value="<?= htmlspecialchars((string) $source, ENT_QUOTES, 'UTF-8') ?>"<?= in_array($source, $backfillSources, true) ? ' checked' : '' ?>>
                                        <?= htmlspecialchars($source === 'ecommerce' ? lang('burrow_backfill_source_ecommerce') : lang('burrow_backfill_source_forms'), ENT_QUOTES, 'UTF-8') ?>
                                    </label>
                                <?php endforeach; ?>
                            </div>
                        </form>
                        <div class="burrow-finish-actions">
                            <button type="submit" class="button button--primary" form="burrow-finish-start-backfill" name="wizard_nav" value="start_backfill">
                                <?= htmlspecialchars(lang('burrow_start_backfill'), ENT_QUOTES, 'UTF-8') ?>
                            </button>
                            <form method="post" action="<?= htmlspecialchars($wizardPostUrl, ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : '')), ENT_QUOTES, 'UTF-8') ?>">
                                <input type="hidden" name="wizard_step" value="finish">
                                <input type="hidden" name="burrow_wizard_posted" value="1">
                                <button class="button button--secondary" type="submit" name="wizard_nav" value="continue">
                                    <?= htmlspecialchars(lang('burrow_finish_without_backfill'), ENT_QUOTES, 'UTF-8') ?>
                                </button>
                            </form>
                        </div>
                    <?php endif; ?>
                </div>
            </div>

            <div class="form-btns burrow-wizard__actions">
                <?php if (!empty($prevStep)): ?>
                    <a class="button button--secondary" href="<?= htmlspecialchars($wizardUrl((string) $prevStep), ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars(lang('burrow_back'), ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endif; ?>
            </div>
        <?php else: ?>
        <form method="post" class="burrow-wizard-form<?= $step === 'freeform' ? ' burrow-form-config-form' : '' ?>" action="<?= ee('CP/URL')->make('addons/settings/burrow/wizard', ['step' => $step]) ?>"<?= $step === 'project' ? ' data-burrow-project-form' : '' ?><?= $canSkipSubmit ? ' data-burrow-skip-form' : '' ?><?= $step === 'integrations' ? ' data-burrow-integrations-form' : '' ?><?= $step === 'freeform' ? ' data-burrow-form-config data-adapter-id="freeform" data-require-site="0"' : '' ?>>
            <input type="hidden" name="csrf_token" value="<?= htmlspecialchars((string) ($csrf_token ?? (defined('CSRF_TOKEN') ? CSRF_TOKEN : '')), ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="wizard_step" value="<?= htmlspecialchars((string) $step, ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="burrow_wizard_posted" value="1">

            <?php if ($step === 'connection'): ?>
                <?php
                $savedBaseUrl = trim((string) ($state['connectionBaseUrl'] ?? ''));
                if ($savedBaseUrl === '') {
                    $savedBaseUrl = BURROW_DEFAULT_BASE_URL;
                }
                $savedApiKey = (string) ($state['connectionApiKey'] ?? '');
                ?>
                <div class="burrow-field">
                    <label for="burrow-base-url"><?= htmlspecialchars(lang('burrow_base_url'), ENT_QUOTES, 'UTF-8') ?></label>
                    <span class="desc"><?= htmlspecialchars(lang('burrow_base_url_desc'), ENT_QUOTES, 'UTF-8') ?></span>
                    <input id="burrow-base-url" type="text" name="connectionBaseUrl" value="<?= htmlspecialchars($savedBaseUrl, ENT_QUOTES, 'UTF-8') ?>">
                </div>
                <fieldset class="burrow-field burrow-field--password">
                    <div class="field-instruct">
                        <label for="burrow-api-key"><?= htmlspecialchars(lang('burrow_api_key'), ENT_QUOTES, 'UTF-8') ?></label>
                        <em><?= htmlspecialchars(lang('burrow_api_key_desc'), ENT_QUOTES, 'UTF-8') ?></em>
                    </div>
                    <div class="field-control">
                        <input
                            id="burrow-api-key"
                            type="password"
                            name="connectionApiKey"
                            value="<?= htmlspecialchars($savedApiKey, ENT_QUOTES, 'UTF-8') ?>"
                            placeholder="<?= htmlspecialchars(lang('burrow_api_key_placeholder'), ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="off"
                        >
                    </div>
                </fieldset>

            <?php elseif ($step === 'project'): ?>
                <?php
                $linkedProjectId = trim((string) ($state['projectId'] ?? ''));
                if ($linkedProjectId === '' && is_array($state['ingestionKey'] ?? null)) {
                    $linkedProjectId = trim((string) ($state['ingestionKey']['projectId'] ?? ''));
                }
                ?>
                <input type="hidden" name="organizationId" value="<?= htmlspecialchars((string) ($state['organizationId'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <input type="hidden" name="clientId" value="<?= htmlspecialchars((string) ($state['clientId'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                <?php if (empty($discoverProjects)): ?>
                    <p class="burrow-cp__empty"><?= htmlspecialchars(lang('burrow_no_projects'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <div class="burrow-project-list">
                        <?php foreach ($discoverProjects as $project): ?>
                            <?php
                            $projectId = trim((string) ($project['projectId'] ?? ''));
                            $projectName = (string) ($project['projectName'] ?? lang('burrow_project'));
                            $clientName = trim((string) ($project['clientName'] ?? ''));
                            if ($clientName === '') {
                                $clientName = trim((string) ($project['clientId'] ?? ''));
                            }
                            $isSelected = $linkedProjectId !== '' && hash_equals($linkedProjectId, $projectId);
                            ?>
                            <label class="burrow-choice<?= $isSelected ? ' is-selected' : '' ?>">
                                <input
                                    type="radio"
                                    name="projectId"
                                    value="<?= htmlspecialchars($projectId, ENT_QUOTES, 'UTF-8') ?>"
                                    data-organization-id="<?= htmlspecialchars((string) ($project['organizationId'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    data-client-id="<?= htmlspecialchars((string) ($project['clientId'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"
                                    data-client-name="<?= htmlspecialchars($clientName, ENT_QUOTES, 'UTF-8') ?>"
                                    data-project-name="<?= htmlspecialchars($projectName, ENT_QUOTES, 'UTF-8') ?>"
                                    <?= $isSelected ? 'checked' : '' ?>
                                >
                                <span class="burrow-choice__body">
                                    <strong><?= htmlspecialchars($projectName, ENT_QUOTES, 'UTF-8') ?></strong>
                                    <span class="burrow-choice__meta">
                                        <?= htmlspecialchars(lang('burrow_client_label'), ENT_QUOTES, 'UTF-8') ?>:
                                        <strong><?= htmlspecialchars($clientName !== '' ? $clientName : '—', ENT_QUOTES, 'UTF-8') ?></strong>
                                        ·
                                        <?= htmlspecialchars(lang('burrow_project_id'), ENT_QUOTES, 'UTF-8') ?>:
                                        <code><?= htmlspecialchars($projectId !== '' ? $projectId : '—', ENT_QUOTES, 'UTF-8') ?></code>
                                    </span>
                                </span>
                            </label>
                        <?php endforeach; ?>
                    </div>
                    <div class="burrow-project-detail" data-burrow-project-detail hidden>
                        <span data-burrow-project-detail-text></span>
                    </div>
                <?php endif; ?>

            <?php elseif ($step === 'integrations'): ?>
                <?php
                $selectedIntegrations = array_map('strval', (array) ($state['selectedIntegrations'] ?? []));
                // Never show uninstalled providers as selected.
                if (empty($freeformInstalled)) {
                    $selectedIntegrations = array_values(array_diff($selectedIntegrations, ['freeform']));
                }
                if (empty($cartthrobInstalled)) {
                    $selectedIntegrations = array_values(array_diff($selectedIntegrations, ['cartthrob']));
                }
                ?>
                <input type="hidden" name="burrow_integrations" value="<?= htmlspecialchars(implode(',', $selectedIntegrations), ENT_QUOTES, 'UTF-8') ?>" data-burrow-integrations-value>
                <label class="burrow-choice<?= in_array('freeform', $selectedIntegrations, true) ? ' is-selected' : '' ?><?= empty($freeformInstalled) ? ' is-disabled' : '' ?>">
                    <input
                        type="checkbox"
                        name="integration_freeform"
                        value="y"
                        data-burrow-integration="freeform"
                        <?= in_array('freeform', $selectedIntegrations, true) ? 'checked' : '' ?>
                        <?= !empty($freeformInstalled) ? '' : 'disabled' ?>
                    >
                    <span class="burrow-choice__body">
                        <strong><?= htmlspecialchars(lang('burrow_freeform'), ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(lang('burrow_integration_freeform_desc'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="burrow-choice__status"><?= htmlspecialchars(!empty($freeformInstalled) ? lang('burrow_freeform_available') : lang('burrow_freeform_missing'), ENT_QUOTES, 'UTF-8') ?></span>
                    </span>
                </label>
                <label class="burrow-choice<?= in_array('cartthrob', $selectedIntegrations, true) ? ' is-selected' : '' ?><?= empty($cartthrobInstalled) ? ' is-disabled' : '' ?>">
                    <input
                        type="checkbox"
                        name="integration_cartthrob"
                        value="y"
                        data-burrow-integration="cartthrob"
                        <?= in_array('cartthrob', $selectedIntegrations, true) ? 'checked' : '' ?>
                        <?= !empty($cartthrobInstalled) ? '' : 'disabled' ?>
                    >
                    <span class="burrow-choice__body">
                        <strong><?= htmlspecialchars(lang('burrow_cartthrob'), ENT_QUOTES, 'UTF-8') ?></strong>
                        <span><?= htmlspecialchars(lang('burrow_integration_cartthrob_desc'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="burrow-choice__status"><?= htmlspecialchars(!empty($cartthrobInstalled) ? lang('burrow_cartthrob_available') : lang('burrow_cartthrob_missing'), ENT_QUOTES, 'UTF-8') ?></span>
                    </span>
                </label>

            <?php elseif ($step === 'freeform'): ?>
                <?php
                $setupData = is_array($freeformSetupData ?? null) ? $freeformSetupData : ['forms' => [], 'fieldsByFormId' => [], 'defaultPrefix' => 'EFF'];
                $adapterForms = is_array($setupData['forms'] ?? null) ? $setupData['forms'] : [];
                $fieldsByFormId = is_array($setupData['fieldsByFormId'] ?? null) ? $setupData['fieldsByFormId'] : [];
                $freeformSettings = is_array($state['integrationSettings']['freeform'] ?? null) ? $state['integrationSettings']['freeform'] : [];
                $savedForms = is_array($freeformSettings['forms'] ?? null) ? $freeformSettings['forms'] : [];
                $savedPrefix = trim((string) ($freeformSettings['prefix'] ?? ''));
                if ($savedPrefix === '') {
                    $savedPrefix = (string) ($setupData['defaultPrefix'] ?? 'EFF');
                }
                $selectedFormCount = 0;
                foreach ($adapterForms as $formRow) {
                    $existingMode = (string) ($savedForms[(string) $formRow['id']]['mode'] ?? $savedForms[(int) $formRow['id']]['mode'] ?? 'off');
                    if (in_array($existingMode, ['count_only', 'custom_fields'], true)) {
                        $selectedFormCount++;
                    }
                }
                ?>
                <div class="burrow-field" style="max-width: 280px;">
                    <label for="freeformPrefix"><strong><?= htmlspecialchars(lang('burrow_provider_prefix'), ENT_QUOTES, 'UTF-8') ?></strong></label>
                    <span class="desc"><?= htmlspecialchars(lang('burrow_provider_prefix_desc'), ENT_QUOTES, 'UTF-8') ?></span>
                    <input id="freeformPrefix" type="text" name="freeformPrefix" value="<?= htmlspecialchars($savedPrefix, ENT_QUOTES, 'UTF-8') ?>" maxlength="10" size="6">
                </div>
                <?php if ($adapterForms === []): ?>
                    <p class="burrow-muted"><?= htmlspecialchars(lang('burrow_no_forms'), ENT_QUOTES, 'UTF-8') ?></p>
                <?php else: ?>
                    <div class="burrow-form-selected-section">
                        <h3 class="burrow-form-section-title"><?= htmlspecialchars(lang('burrow_tracking_these_forms'), ENT_QUOTES, 'UTF-8') ?></h3>
                        <p class="burrow-muted burrow-form-section-hint"><?= htmlspecialchars(lang('burrow_tracking_these_forms_hint'), ENT_QUOTES, 'UTF-8') ?></p>
                        <p class="burrow-muted burrow-form-selected-empty"<?= $selectedFormCount > 0 ? ' hidden' : '' ?>>
                            <?= htmlspecialchars(lang('burrow_no_forms_added'), ENT_QUOTES, 'UTF-8') ?>
                        </p>
                        <div class="burrow-form-selected-list">
                            <?php foreach ($adapterForms as $form): ?>
                                <?php
                                $formId = (int) $form['id'];
                                $formKey = (string) $formId;
                                $formConfig = is_array($savedForms[$formKey] ?? null)
                                    ? $savedForms[$formKey]
                                    : (is_array($savedForms[$formId] ?? null) ? $savedForms[$formId] : []);
                                $formMode = (string) ($formConfig['mode'] ?? 'off');
                                $isSelected = in_array($formMode, ['count_only', 'custom_fields'], true);
                                $isCustomMode = $formMode === 'custom_fields';
                                $formFields = is_array($fieldsByFormId[$formKey] ?? null) ? $fieldsByFormId[$formKey] : [];
                                $mappedFields = is_array($formConfig['fields'] ?? null) ? $formConfig['fields'] : [];
                                $lastAt = trim((string) ($form['lastSubmittedAt'] ?? ''));
                                $lastSubmittedLabel = $lastAt !== ''
                                    ? date('M j, Y', strtotime($lastAt) ?: time())
                                    : lang('burrow_no_submissions');
                                $disabledAttr = $isSelected ? '' : ' disabled';
                                $customDisabledAttr = $isCustomMode ? '' : ' disabled';
                                ?>
                                <div
                                    class="burrow-form-integration-block<?= $isSelected ? '' : ' is-unselected' ?>"
                                    data-form-id="<?= $formId ?>"
                                    data-form-name="<?= htmlspecialchars((string) $form['name'], ENT_QUOTES, 'UTF-8') ?>"
                                    data-selected="<?= $isSelected ? '1' : '0' ?>"
                                >
                                    <div class="burrow-form-block-header">
                                        <div>
                                            <h3><?= htmlspecialchars((string) $form['name'], ENT_QUOTES, 'UTF-8') ?></h3>
                                            <p class="burrow-muted burrow-form-meta">
                                                <?php if (!empty($form['handle'])): ?>
                                                    <code><?= htmlspecialchars((string) $form['handle'], ENT_QUOTES, 'UTF-8') ?></code>
                                                    <span aria-hidden="true">·</span>
                                                <?php endif; ?>
                                                <span><?= (int) ($form['submissionCount120d'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_in_last_120_days'), ENT_QUOTES, 'UTF-8') ?></span>
                                                <span aria-hidden="true">·</span>
                                                <span><?= htmlspecialchars(lang('burrow_last'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $lastSubmittedLabel, ENT_QUOTES, 'UTF-8') ?></span>
                                            </p>
                                        </div>
                                        <button type="button" class="button button--secondary burrow-form-remove-btn"><?= htmlspecialchars(lang('burrow_remove'), ENT_QUOTES, 'UTF-8') ?></button>
                                    </div>
                                    <div class="burrow-form-selected-body">
                                        <fieldset class="burrow-form-mode-fieldset">
                                            <legend><strong><?= htmlspecialchars(lang('burrow_form_mode'), ENT_QUOTES, 'UTF-8') ?></strong></legend>
                                            <span class="burrow-form-mode-option">
                                                <label>
                                                    <input
                                                        type="radio"
                                                        class="burrow-form-mode-radio"
                                                        name="freeform[forms][<?= $formId ?>][mode]"
                                                        value="count_only"
                                                        <?= (!$isSelected || $formMode === 'count_only' || $formMode === 'off') ? 'checked' : '' ?>
                                                        <?= $disabledAttr ?>
                                                    >
                                                    <?= htmlspecialchars(lang('burrow_mode_count_only'), ENT_QUOTES, 'UTF-8') ?>
                                                </label>
                                            </span>
                                            <span class="burrow-form-mode-option">
                                                <label>
                                                    <input
                                                        type="radio"
                                                        class="burrow-form-mode-radio"
                                                        name="freeform[forms][<?= $formId ?>][mode]"
                                                        value="custom_fields"
                                                        <?= ($isSelected && $formMode === 'custom_fields') ? 'checked' : '' ?>
                                                        <?= $disabledAttr ?>
                                                    >
                                                    <?= htmlspecialchars(lang('burrow_mode_custom_fields'), ENT_QUOTES, 'UTF-8') ?>
                                                </label>
                                            </span>
                                        </fieldset>
                                        <input type="hidden" class="burrow-form-external-id" name="freeform[forms][<?= $formId ?>][externalFormId]" value="<?= $formId ?>"<?= $disabledAttr ?>>
                                        <input type="hidden" class="burrow-form-name-input" name="freeform[forms][<?= $formId ?>][formName]" value="<?= htmlspecialchars((string) $form['name'], ENT_QUOTES, 'UTF-8') ?>"<?= $disabledAttr ?>>
                                        <?php if ($formFields === []): ?>
                                            <p class="burrow-muted"><?= htmlspecialchars(lang('burrow_no_fields_detected'), ENT_QUOTES, 'UTF-8') ?></p>
                                        <?php else: ?>
                                            <div class="burrow-field-mapping-table-wrap">
                                                <table class="burrow-mapping-table">
                                                    <thead>
                                                        <tr>
                                                            <th><?= htmlspecialchars(lang('burrow_include'), ENT_QUOTES, 'UTF-8') ?></th>
                                                            <th><?= htmlspecialchars(lang('burrow_field'), ENT_QUOTES, 'UTF-8') ?></th>
                                                            <th><?= htmlspecialchars(lang('burrow_type'), ENT_QUOTES, 'UTF-8') ?></th>
                                                            <th><?= htmlspecialchars(lang('burrow_canonical_key'), ENT_QUOTES, 'UTF-8') ?></th>
                                                            <th><?= htmlspecialchars(lang('burrow_target'), ENT_QUOTES, 'UTF-8') ?></th>
                                                            <th><?= htmlspecialchars(lang('burrow_display_label'), ENT_QUOTES, 'UTF-8') ?></th>
                                                        </tr>
                                                    </thead>
                                                    <tbody>
                                                        <?php foreach ($formFields as $field): ?>
                                                            <?php
                                                            $fieldId = (string) ($field['externalFieldId'] ?? '');
                                                            $fieldConfig = is_array($mappedFields[$fieldId] ?? null) ? $mappedFields[$fieldId] : [];
                                                            $isIncluded = $fieldConfig !== [];
                                                            $canonicalKey = (string) ($fieldConfig['canonicalKey'] ?? $field['canonicalKey'] ?? $fieldId);
                                                            $target = (string) ($fieldConfig['target'] ?? '');
                                                            $displayLabel = (string) ($fieldConfig['displayLabelOverride'] ?? $field['sourceLabel'] ?? $fieldId);
                                                            $rowDisabled = !$isCustomMode;
                                                            ?>
                                                            <tr class="<?= $rowDisabled ? 'is-disabled' : '' ?>">
                                                                <td>
                                                                    <input type="checkbox"
                                                                        id="freeform-<?= $formId ?>-field-<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>-include"
                                                                        class="burrow-form-field-checkbox"
                                                                        name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][include]"
                                                                        value="1"
                                                                        <?= $isIncluded ? 'checked' : '' ?>
                                                                        <?= $customDisabledAttr ?>
                                                                    >
                                                                </td>
                                                                <td><?= htmlspecialchars((string) ($field['sourceLabel'] ?? $fieldId), ENT_QUOTES, 'UTF-8') ?></td>
                                                                <td><?= htmlspecialchars((string) ($field['dataType'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                                                <td>
                                                                    <input class="text fullwidth" type="text" name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][canonicalKey]" value="<?= htmlspecialchars($canonicalKey, ENT_QUOTES, 'UTF-8') ?>"<?= $customDisabledAttr ?>>
                                                                </td>
                                                                <td>
                                                                    <select name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][target]"<?= $customDisabledAttr ?>>
                                                                        <option value=""><?= htmlspecialchars(lang('burrow_select_one'), ENT_QUOTES, 'UTF-8') ?></option>
                                                                        <option value="properties"<?= $target === 'properties' ? ' selected' : '' ?>>properties</option>
                                                                        <option value="tags"<?= $target === 'tags' ? ' selected' : '' ?>>tags</option>
                                                                    </select>
                                                                </td>
                                                                <td>
                                                                    <input class="text fullwidth" type="text" name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][displayLabelOverride]" value="<?= htmlspecialchars($displayLabel, ENT_QUOTES, 'UTF-8') ?>"<?= $customDisabledAttr ?>>
                                                                </td>
                                                            </tr>
                                                            <input type="hidden" name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][externalFieldId]" value="<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>"<?= $customDisabledAttr ?>>
                                                            <input type="hidden" name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][sourceLabel]" value="<?= htmlspecialchars((string) ($field['sourceLabel'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"<?= $customDisabledAttr ?>>
                                                            <input type="hidden" name="freeform[forms][<?= $formId ?>][fields][<?= htmlspecialchars($fieldId, ENT_QUOTES, 'UTF-8') ?>][dataType]" value="<?= htmlspecialchars((string) ($field['dataType'] ?? ''), ENT_QUOTES, 'UTF-8') ?>"<?= $customDisabledAttr ?>>
                                                        <?php endforeach; ?>
                                                    </tbody>
                                                </table>
                                            </div>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    </div>

                    <div class="burrow-form-picker-section"<?= $selectedFormCount >= count($adapterForms) ? ' hidden' : '' ?>>
                        <h3 class="burrow-form-section-title"><?= htmlspecialchars(lang('burrow_add_a_form'), ENT_QUOTES, 'UTF-8') ?></h3>
                        <p class="burrow-muted burrow-form-section-hint"><?= htmlspecialchars(lang('burrow_add_a_form_hint'), ENT_QUOTES, 'UTF-8') ?></p>
                        <div class="burrow-form-picker-row">
                            <div class="burrow-form-picker-select-wrap">
                                <select id="freeform-form-picker" class="burrow-form-picker-select" aria-label="<?= htmlspecialchars(lang('burrow_select_a_form'), ENT_QUOTES, 'UTF-8') ?>">
                                    <option value=""><?= htmlspecialchars(lang('burrow_select_a_form_placeholder'), ENT_QUOTES, 'UTF-8') ?></option>
                                    <?php foreach ($adapterForms as $form): ?>
                                        <?php
                                        $formId = (int) $form['id'];
                                        $formKey = (string) $formId;
                                        $formConfig = is_array($savedForms[$formKey] ?? null)
                                            ? $savedForms[$formKey]
                                            : (is_array($savedForms[$formId] ?? null) ? $savedForms[$formId] : []);
                                        $formMode = (string) ($formConfig['mode'] ?? 'off');
                                        $isSelected = in_array($formMode, ['count_only', 'custom_fields'], true);
                                        $lastAt = trim((string) ($form['lastSubmittedAt'] ?? ''));
                                        $lastSubmittedLabel = $lastAt !== ''
                                            ? date('M j, Y', strtotime($lastAt) ?: time())
                                            : lang('burrow_no_submissions');
                                        ?>
                                        <option
                                            value="<?= $formId ?>"
                                            data-form-id="<?= $formId ?>"
                                            <?= $isSelected ? 'hidden disabled' : '' ?>
                                        >
                                            <?= htmlspecialchars((string) $form['name'], ENT_QUOTES, 'UTF-8') ?> — <?= (int) ($form['submissionCount120d'] ?? 0) ?> <?= htmlspecialchars(lang('burrow_in_120d'), ENT_QUOTES, 'UTF-8') ?>, <?= htmlspecialchars(lang('burrow_last'), ENT_QUOTES, 'UTF-8') ?> <?= htmlspecialchars((string) $lastSubmittedLabel, ENT_QUOTES, 'UTF-8') ?>
                                        </option>
                                    <?php endforeach; ?>
                                </select>
                            </div>
                            <button type="button" class="button button--secondary burrow-form-add-btn"><?= htmlspecialchars(lang('burrow_add_form'), ENT_QUOTES, 'UTF-8') ?></button>
                        </div>
                    </div>
                <?php endif; ?>

            <?php elseif ($step === 'cartthrob'): ?>
                <?php
                $ct = is_array($state['integrationSettings']['cartthrob'] ?? null) ? $state['integrationSettings']['cartthrob'] : [];
                $commerceMode = trim((string) ($ct['mode'] ?? ''));
                if ($commerceMode === '') {
                    $commerceMode = !empty($ct['enabled']) || !array_key_exists('enabled', $ct) ? 'track' : 'off';
                }
                if (!in_array($commerceMode, ['track', 'off'], true)) {
                    $commerceMode = 'track';
                }
                $funnelEnabled = !empty($ct['ecommerceFunnel']);
                $savedMap = is_array($ct['orderStatusMap'] ?? null) ? $ct['orderStatusMap'] : [];
                $orderStatuses = is_array($cartthrobOrderStatuses ?? null) ? $cartthrobOrderStatuses : [];
                $lifecycleGroups = [
                    [
                        'key' => 'fulfilled',
                        'label' => lang('burrow_status_fulfilled'),
                        'event' => 'ecommerce.order.fulfilled',
                        'hint' => lang('burrow_status_fulfilled_hint'),
                    ],
                    [
                        'key' => 'refunded',
                        'label' => lang('burrow_status_refunded'),
                        'event' => 'ecommerce.order.refunded',
                        'hint' => lang('burrow_status_refunded_hint'),
                    ],
                    [
                        'key' => 'cancelled',
                        'label' => lang('burrow_status_cancelled'),
                        'event' => 'ecommerce.order.cancelled',
                        'hint' => lang('burrow_status_cancelled_hint'),
                    ],
                ];
                ?>
                <div class="burrow-commerce-panel" data-burrow-commerce-config>
                    <div class="burrow-commerce-header">
                        <span class="burrow-commerce-fallback" aria-hidden="true">CT</span>
                        <strong><?= htmlspecialchars(lang('burrow_cartthrob'), ENT_QUOTES, 'UTF-8') ?></strong>
                    </div>
                    <p class="burrow-muted"><?= htmlspecialchars(lang('burrow_cartthrob_panel_intro'), ENT_QUOTES, 'UTF-8') ?></p>

                    <div class="burrow-commerce-mode-grid">
                        <div class="burrow-commerce-mode-card<?= $commerceMode === 'track' ? ' is-selected' : '' ?>">
                            <label>
                                <span class="burrow-commerce-mode-label">
                                    <input
                                        type="radio"
                                        class="burrow-commerce-mode-radio"
                                        name="commerceMode"
                                        value="track"
                                        <?= $commerceMode === 'track' ? 'checked' : '' ?>
                                    >
                                    <strong><?= htmlspecialchars(lang('burrow_cartthrob_track_events'), ENT_QUOTES, 'UTF-8') ?></strong>
                                </span>
                                <span class="hint"><?= htmlspecialchars(lang('burrow_cartthrob_track_events_hint'), ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        </div>
                        <div class="burrow-commerce-mode-card<?= $commerceMode === 'off' ? ' is-selected' : '' ?>">
                            <label>
                                <span class="burrow-commerce-mode-label">
                                    <input
                                        type="radio"
                                        class="burrow-commerce-mode-radio"
                                        name="commerceMode"
                                        value="off"
                                        <?= $commerceMode === 'off' ? 'checked' : '' ?>
                                    >
                                    <strong><?= htmlspecialchars(lang('burrow_cartthrob_turn_off'), ENT_QUOTES, 'UTF-8') ?></strong>
                                </span>
                                <span class="hint"><?= htmlspecialchars(lang('burrow_cartthrob_turn_off_hint'), ENT_QUOTES, 'UTF-8') ?></span>
                            </label>
                        </div>
                    </div>

                    <div class="burrow-commerce-funnel<?= $commerceMode === 'off' ? ' is-disabled' : '' ?>">
                        <label>
                            <input
                                class="burrow-commerce-funnel-checkbox"
                                type="checkbox"
                                name="ecommerceFunnel"
                                value="1"
                                <?= $funnelEnabled ? 'checked' : '' ?>
                                <?= $commerceMode === 'off' ? 'disabled' : '' ?>
                            >
                            <?= htmlspecialchars(lang('burrow_cartthrob_funnel_label'), ENT_QUOTES, 'UTF-8') ?>
                        </label>
                        <ul class="burrow-commerce-event-list burrow-muted">
                            <li><code>ecommerce.cart.added</code></li>
                            <li><code>ecommerce.cart.removed</code></li>
                            <li><code>ecommerce.checkout.started</code></li>
                            <li><code>ecommerce.checkout.abandoned</code></li>
                            <li><code>ecommerce.cart.recovered</code></li>
                        </ul>
                    </div>

                    <?php if ($orderStatuses !== []): ?>
                        <div class="burrow-commerce-status-map<?= $commerceMode === 'off' ? ' is-disabled' : '' ?>">
                            <h4 style="margin: 0 0 4px;"><?= htmlspecialchars(lang('burrow_order_status_mapping'), ENT_QUOTES, 'UTF-8') ?></h4>
                            <p class="burrow-muted" style="margin: 0 0 12px;"><?= htmlspecialchars(lang('burrow_order_status_mapping_desc'), ENT_QUOTES, 'UTF-8') ?></p>
                            <?php foreach ($lifecycleGroups as $group): ?>
                                <?php
                                $selectedHandles = is_array($savedMap[$group['key']] ?? null) ? $savedMap[$group['key']] : [];
                                $selectedHandles = array_map('strval', $selectedHandles);
                                ?>
                                <div class="burrow-status-map-group">
                                    <div class="burrow-status-map-label">
                                        <strong><?= htmlspecialchars((string) $group['label'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        <code class="burrow-muted"><?= htmlspecialchars((string) $group['event'], ENT_QUOTES, 'UTF-8') ?></code>
                                    </div>
                                    <p class="burrow-muted burrow-status-map-hint"><?= htmlspecialchars((string) $group['hint'], ENT_QUOTES, 'UTF-8') ?></p>
                                    <div class="burrow-status-map-checkboxes">
                                        <?php foreach ($orderStatuses as $status): ?>
                                            <?php $handle = (string) ($status['handle'] ?? ''); ?>
                                            <label class="burrow-status-checkbox">
                                                <input
                                                    type="checkbox"
                                                    name="orderStatusMap_<?= htmlspecialchars((string) $group['key'], ENT_QUOTES, 'UTF-8') ?>[]"
                                                    value="<?= htmlspecialchars($handle, ENT_QUOTES, 'UTF-8') ?>"
                                                    <?= in_array($handle, $selectedHandles, true) ? 'checked' : '' ?>
                                                    <?= $commerceMode === 'off' ? 'disabled' : '' ?>
                                                >
                                                <?php if (!empty($status['color'])): ?>
                                                    <span class="burrow-status-dot" style="background: <?= htmlspecialchars((string) $status['color'], ENT_QUOTES, 'UTF-8') ?>;"></span>
                                                <?php endif; ?>
                                                <?= htmlspecialchars((string) ($status['name'] ?? $handle), ENT_QUOTES, 'UTF-8') ?>
                                            </label>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

            <?php elseif ($step === 'review'): ?>
                <?php
                $review = is_array($reviewData ?? null) ? $reviewData : [
                    'integrationCount' => 0,
                    'configuredCount' => 0,
                    'contractCount' => 0,
                    'mappedFieldTotal' => 0,
                    'readinessRows' => [],
                    'contractRows' => [],
                    'lastSyncAt' => '',
                    'lastSyncVersion' => '',
                ];
                $readinessRows = is_array($review['readinessRows'] ?? null) ? $review['readinessRows'] : [];
                $contractRows = is_array($review['contractRows'] ?? null) ? $review['contractRows'] : [];
                ?>
                <div class="burrow-review-summary">
                    <div class="burrow-review-kpi">
                        <span class="label"><?= htmlspecialchars(lang('burrow_integrations'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="value"><?= (int) ($review['integrationCount'] ?? 0) ?></span>
                    </div>
                    <div class="burrow-review-kpi">
                        <span class="label"><?= htmlspecialchars(lang('burrow_configured'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="value"><?= (int) ($review['configuredCount'] ?? 0) ?></span>
                    </div>
                    <div class="burrow-review-kpi">
                        <span class="label"><?= htmlspecialchars(lang('burrow_contracts_to_sync'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="value"><?= (int) ($review['contractCount'] ?? 0) ?></span>
                    </div>
                    <div class="burrow-review-kpi">
                        <span class="label"><?= htmlspecialchars(lang('burrow_mapped_fields'), ENT_QUOTES, 'UTF-8') ?></span>
                        <span class="value"><?= (int) ($review['mappedFieldTotal'] ?? 0) ?></span>
                    </div>
                </div>

                <div class="burrow-review-panel">
                    <h3><?= htmlspecialchars(lang('burrow_integration_readiness'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <table class="burrow-review-table">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(lang('burrow_integration'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_status'), ENT_QUOTES, 'UTF-8') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($readinessRows === []): ?>
                                <tr><td colspan="2"><?= htmlspecialchars(lang('burrow_no_integrations_selected'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: ?>
                                <?php foreach ($readinessRows as $row): ?>
                                    <?php
                                    $normalizedStatus = strtolower((string) ($row['status'] ?? ''));
                                    $chipClass = 'burrow-status-chip-attention';
                                    if (str_contains($normalizedStatus, 'configured') || str_contains($normalizedStatus, 'ready')) {
                                        $chipClass = 'burrow-status-chip-ready';
                                    } elseif (str_contains($normalizedStatus, 'off')) {
                                        $chipClass = 'burrow-status-chip-off';
                                    }
                                    ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($row['name'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><span class="burrow-status-chip <?= $chipClass ?>"><?= htmlspecialchars((string) ($row['status'] ?? ''), ENT_QUOTES, 'UTF-8') ?></span></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <div class="burrow-review-panel">
                    <h3><?= htmlspecialchars(lang('burrow_contracts_to_sync_heading'), ENT_QUOTES, 'UTF-8') ?></h3>
                    <table class="burrow-review-table">
                        <thead>
                            <tr>
                                <th><?= htmlspecialchars(lang('burrow_provider'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_form_col'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_form_id'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_site'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_form_mode'), ENT_QUOTES, 'UTF-8') ?></th>
                                <th><?= htmlspecialchars(lang('burrow_mapped_fields'), ENT_QUOTES, 'UTF-8') ?></th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($contractRows === []): ?>
                                <tr><td colspan="6"><?= htmlspecialchars(lang('burrow_no_contracts_yet'), ENT_QUOTES, 'UTF-8') ?></td></tr>
                            <?php else: ?>
                                <?php foreach ($contractRows as $row): ?>
                                    <tr>
                                        <td><?= htmlspecialchars((string) ($row['provider'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($row['formName'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><code><?= htmlspecialchars((string) ($row['externalFormId'] ?? ''), ENT_QUOTES, 'UTF-8') ?></code></td>
                                        <td><?= htmlspecialchars((string) ($row['siteName'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= htmlspecialchars((string) ($row['mode'] ?? ''), ENT_QUOTES, 'UTF-8') ?></td>
                                        <td><?= (int) ($row['mappingCount'] ?? 0) ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>

                <?php if (!empty($review['lastSyncAt'])): ?>
                    <p class="burrow-muted burrow-review-last-sync">
                        <?= htmlspecialchars(lang('burrow_last_sync'), ENT_QUOTES, 'UTF-8') ?>:
                        <?= htmlspecialchars((string) $review['lastSyncAt'], ENT_QUOTES, 'UTF-8') ?>
                        <?php if (!empty($review['lastSyncVersion'])): ?>
                            (<?= htmlspecialchars(lang('burrow_version'), ENT_QUOTES, 'UTF-8') ?>: <?= htmlspecialchars((string) $review['lastSyncVersion'], ENT_QUOTES, 'UTF-8') ?>)
                        <?php endif; ?>
                    </p>
                <?php endif; ?>

            <?php endif; ?>

            <div class="form-btns burrow-wizard__actions">
                <?php if (!empty($prevStep)): ?>
                    <a class="button button--secondary" href="<?= htmlspecialchars($wizardUrl((string) $prevStep), ENT_QUOTES, 'UTF-8') ?>">
                        <?= htmlspecialchars(lang('burrow_back'), ENT_QUOTES, 'UTF-8') ?>
                    </a>
                <?php endif; ?>
                <?php
                $submitRequireForm = $step === 'freeform' && !$canSkipSubmit;
                $submitDisabled = false;
                if ($submitRequireForm) {
                    $setupForBtn = is_array($freeformSetupData ?? null) ? $freeformSetupData : [];
                    $formsForBtn = is_array($setupForBtn['forms'] ?? null) ? $setupForBtn['forms'] : [];
                    $savedForBtn = is_array($state['integrationSettings']['freeform']['forms'] ?? null)
                        ? $state['integrationSettings']['freeform']['forms']
                        : [];
                    $selectedForBtn = 0;
                    foreach ($formsForBtn as $formRow) {
                        $modeBtn = (string) ($savedForBtn[(string) $formRow['id']]['mode'] ?? $savedForBtn[(int) $formRow['id']]['mode'] ?? 'off');
                        if (in_array($modeBtn, ['count_only', 'custom_fields'], true)) {
                            $selectedForBtn++;
                        }
                    }
                    $submitDisabled = $formsForBtn !== [] && $selectedForBtn === 0;
                }
                $submitExtra = $submitRequireForm ? ' burrow-form-submit-btn' : '';
                $submitAttrs = $submitRequireForm ? ' data-require-form="1"' : '';
                if ($submitDisabled) {
                    $submitAttrs .= ' disabled';
                }
                ?>
                <?php if ($canSkipSubmit && !empty($nextStep)): ?>
                    <a
                        class="button button--primary"
                        href="<?= htmlspecialchars($wizardUrl((string) $nextStep), ENT_QUOTES, 'UTF-8') ?>"
                        data-burrow-skip-continue
                    >
                        <?= htmlspecialchars($continueLabel, ENT_QUOTES, 'UTF-8') ?>
                    </a>
                    <button
                        class="button button--primary is-hidden<?= $submitExtra ?>"
                        type="submit"
                        name="wizard_nav"
                        value="continue"
                        data-burrow-submit-continue
                        hidden
                        <?= $submitAttrs ?>
                    >
                        <?= htmlspecialchars($continueLabel, ENT_QUOTES, 'UTF-8') ?>
                    </button>
                <?php else: ?>
                    <button class="button button--primary<?= $submitExtra ?>" type="submit" name="wizard_nav" value="continue"<?= $submitAttrs ?>>
                        <?= htmlspecialchars($continueLabel, ENT_QUOTES, 'UTF-8') ?>
                    </button>
                <?php endif; ?>
            </div>
        </form>
        <?php endif; ?>
    </section>
</div>
