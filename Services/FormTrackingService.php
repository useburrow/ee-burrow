<?php

namespace Burrow\Addons\Burrow\Services;

use Burrow\Addons\Burrow\Integrations\Forms\FreeformNextAdapter;

class FormTrackingService
{
    public function handleFormAfterSubmit(mixed $form, mixed $submission): void
    {
        $this->handleSubmission($form, $submission);
    }

    public function handleSubmissionAfterSave(mixed $submission, mixed $isNew = null): void
    {
        $form = null;
        if (is_object($submission) && method_exists($submission, 'getForm')) {
            try {
                $form = $submission->getForm();
            } catch (\Throwable) {
            }
        }
        $this->handleSubmission($form, $submission);
    }

    private function handleSubmission(mixed $form, mixed $submission): void
    {
        if (!is_object($submission)) {
            return;
        }

        $adapter = new FreeformNextAdapter();
        $installState = Addon::state()->getState();
        $configs = $adapter->trackingConfigsByFormId($installState);
        $resolvedFormId = 0;
        if (is_object($form)) {
            foreach (['id', 'formId'] as $property) {
                if (isset($form->{$property}) && is_numeric($form->{$property})) {
                    $resolvedFormId = (int) $form->{$property};
                    break;
                }
            }
        }
        if ($resolvedFormId <= 0) {
            foreach (['formId', 'form_id'] as $property) {
                if (isset($submission->{$property}) && is_numeric($submission->{$property})) {
                    $resolvedFormId = (int) $submission->{$property};
                    break;
                }
            }
        }
        if ($resolvedFormId <= 0 || !isset($configs[$resolvedFormId])) {
            return;
        }

        $config = $configs[$resolvedFormId];
        $siteId = Addon::currentSiteId();
        $runtimeState = Addon::state()->getSiteState($siteId);
        $runtimeState['integrationSettings'] = (array) ($installState['integrationSettings'] ?? []);
        $runtimeState['selectedIntegrations'] = (array) ($installState['selectedIntegrations'] ?? []);
        $runtimeState['capabilities'] = (array) ($installState['capabilities'] ?? []);

        if (empty($runtimeState['enabled']) || trim((string) ($runtimeState['projectId'] ?? '')) === '' || !Addon::canDispatch($runtimeState)) {
            return;
        }

        $eventEnvelope = $adapter->buildSubmissionEnvelope($submission, is_object($form) ? $form : (object) ['id' => $resolvedFormId], $config, $runtimeState);
        if ($eventEnvelope === []) {
            Addon::logs()->log('warning', 'Freeform submission envelope could not be built', 'freeform_next', 'forms');

            return;
        }

        $eventEnvelope['_burrowSiteId'] = $siteId;
        $eventEnvelope['_burrowProjectId'] = (string) ($runtimeState['projectId'] ?? '');
        $this->publishAndTrack($eventEnvelope, $runtimeState, [
            'formId' => (string) $resolvedFormId,
            'submissionId' => (string) ($eventEnvelope['properties']['submissionId'] ?? ''),
        ]);
    }

    /**
     * @param array<string,mixed> $eventEnvelope
     * @param array<string,mixed> $runtimeState
     * @param array<string,mixed> $identity
     */
    private function publishAndTrack(array $eventEnvelope, array $runtimeState, array $identity): void
    {
        $eventKey = $this->buildRealtimeEventKey($eventEnvelope, $identity);
        if (Addon::queue()->wasSent($eventKey)) {
            return;
        }

        $result = Addon::api()->publishEvents(
            Addon::baseUrl($runtimeState),
            Addon::apiKey($runtimeState),
            $runtimeState,
            [$eventEnvelope]
        );

        $channel = trim((string) ($eventEnvelope['channel'] ?? ''));
        $eventName = trim((string) ($eventEnvelope['event'] ?? ''));
        if ($result['ok']) {
            Addon::queue()->markSent($eventKey, $eventEnvelope, $channel, $eventName);

            return;
        }

        Addon::queue()->markFailed(
            $eventKey,
            $eventEnvelope,
            trim((string) ($result['error'] ?? 'Realtime publish failed.')),
            $channel,
            $eventName
        );
        Addon::logs()->log('warning', 'Freeform realtime publish failed', 'freeform_next', 'forms', $eventKey, [
            'error' => $result['error'] ?? '',
        ] + $identity);
    }

    /**
     * @param array<string,mixed> $eventEnvelope
     * @param array<string,mixed> $identity
     */
    private function buildRealtimeEventKey(array $eventEnvelope, array $identity): string
    {
        $seed = [
            'provider' => 'freeform_next',
            'channel' => trim((string) ($eventEnvelope['channel'] ?? '')),
            'event' => trim((string) ($eventEnvelope['event'] ?? '')),
            'timestamp' => trim((string) ($eventEnvelope['timestamp'] ?? '')),
            'source' => trim((string) ($eventEnvelope['source'] ?? '')),
            'identity' => $identity,
            'tags' => is_array($eventEnvelope['tags'] ?? null) ? $eventEnvelope['tags'] : [],
            'properties' => is_array($eventEnvelope['properties'] ?? null) ? $eventEnvelope['properties'] : [],
        ];

        return 'rt_' . hash('sha256', json_encode($seed, JSON_THROW_ON_ERROR));
    }
}
