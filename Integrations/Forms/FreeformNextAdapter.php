<?php

namespace Burrow\Addons\Burrow\Integrations\Forms;

class FreeformNextAdapter
{
    public function getId(): string
    {
        return 'freeform';
    }

    public function getSource(): string
    {
        return 'ee-freeform';
    }

    public function getDefaultPrefix(): string
    {
        return 'EFF';
    }

    public function getFormIdTagPrefix(): string
    {
        return 'eff_';
    }

    /**
     * @return array<int,array{id:int,name:string,handle:string}>
     */
    public function discoverForms(): array
    {
        if (!ee()->db->table_exists('freeform_next_forms')) {
            return [];
        }

        $rows = ee()->db
            ->select('id, name, handle')
            ->order_by('name', 'ASC')
            ->get('freeform_next_forms')
            ->result_array();

        $forms = [];
        foreach ($rows as $row) {
            $forms[] = [
                'id' => (int) $row['id'],
                'name' => (string) ($row['name'] ?? ('Form ' . $row['id'])),
                'handle' => (string) ($row['handle'] ?? ''),
            ];
        }

        return $forms;
    }

    /**
     * @return array<int,array{externalFieldId:string,sourceLabel:string,dataType:string,canonicalKey:string}>
     */
    public function discoverFields(int $formId): array
    {
        if ($formId <= 0 || !ee()->db->table_exists('freeform_next_forms')) {
            return [];
        }

        $row = ee()->db
            ->select('layoutJson')
            ->where('id', $formId)
            ->limit(1)
            ->get('freeform_next_forms')
            ->row_array();
        if (!is_array($row) || empty($row['layoutJson'])) {
            return [];
        }

        try {
            $layout = json_decode((string) $row['layoutJson'], true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return [];
        }

        $properties = is_array($layout['composer']['properties'] ?? null)
            ? $layout['composer']['properties']
            : [];
        $fields = [];
        $seen = [];
        foreach ($properties as $hash => $property) {
            if (!is_array($property)) {
                continue;
            }
            $type = strtolower(trim((string) ($property['type'] ?? '')));
            if ($type === '' || in_array($type, ['page', 'form', 'integration', 'admin_notifications', 'submit', 'html', 'rich_text', 'mailing_list'], true)) {
                continue;
            }
            $handle = trim((string) ($property['handle'] ?? ''));
            if ($handle === '' || isset($seen[$handle])) {
                continue;
            }
            $seen[$handle] = true;
            $sourceLabel = trim((string) ($property['label'] ?? $handle));
            if ($sourceLabel === '') {
                $sourceLabel = $handle;
            }
            $fields[] = [
                'externalFieldId' => $handle,
                'sourceLabel' => $sourceLabel,
                'dataType' => $type !== '' ? $type : 'string',
                'canonicalKey' => $this->labelToCanonicalKey($sourceLabel),
            ];
        }

        return $fields;
    }

    /**
     * @return array<string,array{count:int,lastSubmittedAt:string}>
     */
    public function discoverFormActivity(int $windowDays = 120): array
    {
        if (!ee()->db->table_exists('freeform_next_submissions')) {
            return [];
        }

        $windowDays = max(1, $windowDays);
        $windowStart = gmdate('Y-m-d H:i:s', strtotime('-' . $windowDays . ' days') ?: time());
        $activity = [];

        foreach ($this->discoverForms() as $form) {
            $formId = (int) ($form['id'] ?? 0);
            if ($formId <= 0) {
                continue;
            }

            $count = (int) ee()->db
                ->where('formId', $formId)
                ->where('dateCreated >=', $windowStart)
                ->count_all_results('freeform_next_submissions');

            $lastRow = ee()->db
                ->select('dateCreated')
                ->where('formId', $formId)
                ->order_by('dateCreated', 'DESC')
                ->limit(1)
                ->get('freeform_next_submissions')
                ->row_array();

            $lastAt = '';
            if (is_array($lastRow) && !empty($lastRow['dateCreated'])) {
                $ts = strtotime((string) $lastRow['dateCreated']);
                $lastAt = $ts ? gmdate('c', $ts) : '';
            }

            $activity[(string) $formId] = [
                'count' => $count,
                'lastSubmittedAt' => $lastAt,
            ];
        }

        return $activity;
    }

    /**
     * Craft-parity adapter payload for the Freeform setup UI.
     *
     * @return array{
     *     forms: array<int,array{id:int,name:string,handle:string,submissionCount120d:int,lastSubmittedAt:string}>,
     *     fieldsByFormId: array<string,array<int,array<string,string>>>,
     *     defaultPrefix: string
     * }
     */
    public function getSetupData(): array
    {
        $activity = $this->discoverFormActivity(120);
        $forms = [];
        $fieldsByFormId = [];

        foreach ($this->discoverForms() as $form) {
            $formId = (int) ($form['id'] ?? 0);
            if ($formId <= 0) {
                continue;
            }
            $key = (string) $formId;
            $forms[] = [
                'id' => $formId,
                'name' => (string) ($form['name'] ?? ('Form ' . $formId)),
                'handle' => (string) ($form['handle'] ?? ''),
                'submissionCount120d' => (int) ($activity[$key]['count'] ?? 0),
                'lastSubmittedAt' => (string) ($activity[$key]['lastSubmittedAt'] ?? ''),
            ];
            $fieldsByFormId[$key] = $this->discoverFields($formId);
        }

        usort($forms, static function (array $a, array $b): int {
            $countCmp = ($b['submissionCount120d'] ?? 0) <=> ($a['submissionCount120d'] ?? 0);
            if ($countCmp !== 0) {
                return $countCmp;
            }

            return strcasecmp((string) ($a['name'] ?? ''), (string) ($b['name'] ?? ''));
        });

        return [
            'forms' => $forms,
            'fieldsByFormId' => $fieldsByFormId,
            'defaultPrefix' => $this->getDefaultPrefix(),
        ];
    }

    /**
     * @param array<string,mixed> $bodyParams
     * @return array{prefix:string,forms:array<string,array<string,mixed>>}
     */
    public function normalizeSettingsFromRequest(array $bodyParams, string $prefix): array
    {
        $payload = (array) ($bodyParams[$this->getId()] ?? []);
        $formsPayload = is_array($payload['forms'] ?? null) ? (array) $payload['forms'] : [];
        $normalizedForms = [];

        foreach ($formsPayload as $formId => $formConfig) {
            if (!is_array($formConfig)) {
                continue;
            }
            $mode = trim((string) ($formConfig['mode'] ?? 'off'));
            if (!in_array($mode, ['off', 'count_only', 'custom_fields'], true)) {
                $mode = 'off';
            }
            $fieldsPayload = is_array($formConfig['fields'] ?? null) ? (array) $formConfig['fields'] : [];
            $normalizedFields = [];
            $formLabel = trim((string) ($formConfig['formName'] ?? '')) ?: ('Form ' . $formId);

            foreach ($fieldsPayload as $fieldId => $fieldConfig) {
                if (!is_array($fieldConfig) || empty($fieldConfig['include'])) {
                    continue;
                }
                $target = trim((string) ($fieldConfig['target'] ?? ''));
                if (!in_array($target, ['properties', 'tags'], true)) {
                    throw new \InvalidArgumentException($formLabel . ': choose a target (properties or tags) for each included field.');
                }
                $canonicalKey = trim((string) ($fieldConfig['canonicalKey'] ?? ''));
                if ($canonicalKey === '') {
                    throw new \InvalidArgumentException($formLabel . ': each included field needs a canonical key.');
                }
                $normalizedFields[(string) $fieldId] = [
                    'externalFieldId' => trim((string) ($fieldConfig['externalFieldId'] ?? $fieldId)),
                    'sourceLabel' => trim((string) ($fieldConfig['sourceLabel'] ?? '')),
                    'dataType' => trim((string) ($fieldConfig['dataType'] ?? 'string')),
                    'canonicalKey' => $canonicalKey,
                    'target' => $target,
                    'displayLabelOverride' => trim((string) ($fieldConfig['displayLabelOverride'] ?? '')),
                ];
            }

            if ($mode === 'custom_fields' && $normalizedFields === []) {
                throw new \InvalidArgumentException('"' . $formLabel . '" is set to Custom fields. Include at least one field.');
            }

            $normalizedForms[(string) $formId] = [
                'externalFormId' => trim((string) ($formConfig['externalFormId'] ?? $formId)),
                'formName' => trim((string) ($formConfig['formName'] ?? '')),
                'mode' => $mode,
                'fields' => $normalizedFields,
            ];
        }

        $normalizedPrefix = strtoupper(trim($prefix));
        if ($normalizedPrefix === '') {
            $normalizedPrefix = $this->getDefaultPrefix();
        }

        return [
            'prefix' => $normalizedPrefix,
            'forms' => $normalizedForms,
        ];
    }

    /**
     * @param array<string,mixed> $state
     * @return array<int,array<string,mixed>>
     */
    public function trackingConfigsByFormId(array $state): array
    {
        $settings = is_array($state['integrationSettings']['freeform']['forms'] ?? null)
            ? $state['integrationSettings']['freeform']['forms']
            : [];
        $configs = [];
        foreach ($settings as $formId => $config) {
            if (!is_array($config)) {
                continue;
            }
            $mode = trim((string) ($config['mode'] ?? 'off'));
            if ($mode === 'off') {
                continue;
            }
            $configs[(int) $formId] = $config;
        }

        return $configs;
    }

    /**
     * @param array<string,mixed> $state
     * @return array<int,array<string,mixed>>
     */
    public function buildContracts(array $state): array
    {
        $integrationConfig = is_array($state['integrationSettings']['freeform'] ?? null)
            ? $state['integrationSettings']['freeform']
            : [];
        $prefix = strtoupper(trim((string) ($integrationConfig['prefix'] ?? ''))) ?: $this->getDefaultPrefix();
        $prefixLower = strtolower($prefix) . '_';
        $knownForms = [];
        foreach ($this->discoverForms() as $form) {
            $knownForms[(string) $form['id']] = $form;
        }

        $contracts = [];
        foreach ($this->trackingConfigsByFormId($state) as $formId => $config) {
            $mode = trim((string) ($config['mode'] ?? 'off'));
            if (!in_array($mode, ['count_only', 'custom_fields'], true)) {
                continue;
            }
            $known = $knownForms[(string) $formId] ?? null;
            $externalId = trim((string) ($config['externalFormId'] ?? $formId));
            $configFormName = trim((string) ($config['formName'] ?? ''));
            $formName = $configFormName !== ''
                ? $configFormName
                : (trim((string) ($known['name'] ?? '')) ?: ('Freeform ' . $formId));
            $formHandle = trim((string) ($known['handle'] ?? ''));

            $contracts[] = [
                'provider' => $this->getSource(),
                'externalFormId' => str_starts_with($externalId, $prefixLower) ? $externalId : ($prefixLower . $externalId),
                'formHandle' => $formHandle !== '' ? $formHandle : ('freeform-' . $formId),
                'formName' => $formName,
                'enabled' => true,
                'countOnly' => $mode !== 'custom_fields',
                'mode' => $mode,
                'fieldMappings' => $this->normalizeContractFieldMappings(
                    is_array($config['fields'] ?? null) ? $config['fields'] : []
                ),
            ];
        }

        return $contracts;
    }

    /**
     * @param array<int|string,mixed> $fields
     * @return array<int,array<string,mixed>>
     */
    private function normalizeContractFieldMappings(array $fields): array
    {
        $mappings = [];
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $canonicalKey = trim((string) ($field['canonicalKey'] ?? ''));
            if ($canonicalKey === '') {
                continue;
            }
            $mappings[] = [
                'externalFieldId' => (string) ($field['externalFieldId'] ?? $field['handle'] ?? $canonicalKey),
                'sourceLabel' => (string) ($field['sourceLabel'] ?? $field['handle'] ?? $canonicalKey),
                'canonicalKey' => $canonicalKey,
                'target' => trim((string) ($field['target'] ?? 'tags')) === 'properties' ? 'properties' : 'tags',
                'dataType' => (string) ($field['dataType'] ?? 'string'),
                'reportable' => true,
                'displayLabelOverride' => $field['displayLabelOverride'] ?? null,
            ];
        }

        return $mappings;
    }

    /**
     * @param object $submission
     * @param object|null $form
     * @param array<string,mixed> $config
     * @param array<string,mixed> $runtimeState
     * @return array<string,mixed>
     */
    public function buildSubmissionEnvelope(object $submission, object $form, array $config, array $runtimeState): array
    {
        $formId = $this->extractFormId($form, $submission);
        $submissionId = $this->extractSubmissionId($submission);
        $timestamp = $this->extractTimestamp($submission);
        $mode = trim((string) ($config['mode'] ?? 'count_only'));
        $tags = [
            'provider' => $this->getSource(),
            'formId' => $this->getFormIdTagPrefix() . $formId,
        ];
        $properties = [
            'formName' => (string) ($config['formName'] ?? ($form->name ?? 'Form')),
            'submissionId' => $submissionId,
            'submittedAt' => $timestamp,
        ];

        if ($mode === 'custom_fields') {
            foreach ($this->extractMappedFieldValues($submission, $config) as $mapped) {
                $target = $mapped['target'] === 'properties' ? 'properties' : 'tags';
                if ($target === 'properties') {
                    $properties[$mapped['canonicalKey']] = $mapped['value'];
                } else {
                    $tags[$mapped['canonicalKey']] = $mapped['value'];
                }
            }
        }

        return \Burrow\Addons\Burrow\Services\Addon::api()->buildFormsSubmissionEvent($runtimeState, [
            'timestamp' => $timestamp,
            'submittedAt' => $timestamp,
            'source' => BURROW_EVENT_SOURCE,
            'tags' => $tags,
            'properties' => $properties,
        ]);
    }

    /**
     * @param array<string,mixed> $config
     * @return array<int,array{canonicalKey:string,target:string,value:mixed}>
     */
    private function extractMappedFieldValues(object $submission, array $config): array
    {
        $mapped = [];
        foreach ((array) ($config['fields'] ?? []) as $field) {
            if (!is_array($field)) {
                continue;
            }
            $handle = trim((string) ($field['handle'] ?? $field['externalFieldId'] ?? ''));
            $canonicalKey = trim((string) ($field['canonicalKey'] ?? $handle));
            if ($handle === '' || $canonicalKey === '') {
                continue;
            }
            if ($this->looksLikePii($handle, $canonicalKey)) {
                continue;
            }
            $value = $this->readSubmissionValue($submission, $handle);
            if ($value === null || $value === '') {
                continue;
            }
            $mapped[] = [
                'canonicalKey' => $canonicalKey,
                'target' => trim((string) ($field['target'] ?? 'tags')) === 'properties' ? 'properties' : 'tags',
                'value' => $value,
            ];
        }

        return $mapped;
    }

    private function extractFormId(object $form, object $submission): int
    {
        foreach ([$form, $submission] as $object) {
            foreach (['id', 'formId'] as $property) {
                if (isset($object->{$property}) && is_numeric($object->{$property})) {
                    return (int) $object->{$property};
                }
            }
        }

        return 0;
    }

    private function extractSubmissionId(object $submission): string
    {
        foreach (['id', 'submissionId'] as $property) {
            if (isset($submission->{$property})) {
                return (string) $submission->{$property};
            }
        }

        return '';
    }

    private function extractTimestamp(object $submission): string
    {
        foreach (['dateCreated', 'date_created', 'dateUpdated', 'date_updated'] as $property) {
            if (!empty($submission->{$property})) {
                $value = $submission->{$property};
                if ($value instanceof \DateTimeInterface) {
                    return $value->format('c');
                }
                $timestamp = strtotime((string) $value);

                return $timestamp ? gmdate('c', $timestamp) : gmdate('c');
            }
        }

        return gmdate('c');
    }

    private function readSubmissionValue(object $submission, string $handle): ?string
    {
        if (isset($submission->{$handle})) {
            return $this->stringifyValue($submission->{$handle});
        }
        if (method_exists($submission, 'getFieldValue')) {
            try {
                return $this->stringifyValue($submission->getFieldValue($handle));
            } catch (\Throwable) {
            }
        }

        return null;
    }

    private function stringifyValue(mixed $value): ?string
    {
        if (is_scalar($value)) {
            return (string) $value;
        }
        if (is_array($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR);
        }

        return null;
    }

    private function looksLikePii(string $handle, string $canonicalKey): bool
    {
        $haystack = strtolower($handle . ' ' . $canonicalKey);

        return str_contains($haystack, 'email')
            || str_contains($haystack, 'name')
            || str_contains($haystack, 'phone')
            || str_contains($haystack, 'address');
    }

    private function labelToCanonicalKey(string $label): string
    {
        $normalized = preg_replace('/[^a-z0-9]+/i', ' ', trim($label)) ?? '';
        $words = preg_split('/\s+/', strtolower(trim($normalized))) ?: [];
        $words = array_values(array_filter($words, static fn (string $word): bool => $word !== ''));
        if ($words === []) {
            return 'field';
        }

        $first = array_shift($words);
        if ($first === null) {
            return 'field';
        }

        $result = $first;
        foreach ($words as $word) {
            $result .= ucfirst($word);
        }

        return $result;
    }
}
