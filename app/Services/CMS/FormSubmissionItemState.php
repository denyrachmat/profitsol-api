<?php

namespace App\Services\CMS;

use DateTimeInterface;

final class FormSubmissionItemState
{
    public const STALE_SECONDS = 180;

    public const BACKOFF_SECONDS = [10, 30, 60, 120, 300];

    public function isClaimable(array $item, ?DateTimeInterface $now = null, int $staleSeconds = self::STALE_SECONDS): bool
    {
        $status = (string) ($item['status'] ?? '');

        if (in_array($status, ['pending', 'retrying'], true)) {
            return true;
        }

        if ($status !== 'processing') {
            return false;
        }

        $lockedAt = $item['locked_at'] ?? null;
        if ($lockedAt === null) {
            return true;
        }

        $locked = $lockedAt instanceof DateTimeInterface
            ? $lockedAt
            : new \DateTimeImmutable((string) $lockedAt);

        $now = $now ?? new \DateTimeImmutable();

        return $locked->getTimestamp() <= $now->getTimestamp() - $staleSeconds;
    }

    public function shouldRetry(int $attempts, int $tries, bool $retryable): bool
    {
        return $retryable && $attempts < $tries;
    }

    public function backoffForAttempt(int $attempts): int
    {
        $index = max(0, min(count(self::BACKOFF_SECONDS) - 1, $attempts - 1));

        return self::BACKOFF_SECONDS[$index];
    }

    public function parentStatus(array $statuses, string $existingStatus = 'pending'): array
    {
        $total = count($statuses);
        $success = 0;
        $failed = 0;
        $active = 0;

        foreach ($statuses as $status) {
            $status = (string) $status;

            if ($status === 'success') {
                $success++;
            } elseif ($status === 'failed') {
                $failed++;
            } elseif (in_array($status, ['pending', 'processing', 'retrying'], true)) {
                $active++;
            }
        }

        if ($existingStatus === 'failed') {
            $status = 'failed';
        } elseif ($total === 0) {
            $status = 'success';
        } elseif ($success === $total) {
            $status = 'success';
        } elseif ($failed === $total) {
            $status = 'failed';
        } elseif ($active > 0) {
            $status = 'processing';
        } elseif ($success > 0 && $failed > 0) {
            $status = 'partial';
        } else {
            $status = 'pending';
        }

        return [
            'status' => $status,
            'total_items' => $total,
            'completed_items' => $success,
            'failed_items' => $failed,
        ];
    }
}
