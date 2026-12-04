<?php

namespace App\Support\CMS;

final class SubmitConfigParser
{
    public const MODE_SYNC = 'sync';
    public const MODE_QUEUE = 'queue';

    public const EXECUTION_INHERIT = 'inherit';
    public const EXECUTION_SYNC = 'sync';
    public const EXECUTION_QUEUE = 'queue';

    public const ITERATION_WHOLE = 'whole';
    public const ITERATION_EACH = 'each';

    public const TYPE_API = 'api';
    public const TYPE_TICKETING = 'ticketing';

    private const MAX_ACTIONS_JSON_BYTES = 262144;
    private const MAX_ACTIONS = 200;
    private const MAX_ACTION_KEY_LENGTH = 100;
    private const MAX_SOURCE_FIELD_LENGTH = 50;

    public function parse(array $setup): array
    {
        $issues = [];
        $mode = $this->parseMode($setup['submitMode'] ?? null, $issues);
        $rawActions = $this->parseRawActions($setup['submitActions'] ?? [], $issues);
        $legacy = $rawActions === [];
        $legacyConflict = $rawActions !== [] && $this->hasLegacyConflict($setup);

        if ($legacyConflict) {
            $issues[] = [
                'code' => 'legacy_conflict',
                'message' => 'submitActions cannot be combined with legacy isAPI or isNotif. Approval is allowed and gates the actions.',
            ];
        }

        $actions = [];
        if (!$legacyConflict) {
            $seen = [];
            foreach ($rawActions as $index => $rawAction) {
                $action = $this->parseAction($rawAction, $index, $seen, $issues);
                if ($action === null) {
                    continue;
                }

                $action['effective_execution'] = $action['execution'] === self::EXECUTION_INHERIT
                    ? $mode
                    : $action['execution'];

                $actions[] = $action;
            }
        }

        return [
            'submit_mode' => $mode,
            'legacy' => $legacy,
            'legacy_conflict' => $legacyConflict,
            'actions' => $actions,
            'has_queue_actions' => $this->hasQueueActions($actions),
            'issues' => $issues,
        ];
    }

    private function parseMode(mixed $value, array &$issues): string
    {
        if ($value === null || $value === '') {
            return self::MODE_SYNC;
        }

        if (is_string($value)) {
            $candidate = strtolower(trim($value));
            if (in_array($candidate, [self::MODE_SYNC, self::MODE_QUEUE], true)) {
                return $candidate;
            }
        }

        $issues[] = [
            'code' => 'invalid_submit_mode',
            'message' => 'Invalid submitMode; falling back to sync.',
        ];

        return self::MODE_SYNC;
    }

    private function parseRawActions(mixed $value, array &$issues): array
    {
        if ($value === null || $value === '' || $value === []) {
            return [];
        }

        if (is_string($value)) {
            if (strlen($value) > self::MAX_ACTIONS_JSON_BYTES) {
                $issues[] = [
                    'code' => 'actions_too_large',
                    'message' => 'submitActions exceeds the maximum allowed size; queueing is disabled.',
                ];

                return [];
            }

            $decoded = json_decode($value, true);
            if (json_last_error() !== JSON_ERROR_NONE || !is_array($decoded)) {
                $issues[] = [
                    'code' => 'invalid_actions_json',
                    'message' => 'submitActions is not valid JSON; queueing is disabled.',
                ];

                return [];
            }

            $value = $decoded;
        }

        if (!is_array($value) || !array_is_list($value)) {
            $issues[] = [
                'code' => 'invalid_actions_shape',
                'message' => 'submitActions must be a list; queueing is disabled.',
            ];

            return [];
        }

        if (count($value) > self::MAX_ACTIONS) {
            $issues[] = [
                'code' => 'too_many_actions',
                'message' => 'submitActions has too many entries; queueing is disabled.',
            ];

            return [];
        }

        return $value;
    }

    private function parseAction(mixed $raw, int $index, array &$seen, array &$issues): ?array
    {
        if (!is_array($raw)) {
            $issues[] = [
                'code' => 'invalid_action',
                'message' => 'An action entry is not an object.',
            ];

            return null;
        }

        if (!$this->toBool($raw['enabled'] ?? true)) {
            return null;
        }

        $actionKey = $raw['action_key'] ?? null;
        if (!is_string($actionKey)) {
            $issues[] = [
                'code' => 'invalid_action_key',
                'message' => 'An action is missing a string action_key.',
            ];

            return null;
        }

        $actionKey = trim($actionKey);
        if ($actionKey === '' || strlen($actionKey) > self::MAX_ACTION_KEY_LENGTH) {
            $issues[] = [
                'code' => 'invalid_action_key',
                'message' => 'An action_key is empty or too long.',
            ];

            return null;
        }

        if (isset($seen[$actionKey])) {
            $issues[] = [
                'code' => 'duplicate_action_key',
                'message' => 'Duplicate action_key: ' . $actionKey,
            ];

            return null;
        }

        $type = strtolower(trim((string) ($raw['type'] ?? '')));
        if (!in_array($type, [self::TYPE_API, self::TYPE_TICKETING], true)) {
            $issues[] = [
                'code' => 'unsupported_action_type',
                'message' => 'Unsupported action type: ' . ($type === '' ? '(empty)' : $type),
            ];

            return null;
        }

        $execution = strtolower(trim((string) ($raw['execution'] ?? self::EXECUTION_INHERIT)));
        if (!in_array($execution, [self::EXECUTION_INHERIT, self::EXECUTION_SYNC, self::EXECUTION_QUEUE], true)) {
            $issues[] = [
                'code' => 'invalid_execution',
                'message' => 'Invalid execution for action ' . $actionKey . '.',
            ];

            return null;
        }

        $iteration = strtolower(trim((string) ($raw['iteration'] ?? self::ITERATION_WHOLE)));
        if (!in_array($iteration, [self::ITERATION_WHOLE, self::ITERATION_EACH], true)) {
            $issues[] = [
                'code' => 'invalid_iteration',
                'message' => 'Invalid iteration for action ' . $actionKey . '.',
            ];

            return null;
        }

        [$sourceFieldOk, $sourceField] = $this->parseSourceField($raw['source_field'] ?? null, $issues, $actionKey);
        if (!$sourceFieldOk) {
            return null;
        }

        $config = $raw['config'] ?? null;
        if (!is_array($config)) {
            $issues[] = [
                'code' => 'invalid_action_config',
                'message' => 'Action ' . $actionKey . ' is missing a valid config object.',
            ];

            return null;
        }

        if ($type === self::TYPE_API) {
            if (!$this->validateApiConfig($config, $issues, $actionKey)) {
                return null;
            }
        } elseif (!$this->validateTicketingConfig($config, $issues, $actionKey)) {
            return null;
        }

        $config['isDownload'] = $this->toBool($config['isDownload'] ?? false);
        $config['combine'] = $this->toBool($config['combine'] ?? false);
        $config['supports_idempotency'] = $this->toBool($config['supports_idempotency'] ?? false);

        if ($config['combine'] && !$config['isDownload']) {
            $issues[] = [
                'code' => 'invalid_combine',
                'message' => 'Action ' . $actionKey . ' must enable download before combining.',
            ];

            return null;
        }

        if ($config['combine'] && $iteration !== self::ITERATION_EACH) {
            $issues[] = [
                'code' => 'invalid_combine',
                'message' => 'Action ' . $actionKey . ' must use each iteration when combining downloads.',
            ];

            return null;
        }

        $seen[$actionKey] = true;

        return [
            'action_key' => $actionKey,
            'type' => $type,
            'source_field' => $sourceField,
            'execution' => $execution,
            'iteration' => $iteration,
            'config' => $config,
            'index' => $index,
        ];
    }

    private function parseSourceField(mixed $value, array &$issues, string $actionKey): array
    {
        if ($value === null || $value === '') {
            return [true, null];
        }

        if (is_string($value) || is_int($value)) {
            $candidate = trim((string) $value);
            if ($candidate === '') {
                return [true, null];
            }

            if (strlen($candidate) > self::MAX_SOURCE_FIELD_LENGTH) {
                $issues[] = [
                    'code' => 'invalid_source_field',
                    'message' => 'source_field is too long for action ' . $actionKey . '.',
                ];

                return [false, null];
            }

            return [true, $candidate];
        }

        $issues[] = [
            'code' => 'invalid_source_field',
            'message' => 'source_field must be a scalar value for action ' . $actionKey . '.',
        ];

        return [false, null];
    }

    private function validateTicketingConfig(array $config, array &$issues, string $actionKey): bool
    {
        $params = $config['params'] ?? [];

        if (!is_array($params) || !array_is_list($params)) {
            $issues[] = [
                'code' => 'invalid_ticketing_params',
                'message' => 'Action ' . $actionKey . ' params must be a list.',
            ];

            return false;
        }

        foreach ($params as $param) {
            if (!is_array($param)) {
                $issues[] = [
                    'code' => 'invalid_ticketing_params',
                    'message' => 'Action ' . $actionKey . ' has a non-object param entry.',
                ];

                return false;
            }

            $paramName = $param['param_name'] ?? null;
            if (!is_string($paramName) || trim($paramName) === '') {
                $issues[] = [
                    'code' => 'invalid_ticketing_params',
                    'message' => 'Action ' . $actionKey . ' has a param without param_name.',
                ];

                return false;
            }

            if (array_key_exists('param_type', $param) && $param['param_type'] !== null && !is_string($param['param_type'])) {
                $issues[] = [
                    'code' => 'invalid_ticketing_params',
                    'message' => 'Action ' . $actionKey . ' has a non-string param_type.',
                ];

                return false;
            }

            if (array_key_exists('form_id', $param) && $param['form_id'] !== null && !is_scalar($param['form_id'])) {
                $issues[] = [
                    'code' => 'invalid_ticketing_params',
                    'message' => 'Action ' . $actionKey . ' has a non-scalar form_id.',
                ];

                return false;
            }
        }

        return true;
    }

    private function validateApiConfig(array $config, array &$issues, string $actionKey): bool
    {
        $url = $config['apiUrl'] ?? null;
        if (!is_string($url) || trim($url) === '') {
            $issues[] = [
                'code' => 'invalid_api_url',
                'message' => 'Action ' . $actionKey . ' is missing apiUrl.',
            ];

            return false;
        }

        $scheme = strtolower((string) parse_url(trim($url), PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            $issues[] = [
                'code' => 'invalid_api_url',
                'message' => 'Action ' . $actionKey . ' apiUrl must use http or https.',
            ];

            return false;
        }

        $method = $config['method'] ?? null;
        if (!is_string($method) || trim($method) === '') {
            $issues[] = [
                'code' => 'invalid_api_method',
                'message' => 'Action ' . $actionKey . ' is missing method.',
            ];

            return false;
        }

        if (array_key_exists('headers', $config) && $config['headers'] !== null) {
            if (!is_string($config['headers'])) {
                $issues[] = [
                    'code' => 'invalid_api_headers',
                    'message' => 'Action ' . $actionKey . ' headers must be a JSON object string, empty, or null.',
                ];

                return false;
            }

            $rawHeaders = trim($config['headers']);
            if ($rawHeaders !== '') {
                $decodedHeaders = json_decode($rawHeaders);
                if (json_last_error() !== JSON_ERROR_NONE || !is_object($decodedHeaders)) {
                    $issues[] = [
                        'code' => 'invalid_api_headers',
                        'message' => 'Action ' . $actionKey . ' headers must be a valid JSON object.',
                    ];

                    return false;
                }
            }
        }

        $params = $config['params'] ?? [];
        if (!is_array($params) || !array_is_list($params)) {
            $issues[] = [
                'code' => 'invalid_api_params',
                'message' => 'Action ' . $actionKey . ' params must be a list.',
            ];

            return false;
        }

        foreach ($params as $param) {
            if (!is_array($param)) {
                $issues[] = [
                    'code' => 'invalid_api_params',
                    'message' => 'Action ' . $actionKey . ' has a non-object param entry.',
                ];

                return false;
            }

            $paramName = $param['param_name'] ?? null;
            if (!is_string($paramName) || trim($paramName) === '') {
                $issues[] = [
                    'code' => 'invalid_api_params',
                    'message' => 'Action ' . $actionKey . ' has a param without param_name.',
                ];

                return false;
            }

            if (array_key_exists('param_type', $param) && $param['param_type'] !== null && !is_string($param['param_type'])) {
                $issues[] = [
                    'code' => 'invalid_api_params',
                    'message' => 'Action ' . $actionKey . ' has a non-string param_type.',
                ];

                return false;
            }

            if (array_key_exists('form_id', $param) && $param['form_id'] !== null && !is_scalar($param['form_id'])) {
                $issues[] = [
                    'code' => 'invalid_api_params',
                    'message' => 'Action ' . $actionKey . ' has a non-scalar form_id.',
                ];

                return false;
            }
        }

        return true;
    }

    private function hasLegacyConflict(array $setup): bool
    {
        // Approval is intentionally allowed: submit actions are held until the
        // AMS approval completes (see FormController::storeAnswers/updateAMSMapping).
        foreach (['isAPI', 'isNotif'] as $key) {
            if ($this->toBool($setup[$key] ?? false)) {
                return true;
            }
        }

        return false;
    }

    private function hasQueueActions(array $actions): bool
    {
        foreach ($actions as $action) {
            if (($action['effective_execution'] ?? null) === self::EXECUTION_QUEUE) {
                return true;
            }
        }

        return false;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return $value != 0;
        }

        if (is_string($value)) {
            $candidate = strtolower(trim($value));
            if (in_array($candidate, ['1', 'true', 'yes', 'on'], true)) {
                return true;
            }
            if (in_array($candidate, ['', '0', 'false', 'no', 'off'], true)) {
                return false;
            }
        }

        return false;
    }
}
