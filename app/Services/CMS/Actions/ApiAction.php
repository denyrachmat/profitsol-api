<?php

namespace App\Services\CMS\Actions;

use App\Support\CMS\ActionParamResolver;

final class ApiAction
{
    public function __construct(private ?ActionParamResolver $resolver = null)
    {
    }

    public function buildRequest(array $config, array $context): array
    {
        $resolver = $this->resolver ?? new ActionParamResolver();
        $headers = [];

        $rawHeaders = $config['headers'] ?? null;
        if (is_string($rawHeaders) && trim($rawHeaders) !== '') {
            $decoded = json_decode($rawHeaders, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
                $headers = $decoded;
            }
        }

        return [
            'apiUrl' => $config['apiUrl'] ?? null,
            'method' => $config['method'] ?? null,
            'headers' => $headers,
            'isDownload' => (bool) ($config['isDownload'] ?? false),
            'supports_idempotency' => (bool) ($config['supports_idempotency'] ?? false),
            'idempotency_key' => $context['idempotency_key'] ?? null,
            'params' => $resolver->resolve($config['params'] ?? [], $context),
        ];
    }
}
