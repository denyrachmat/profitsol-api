<?php

namespace App\Services\PROMASYS;

use InvalidArgumentException;
use RuntimeException;

class KbRankService
{
    public const WIDTH = 12;
    public const GAP = 1000;

    public function rankForAppend(?string $lastRank): string
    {
        if ($lastRank === null || trim($lastRank) === '') {
            return $this->format(self::GAP);
        }

        return $this->format($this->parse($lastRank) + self::GAP);
    }

    public function rankBetween(?string $beforeRank, ?string $afterRank): string
    {
        $before = ($beforeRank === null || trim($beforeRank) === '') ? null : $this->parse($beforeRank);
        $after = ($afterRank === null || trim($afterRank) === '') ? null : $this->parse($afterRank);

        if ($before === null && $after === null) {
            return $this->format(self::GAP);
        }

        if ($before === null) {
            $candidate = $after - self::GAP;
            if ($candidate < 1) {
                $candidate = intdiv($after, 2);
            }
            if ($candidate < 1 || $candidate >= $after) {
                throw new RuntimeException('RANK_SPACE_EXHAUSTED');
            }

            return $this->format($candidate);
        }

        if ($after === null) {
            return $this->format($before + self::GAP);
        }

        if ($before >= $after) {
            throw new RuntimeException('RANK_ORDER_INVALID');
        }

        $mid = intdiv($before + $after, 2);
        if ($mid <= $before || $mid >= $after) {
            throw new RuntimeException('RANK_SPACE_EXHAUSTED');
        }

        return $this->format($mid);
    }

    public function rebalance(int $count, int $gap = self::GAP): array
    {
        if ($count < 0) {
            throw new InvalidArgumentException('Count cannot be negative.');
        }

        $gap = max(1, $gap);
        $ranks = [];

        for ($i = 1; $i <= $count; $i++) {
            $ranks[] = $this->format($i * $gap);
        }

        return $ranks;
    }

    public function format(int $value): string
    {
        if ($value < 0) {
            throw new InvalidArgumentException('Rank value cannot be negative.');
        }

        $formatted = str_pad((string) $value, self::WIDTH, '0', STR_PAD_LEFT);

        if (strlen($formatted) > self::WIDTH) {
            throw new RuntimeException('RANK_OVERFLOW');
        }

        return $formatted;
    }

    public function parse(string $rank): int
    {
        $rank = trim($rank);

        if ($rank === '' || !ctype_digit($rank)) {
            throw new InvalidArgumentException('Rank must contain digits only.');
        }

        if (strlen($rank) > self::WIDTH) {
            throw new RuntimeException('RANK_OVERFLOW');
        }

        return (int) $rank;
    }
}
