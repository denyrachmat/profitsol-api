<?php

namespace Tests\Unit\RPA;

use App\Support\RPA\RpaSignature;
use Tests\TestCase;

class RpaSignatureTest extends TestCase
{
    public function test_valid_signature_is_accepted(): void
    {
        $key = 'secret-key';
        $timestamp = (string) time();
        $payload = '{"status":"success","result":"ok"}';
        $signature = RpaSignature::sign($key, $timestamp, $payload);

        $this->assertTrue(RpaSignature::verify($key, $timestamp, $signature, $payload, 300));
        $this->assertTrue(RpaSignature::verify($key, $timestamp, 'sha256=' . $signature, $payload, 300));
    }

    public function test_tampered_payload_or_wrong_key_is_rejected(): void
    {
        $timestamp = (string) time();
        $payload = '{"status":"success"}';
        $signature = RpaSignature::sign('secret-key', $timestamp, $payload);

        $this->assertFalse(RpaSignature::verify('secret-key', $timestamp, $signature, '{"status":"failed"}', 300));
        $this->assertFalse(RpaSignature::verify('other-key', $timestamp, $signature, $payload, 300));
    }

    public function test_expired_or_missing_timestamp_is_rejected(): void
    {
        $key = 'secret-key';
        $oldTimestamp = (string) (time() - 1000);
        $signature = RpaSignature::sign($key, $oldTimestamp, 'payload');

        $this->assertFalse(RpaSignature::verify($key, $oldTimestamp, $signature, 'payload', 300));
        $this->assertFalse(RpaSignature::verify($key, '', $signature, 'payload', 300));
        $this->assertFalse(RpaSignature::verify($key, 'not-a-timestamp', $signature, 'payload', 300));
    }
}
