<?php

namespace Tests\Unit\RPA;

use App\Models\PORTAL\PortalRPAMaster;
use App\Services\RPA\RpaBridgeClient;
use Tests\TestCase;

class RpaBridgeClientTest extends TestCase
{
    public function test_placeholder_master_host_falls_back_to_config_url(): void
    {
        config(['rpa.url' => 'http://192.168.100.32:5000/run-robot']);
        $master = new PortalRPAMaster(['prm_host' => 'localhost', 'prm_port' => null]);
        $client = new RpaBridgeClient();

        $this->assertSame('http://192.168.100.32:5000/run-robot', $client->resolveEndpoint($master));
        $this->assertSame('http://192.168.100.32:5000/run-robot', $client->resolveEndpoint(null));
    }

    public function test_master_host_and_port_override_config_url(): void
    {
        config(['rpa.url' => 'http://127.0.0.1:5000/run-robot', 'rpa.bridge_port' => 5000]);
        $client = new RpaBridgeClient();

        $master = new PortalRPAMaster(['prm_host' => '10.0.0.25', 'prm_port' => '5055']);
        $this->assertSame('http://10.0.0.25:5055/run-robot', $client->resolveEndpoint($master));

        $masterNoPort = new PortalRPAMaster(['prm_host' => '10.0.0.25', 'prm_port' => null]);
        $this->assertSame('http://10.0.0.25:5000/run-robot', $client->resolveEndpoint($masterNoPort));
    }

    public function test_full_url_host_is_used_as_is_or_with_endpoint_path(): void
    {
        $client = new RpaBridgeClient();

        $full = new PortalRPAMaster(['prm_host' => 'http://robot.local:5000/run-robot']);
        $this->assertSame('http://robot.local:5000/run-robot', $client->resolveEndpoint($full));

        $base = new PortalRPAMaster(['prm_host' => 'https://robot.local']);
        $this->assertSame('https://robot.local/run-robot', $client->resolveEndpoint($base));
    }

    public function test_build_payload_injects_history_id_into_params(): void
    {
        $client = new RpaBridgeClient();

        $payload = $client->buildPayload(json_encode([
            'params' => ['po' => '123', 'id' => 'old'],
            'meta' => ['x' => 1],
        ]), 42);

        $this->assertSame(42, $payload['params']['id']);
        $this->assertSame('123', $payload['params']['po']);
        $this->assertSame(1, $payload['meta']['x']);
    }

    public function test_build_payload_wraps_invalid_json(): void
    {
        $client = new RpaBridgeClient();
        $payload = $client->buildPayload('not-json', 7);

        $this->assertSame(7, $payload['params']['id']);
    }

    public function test_interpret_accepted_response_stays_running(): void
    {
        $client = new RpaBridgeClient();

        $result = $client->interpret([
            'status' => 202,
            'body' => ['accepted' => true, 'run_id' => 'run-1'],
            'raw' => '{"accepted":true,"run_id":"run-1"}',
        ]);

        $this->assertSame(1, $result['flag']);
        $this->assertSame('run-1', $result['run_id']);
    }

    public function test_interpret_success_and_failure_bodies(): void
    {
        $client = new RpaBridgeClient();

        $success = $client->interpret([
            'status' => 200,
            'body' => ['status' => 'success', 'result' => ['rows' => 3]],
            'raw' => '{"status":"success","result":{"rows":3}}',
        ]);
        $this->assertSame(2, $success['flag']);
        $this->assertSame('{"rows":3}', $success['result']);

        $failed = $client->interpret([
            'status' => 200,
            'body' => ['status' => 'failed', 'error' => 'boom'],
            'raw' => '{"status":"failed","error":"boom"}',
        ]);
        $this->assertSame(3, $failed['flag']);
    }
}
