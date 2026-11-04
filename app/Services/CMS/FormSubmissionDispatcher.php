<?php

namespace App\Services\CMS;

use App\Support\CMS\FormAnswerValueNormalizer;
use App\Support\CMS\SubmitConfigParser;

final class FormSubmissionDispatcher
{
    public const IDEMPOTENCY_PREFIX = 'cms-form';

    public function __construct(
        private ?SubmitConfigParser $parser = null,
        private ?FormAnswerValueNormalizer $normalizer = null
    ) {
    }

    public function plan(array $setup, array $context): array
    {
        $parser = $this->parser ?? new SubmitConfigParser();
        $normalizer = $this->normalizer ?? new FormAnswerValueNormalizer();
        $parsed = $parser->parse($setup);

        if (count($parsed['actions']) === 0) {
            return [
                'engine' => 'legacy',
                'parent' => null,
                'items' => [],
                'actions' => [],
                'issues' => $parsed['issues'],
            ];
        }

        $cfmId = (int) ($context['cfm_id'] ?? 0);
        $cfaudBatch = (int) ($context['cfaud_batch'] ?? 0);
        $username = $context['username'] ?? null;
        $userId = $context['user_id'] ?? $username;
        $answers = $context['answers'] ?? [];

        $identity = hash(
            'sha256',
            $cfmId . '|' . strtolower(trim((string) $username)) . '|' . $cfaudBatch
        );

        $items = [];

        foreach ($parsed['actions'] as $action) {
            $sourceField = $action['source_field'];
            $sourceValue = $this->resolveSource($answers, $sourceField);
            $isEach = $action['iteration'] === FormAnswerValueNormalizer::ITERATION_EACH;

            if ($isEach) {
                $values = $normalizer->items($sourceValue);
            } else {
                $wholeValue = $normalizer->whole($sourceValue);
                $values = $this->isEmptyWhole($wholeValue) ? [] : [$wholeValue];
            }

            $itemCount = count($values);

            foreach ($values as $index => $value) {
                $valueHash = $normalizer->hash($value);
                $idempotencyInput = implode(':', [
                    self::IDEMPOTENCY_PREFIX,
                    $identity,
                    $action['action_key'],
                    $sourceField ?? '',
                    (string) $index,
                    $valueHash,
                ]);

                $items[] = [
                    'action_key' => $action['action_key'],
                    'action_type' => $action['type'],
                    'source_field' => $sourceField,
                    'iteration_mode' => $action['iteration'],
                    'item_index' => $index,
                    'item_count' => $itemCount,
                    'item_reference' => null,
                    'value_snapshot' => $normalizer->safeSnapshot($value),
                    'value_hash' => $valueHash,
                    'idempotency_input' => $idempotencyInput,
                    'idempotency_key' => hash('sha256', $idempotencyInput),
                    'effective_execution' => $action['effective_execution'],
                    'status' => 'pending',
                ];
            }
        }

        return [
            'engine' => 'cms',
            'parent' => [
                'submission_key' => $context['submission_key'] ?? null,
                'submission_identity_key' => $identity,
                'cfm_id' => $cfmId,
                'cfaud_batch' => $cfaudBatch,
                'username' => $username,
                'user_id' => $userId,
                'status' => count($items) > 0 ? 'pending' : 'success',
                'submit_mode' => $parsed['submit_mode'],
                'total_items' => count($items),
                'completed_items' => 0,
                'failed_items' => 0,
            ],
            'items' => $items,
            'actions' => $parsed['actions'],
            'issues' => $parsed['issues'],
        ];
    }

    private function isEmptyWhole(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return true;
        }

        if (is_array($value) && $value === []) {
            return true;
        }

        if ($value instanceof \Countable && count($value) === 0) {
            return true;
        }

        return false;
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
