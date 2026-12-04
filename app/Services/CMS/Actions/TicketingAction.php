<?php

namespace App\Services\CMS\Actions;

use App\Support\CMS\ActionParamResolver;

final class TicketingAction
{
    public function __construct(private ?ActionParamResolver $resolver = null)
    {
    }

    public function buildRequest(array $config, array $context): array
    {
        $resolver = $this->resolver ?? new ActionParamResolver();
        $params = $resolver->resolve($config['params'] ?? [], $context);
        $params = $this->mapValues($params, $config['value_maps'] ?? []);

        return [
            'type' => 'ticketing',
            'idempotency_key' => $context['idempotency_key'] ?? null,
            'payload' => array_merge([
                'tktt_channel' => 'cms',
                'tktt_source' => 'cms',
                'tktt_source_ref' => $context['idempotency_key'] ?? null,
            ], $params),
        ];
    }

    private function mapValues(array $params, mixed $maps): array
    {
        if (!is_array($maps)) {
            return $params;
        }

        foreach (['tktt_category', 'tktt_priority'] as $field) {
            $map = $maps[$field] ?? null;

            if (!is_array($map) || !array_key_exists($field, $params)) {
                continue;
            }

            $value = trim((string) $params[$field]);

            if ($value === '') {
                continue;
            }

            if (array_key_exists($value, $map)) {
                $params[$field] = $map[$value];
                continue;
            }

            $lower = strtolower($value);

            foreach ($map as $source => $target) {
                if (strtolower(trim((string) $source)) === $lower) {
                    $params[$field] = $target;
                    break;
                }
            }
        }

        return $params;
    }
}
