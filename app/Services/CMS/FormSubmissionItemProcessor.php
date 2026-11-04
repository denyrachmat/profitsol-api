<?php

namespace App\Services\CMS;

use App\Services\CMS\Actions\ApiAction;
use App\Support\CMS\FormAnswerValueNormalizer;

final class FormSubmissionItemProcessor
{
    public function __construct(
        private ?FormAnswerValueNormalizer $normalizer = null,
        private ?ApiAction $apiAction = null
    ) {
    }

    public function process(array $action, array $item, array $context = []): array
    {
        $normalizer = $this->normalizer ?? new FormAnswerValueNormalizer();
        $apiAction = $this->apiAction ?? new ApiAction();

        $answers = $context['answers'] ?? [];
        $sourceField = $item['source_field'] ?? null;
        $iteration = (($item['iteration_mode'] ?? 'whole') === FormAnswerValueNormalizer::ITERATION_EACH)
            ? FormAnswerValueNormalizer::ITERATION_EACH
            : FormAnswerValueNormalizer::ITERATION_WHOLE;

        $sourceValue = $this->resolveSource($answers, $sourceField);

        if ($iteration === FormAnswerValueNormalizer::ITERATION_EACH) {
            $values = $normalizer->items($sourceValue);
            $value = $values[(int) ($item['item_index'] ?? 0)] ?? null;
        } else {
            $value = $normalizer->whole($sourceValue);
        }

        $valueHash = $normalizer->hash($value);
        $expectedHash = (string) ($item['value_hash'] ?? '');

        $base = [
            'action_key' => $item['action_key'] ?? null,
            'action_type' => $item['action_type'] ?? ($action['type'] ?? null),
            'effective_execution' => $item['effective_execution'] ?? ($action['effective_execution'] ?? null),
        ];

        if ($expectedHash !== '' && !hash_equals($expectedHash, $valueHash)) {
            return $base + [
                'status' => 'conflict',
                'error' => 'value_hash_mismatch',
            ];
        }

        $actionType = (string) ($item['action_type'] ?? ($action['type'] ?? ''));
        if ($actionType !== 'api') {
            return $base + [
                'status' => 'skipped',
                'error' => 'unsupported_action_type',
            ];
        }

        $request = $apiAction->buildRequest($action['config'] ?? [], [
            'source_field' => $sourceField,
            'iteration' => $iteration,
            'item_value' => $value,
            'whole_value' => $normalizer->whole($sourceValue),
            'answers' => $answers,
            'idempotency_key' => $item['idempotency_key'] ?? null,
        ]);

        return $base + [
            'status' => 'planned',
            'request' => $request,
        ];
    }

    private function resolveSource(mixed $answers, mixed $sourceField): mixed
    {
        if ($sourceField === null || $sourceField === '') {
            return null;
        }

        $field = (string) $sourceField;

        if (is_array($answers)) {
            return array_key_exists($field, $answers) ? $answers[$field] : null;
        }

        if (is_callable($answers)) {
            return $answers($field);
        }

        return null;
    }
}
