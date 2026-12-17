<?php

namespace App\Services\RPA;

use App\Models\PORTAL\PortalRPAMaster;
use App\Models\PORTAL\PortalRPAHist;
use GuzzleHttp\Client;
use RuntimeException;

class RpaBridgeClient
{
    public const STATUS_SUCCESS = PortalRPAHist::FLAG_SUCCESS;
    public const STATUS_FAILED = PortalRPAHist::FLAG_FAILED;
    public const STATUS_RUNNING = PortalRPAHist::FLAG_RUNNING;

    /**
     * Resolve the POST /run-robot endpoint for a master record.
     * Placeholder hosts (empty/localhost/127.0.0.1) fall back to config('rpa.url')
     * to preserve the legacy single-bridge setup.
     */
    public function resolveEndpoint(?PortalRPAMaster $master = null): string
    {
        $configUrl = trim((string) config('rpa.url', ''));
        $path = '/' . ltrim((string) config('rpa.endpoint_path', '/run-robot'), '/');

        $host = trim((string) optional($master)->prm_host);
        $port = trim((string) optional($master)->prm_port);

        $placeholderHost = $host === '' || in_array(strtolower($host), ['localhost', '127.0.0.1', '::1'], true);

        if ($placeholderHost) {
            if ($configUrl !== '') {
                return $configUrl;
            }
            $host = '127.0.0.1';
        }

        if (preg_match('#^https?://#i', $host)) {
            $base = rtrim($host, '/');
            if (preg_match('#/run-robot$#i', $base)) {
                return $base;
            }

            if ($port !== '' && !preg_match('#^https?://[^/]+:\d+#i', $base)) {
                $parts = parse_url($base);
                if (!empty($parts['scheme']) && !empty($parts['host'])) {
                    $base = $parts['scheme'] . '://' . $parts['host'] . ':' . $port . (isset($parts['path']) ? rtrim($parts['path'], '/') : '');
                }
            }

            return $base . $path;
        }

        $port = $port !== '' ? $port : (string) config('rpa.bridge_port', 5000);

        return sprintf('http://%s:%s%s', $host, $port, $path);
    }

    /**
     * Build the JSON payload forwarded to the bridge.
     * Keeps legacy behavior: params.id is injected when a params object exists.
     */
    public function buildPayload(?string $commandJson, int $historyId): array
    {
        $decoded = json_decode((string) $commandJson, true);

        if (!is_array($decoded)) {
            $decoded = ['params' => []];
        }

        if (isset($decoded['params']) && is_array($decoded['params'])) {
            $decoded['params']['id'] = $historyId;
        }

        return $decoded;
    }

    /**
     * Send the job to the bridge. Throws on transport or non-2xx errors.
     *
     * @return array{status:int, body:mixed, raw:string, endpoint:string}
     */
    public function send(PortalRPAHist $hist, PortalRPAMaster $master, int $attempt = 1): array
    {
        $endpoint = $this->resolveEndpoint($master);
        $payload = $this->buildPayload($hist->prh_command, (int) $hist->id);

        $headers = [
            'Accept' => 'application/json',
            'X-RPA-Job-Id' => (string) $hist->id,
            'X-RPA-Attempt' => (string) max(1, $attempt),
        ];

        $robotName = trim((string) ($hist->prh_robotnm ?: $master->prm_name));
        if ($robotName !== '') {
            $headers['X-RPA-Robot'] = $robotName;
        }

        $bridgeKey = (string) config('rpa.bridge_key', '');
        if ($bridgeKey !== '') {
            $headers['X-RPA-Key'] = $bridgeKey;
        }

        $client = new Client([
            'timeout' => max(1, (int) config('rpa.timeout', 60)),
            'connect_timeout' => max(1, (int) config('rpa.connect_timeout', 5)),
            'http_errors' => false,
        ]);

        $response = $client->post($endpoint, [
            'json' => $payload,
            'headers' => $headers,
        ]);

        $status = $response->getStatusCode();
        $raw = (string) $response->getBody();

        if ($status < 200 || $status >= 300) {
            throw new RuntimeException(
                'RPA bridge responded HTTP ' . $status . ': ' . substr($raw, 0, 500)
            );
        }

        $body = json_decode($raw, true);

        return [
            'status' => $status,
            'body' => is_array($body) ? $body : $raw,
            'raw' => $raw,
            'endpoint' => $endpoint,
        ];
    }

    /**
     * Interpret a bridge response into a history flag plus optional result/run id.
     * 2xx with an "accepted/running" style response means the bridge will call back later.
     *
     * @return array{flag:int, result:?string, run_id:?string}
     */
    public function interpret(array $response): array
    {
        $body = $response['body'] ?? null;
        $raw = (string) ($response['raw'] ?? '');
        $flag = self::STATUS_RUNNING;
        $result = $raw !== '' ? $raw : null;
        $runId = null;

        if (is_array($body)) {
            $runId = $body['run_id'] ?? data_get($body, 'data.run_id');
            $runId = is_scalar($runId) ? (string) $runId : null;

            $rawStatus = $body['status'] ?? $body['state'] ?? null;
            if ($rawStatus === null && isset($body['prh_flag']) && is_numeric($body['prh_flag'])) {
                $rawStatus = (string) $body['prh_flag'];
            }

            $status = $rawStatus !== null ? strtolower(trim((string) $rawStatus)) : '';

            if (in_array($status, ['success', 'succeeded', 'completed', 'complete', 'done', 'ok', '2'], true)
                || (($body['success'] ?? null) === true && $status === '')) {
                $flag = self::STATUS_SUCCESS;
            } elseif (in_array($status, ['failed', 'failure', 'error', 'errored', '3'], true)
                || (($body['success'] ?? null) === false && $status === '')) {
                $flag = self::STATUS_FAILED;
            }

            $candidateResult = $body['result'] ?? $body['message'] ?? null;
            if ($candidateResult !== null) {
                $result = is_scalar($candidateResult) ? (string) $candidateResult : json_encode($candidateResult);
            }
        }

        return [
            'flag' => $flag,
            'result' => $result,
            'run_id' => $runId,
        ];
    }
}
