<?php

namespace App\Support\CMS;

final class ActionParamResolver
{
    public const ITERATION_WHOLE = 'whole';
    public const ITERATION_EACH = 'each';

    public function resolve(array $params, array $context): array
    {
        $sourceField = $this->normalizeFieldId($context['source_field'] ?? null);
        $iteration = ($context['iteration'] ?? self::ITERATION_WHOLE) === self::ITERATION_EACH
            ? self::ITERATION_EACH
            : self::ITERATION_WHOLE;
        $answers = $context['answers'] ?? [];

        $resolved = [];

        foreach ($params as $param) {
            if (!is_array($param)) {
                continue;
            }

            $paramName = $param['param_name'] ?? null;
            if (!is_string($paramName) || trim($paramName) === '') {
                continue;
            }

            $formId = $this->normalizeFieldId($param['form_id'] ?? null);

            if ($formId !== null && $sourceField !== null && $formId === $sourceField) {
                $value = $iteration === self::ITERATION_EACH
                    ? ($context['item_value'] ?? null)
                    : ($context['whole_value'] ?? null);
            } elseif ($formId !== null) {
                $value = $this->resolveFromAnswers($answers, $formId);
            } else {
                $value = null;
            }

            // A bound field that was left blank falls back to the configured
            // default. Choosing a form field should not silently discard the
            // default when the user does not fill it in.
            if ($this->isBlank($value)) {
                $value = $param['default_value'] ?? $param['param_default'] ?? null;
            }

            $resolved[$paramName] = $this->cast($value, $param['param_type'] ?? 'text');
        }

        return $resolved;
    }

    private function resolveFromAnswers(mixed $answers, string $formId): mixed
    {
        if (is_array($answers)) {
            if (array_key_exists($formId, $answers)) {
                return $answers[$formId];
            }

            $numeric = $this->normalizeFieldId($formId);
            if ($numeric !== null && array_key_exists($numeric, $answers)) {
                return $answers[$numeric];
            }

            return null;
        }

        if (is_callable($answers)) {
            return $answers($formId);
        }

        return null;
    }

    /**
     * Empty values (unanswered fields, cleared inputs, unselected lists) must
     * be treated as "not provided" so a configured default can apply.
     */
    private function isBlank(mixed $value): bool
    {
        if ($value === null) {
            return true;
        }

        if (is_string($value)) {
            return trim($value) === '';
        }

        if (is_array($value)) {
            return $value === [];
        }

        if ($value instanceof \Countable) {
            return count($value) === 0;
        }

        return false;
    }

    private function normalizeFieldId(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_string($value) || is_int($value)) {
            $candidate = trim((string) $value);

            return $candidate === '' ? null : $candidate;
        }

        return null;
    }

    private function cast(mixed $value, mixed $type): mixed
    {
        $type = strtolower(trim((string) $type));

        switch ($type) {
            case 'json':
            case 'array':
            case 'object':
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE) {
                        return $decoded;
                    }
                }

                return $value;

            case 'int':
            case 'integer':
                return is_numeric($value) ? (int) $value : $value;

            case 'float':
            case 'double':
            case 'decimal':
            case 'number':
                return is_numeric($value) ? (float) $value : $value;

            case 'bool':
            case 'boolean':
                if (is_bool($value) || !is_scalar($value)) {
                    return $value;
                }

                $bool = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);

                return $bool === null ? $value : $bool;

            case 'date':
                return $value;

            case 'text':
            default:
                if (is_string($value)) {
                    $decoded = json_decode($value, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                        return $decoded;
                    }
                }

                return $value;
        }
    }
}
