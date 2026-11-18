<?php

namespace App\Services\PROMASYS;

use InvalidArgumentException;

class KbCardOptions
{
    public const TYPE_TASK = 'task';
    public const TYPE_BUG = 'bug';
    public const TYPE_IMPROVEMENT = 'improvement';
    public const DEFAULT_TYPE = self::TYPE_TASK;

    public const TYPES = [
        self::TYPE_TASK,
        self::TYPE_BUG,
        self::TYPE_IMPROVEMENT,
    ];

    public const PRIORITY_LOW = 'low';
    public const PRIORITY_MEDIUM = 'medium';
    public const PRIORITY_HIGH = 'high';
    public const PRIORITY_CRITICAL = 'critical';
    public const DEFAULT_PRIORITY = self::PRIORITY_MEDIUM;

    public const PRIORITIES = [
        self::PRIORITY_LOW,
        self::PRIORITY_MEDIUM,
        self::PRIORITY_HIGH,
        self::PRIORITY_CRITICAL,
    ];

    public static function types(): array
    {
        return self::TYPES;
    }

    public static function priorities(): array
    {
        return self::PRIORITIES;
    }

    public static function normalizeType(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return self::DEFAULT_TYPE;
        }

        if (!in_array($value, self::TYPES, true)) {
            throw new InvalidArgumentException('Invalid card type.');
        }

        return $value;
    }

    public static function normalizePriority(?string $value): string
    {
        $value = strtolower(trim((string) $value));

        if ($value === '') {
            return self::DEFAULT_PRIORITY;
        }

        if (!in_array($value, self::PRIORITIES, true)) {
            throw new InvalidArgumentException('Invalid card priority.');
        }

        return $value;
    }
}
