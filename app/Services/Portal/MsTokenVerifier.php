<?php

namespace App\Services\Portal;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\Core\JWK;
use Jose\Component\Core\JWKSet;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSVerifier;
use Jose\Component\Signature\Serializer\CompactSerializer;
use Jose\Component\Signature\Serializer\JWSSerializerManager;
use RuntimeException;

/**
 * Verifies a Microsoft Entra ID (v2.0) ID token: RS256 signature against the
 * tenant JWKS, plus exp/nbf/aud/iss. Fails closed on any problem.
 */
class MsTokenVerifier
{
    private const CLOCK_SKEW = 300;

    /**
     * @return array<string, mixed> verified claims
     *
     * @throws RuntimeException when the token cannot be verified
     */
    public function verify(string $idToken): array
    {
        $clientId = (string) config('ms_auth.client_id');
        $tenant = (string) config('ms_auth.tenant');

        // Without client id + tenant no token can be verified: fail closed.
        if ($clientId === '' || $tenant === '') {
            throw new RuntimeException('Microsoft login is not configured.');
        }

        if ($idToken === '') {
            throw new RuntimeException('Missing ID token.');
        }

        try {
            $serializer = new JWSSerializerManager([new CompactSerializer()]);
            $jws = $serializer->unserialize($idToken);
        } catch (\Throwable $e) {
            throw new RuntimeException('Malformed ID token.', 0, $e);
        }

        if ($jws->countSignatures() !== 1) {
            throw new RuntimeException('Unexpected number of signatures.');
        }

        $header = $jws->getSignature(0)->getProtectedHeader();

        // RS256 only: alg=none and every other algorithm is rejected.
        if (($header['alg'] ?? null) !== 'RS256') {
            throw new RuntimeException('Unsupported algorithm.');
        }

        $kid = isset($header['kid']) && is_string($header['kid']) && $header['kid'] !== ''
            ? $header['kid']
            : null;

        $verifier = new JWSVerifier(new AlgorithmManager([new RS256()]));

        if ($verifier->verifyWithKeySet($jws, $this->keySet($kid), 0) !== true) {
            throw new RuntimeException('Invalid signature.');
        }

        $claims = json_decode((string) $jws->getPayload(), true);
        if (!is_array($claims)) {
            throw new RuntimeException('Malformed claims.');
        }

        $this->assertClaims($claims, $clientId, $tenant);

        return $claims;
    }

    /**
     * @param array<string, mixed> $claims
     */
    private function assertClaims(array $claims, string $clientId, string $tenant): void
    {
        $now = time();

        if (!isset($claims['exp']) || !is_numeric($claims['exp']) || (int) $claims['exp'] <= $now) {
            throw new RuntimeException('Token expired.');
        }

        if (isset($claims['nbf']) && (!is_numeric($claims['nbf']) || (int) $claims['nbf'] > $now + self::CLOCK_SKEW)) {
            throw new RuntimeException('Token not yet valid.');
        }

        $aud = $claims['aud'] ?? null;
        $audiences = is_array($aud) ? $aud : [$aud];
        if (!in_array($clientId, $audiences, true)) {
            throw new RuntimeException('Invalid audience.');
        }

        $iss = $claims['iss'] ?? null;
        if (!is_string($iss) || $iss === '') {
            throw new RuntimeException('Missing issuer.');
        }

        if (strcasecmp($tenant, 'organizations') === 0) {
            // Any tenant accepted, but the issuer must name the token's own tid.
            $tid = $claims['tid'] ?? null;
            if (
                !is_string($tid) || $tid === ''
                || strcasecmp($iss, 'https://login.microsoftonline.com/' . $tid . '/v2.0') !== 0
            ) {
                throw new RuntimeException('Invalid issuer.');
            }
        } elseif (strcasecmp($iss, 'https://login.microsoftonline.com/' . $tenant . '/v2.0') !== 0) {
            throw new RuntimeException('Invalid issuer.');
        }
    }

    /**
     * Cached JWKS, narrowed to the RSA signing key with the token's kid.
     */
    private function keySet(?string $kid): JWKSet
    {
        $url = (string) config('ms_auth.jwks_url');
        $ttl = (int) config('ms_auth.cache_ttl', 86400);

        // A failed fetch throws out of the closure, so nothing is cached; the
        // caller sees an error and the login is rejected (fail closed).
        $body = Cache::remember('ms_auth.jwks:' . md5($url), max(60, $ttl), function () use ($url) {
            $response = Http::timeout(5)->get($url);

            if (!$response->successful()) {
                throw new RuntimeException('JWKS fetch failed: HTTP ' . $response->status());
            }

            $json = (string) $response->body();
            $decoded = json_decode($json, true);

            if (!is_array($decoded) || empty($decoded['keys']) || !is_array($decoded['keys'])) {
                throw new RuntimeException('JWKS fetch failed: invalid payload.');
            }

            return $json;
        });

        $keys = json_decode((string) $body, true)['keys'] ?? [];

        $jwkObjects = [];
        foreach ($keys as $key) {
            if (!is_array($key) || ($key['kty'] ?? null) !== 'RSA') {
                continue;
            }
            if (isset($key['use']) && $key['use'] !== 'sig') {
                continue;
            }
            if ($kid !== null && ($key['kid'] ?? null) !== $kid) {
                continue;
            }
            $jwkObjects[] = new JWK($key);
        }

        if ($jwkObjects === []) {
            throw new RuntimeException('No matching signing key.');
        }

        return new JWKSet($jwkObjects);
    }
}
