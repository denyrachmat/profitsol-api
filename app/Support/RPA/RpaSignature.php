<?php

namespace App\Support\RPA;

class RpaSignature
{
    public static function sign(string $key, string $timestamp, string $payload): string
    {
        return hash_hmac('sha256', $timestamp . '.' . $payload, $key);
    }

    public static function verify(string $key, string $timestamp, string $signature, string $payload, int $ttl = 300): bool
    {
        if ($key === '' || $timestamp === '' || $signature === '') {
            return false;
        }

        if (!ctype_digit($timestamp)) {
            return false;
        }

        $ttl = max(1, $ttl);
        if (abs(time() - (int) $timestamp) > $ttl) {
            return false;
        }

        $signature = strtolower(trim($signature));
        if (str_starts_with($signature, 'sha256=')) {
            $signature = substr($signature, 7);
        }

        return hash_equals(self::sign($key, $timestamp, $payload), $signature);
    }
}
