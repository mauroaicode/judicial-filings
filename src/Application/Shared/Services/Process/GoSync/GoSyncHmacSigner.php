<?php

declare(strict_types=1);

namespace Src\Application\Shared\Services\Process\GoSync;

/**
 * Constant-time HMAC-SHA256 signer/verifier matching Go's internal/contract.SignPayload/VerifyPayload.
 */
final readonly class GoSyncHmacSigner
{
    public function secret(): string
    {
        return (string) config('judicial-sync.go_engine.hmac_secret', '');
    }

    public function sign(string $payload): string
    {
        $secret = $this->secret();
        if ($secret === '') {
            return '';
        }

        return hash_hmac('sha256', $payload, $secret);
    }

    public function verify(string $payload, ?string $signature): bool
    {
        $secret = $this->secret();
        if ($secret === '') {
            return true;
        }

        if ($signature === null || $signature === '') {
            return false;
        }

        $expected = hash_hmac('sha256', $payload, $secret);

        return hash_equals($expected, $signature);
    }
}
