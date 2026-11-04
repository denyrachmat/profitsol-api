<?php

namespace App\Support\CMS;

final class FormAnswerValueNormalizer
{
    public const ITERATION_WHOLE = 'whole';
    public const ITERATION_EACH = 'each';

    public function normalize(mixed $value, string $iteration): mixed
    {
        return $iteration === self::ITERATION_EACH ? $this->items($value) : $this->whole($value);
    }

    public function items(mixed $value): array
    {
        $value = $this->decode($value);

        if ($value === null || $value === '') {
            return [];
        }

        if ($value instanceof \Traversable) {
            $value = iterator_to_array($value, true);
        }

        if (is_array($value)) {
            if ($value === []) {
                return [];
            }

            return array_is_list($value) ? $value : [$value];
        }

        return [$value];
    }

    public function whole(mixed $value): mixed
    {
        $value = $this->decode($value);

        if ($value === null || $value === '') {
            return null;
        }

        if ($value instanceof \Traversable) {
            return iterator_to_array($value, true);
        }

        return $value;
    }

    public function canonicalJson(mixed $value): string
    {
        if ($value instanceof \Traversable) {
            $value = iterator_to_array($value, true);
        }

        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            if (array_is_list($value)) {
                $parts = [];
                foreach ($value as $item) {
                    $parts[] = $this->canonicalJson($item);
                }

                return '[' . implode(',', $parts) . ']';
            }

            ksort($value, SORT_STRING);
            $parts = [];
            foreach ($value as $key => $item) {
                $encodedKey = json_encode((string) $key, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                $parts[] = $encodedKey . ':' . $this->canonicalJson($item);
            }

            return '{' . implode(',', $parts) . '}';
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? 'null' : $encoded;
    }

    public function hash(mixed $value): string
    {
        return hash('sha256', $this->canonicalJson($value));
    }

    public function isSafeSnapshot(mixed $value, int $maxLength = 4000): bool
    {
        return $this->safeSnapshot($value, $maxLength) !== null;
    }

    public function safeSnapshot(mixed $value, int $maxLength = 4000): ?string
    {
        if ($maxLength < 1) {
            return null;
        }

        if (is_string($value)) {
            if ($this->looksUnsafe($value) || strlen($value) > $maxLength) {
                return null;
            }

            return $value;
        }

        if ($value instanceof \Traversable) {
            $value = iterator_to_array($value, true);
        }

        if (is_object($value)) {
            $value = get_object_vars($value);
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                if (!$this->isSafeSnapshot($item, $maxLength)) {
                    return null;
                }
            }

            $json = $this->canonicalJson($value);

            return strlen($json) > $maxLength ? null : $json;
        }

        if ($value === null) {
            return null;
        }

        $string = (string) $value;

        return strlen($string) > $maxLength ? null : $string;
    }

    private function decode(mixed $value): mixed
    {
        if (!is_string($value)) {
            return $value;
        }

        $trimmed = trim($value);
        if ($trimmed === '') {
            return $value;
        }

        if (strcasecmp($trimmed, 'null') === 0) {
            return null;
        }

        if ($trimmed[0] !== '[' && $trimmed[0] !== '{') {
            return $value;
        }

        $decoded = json_decode($trimmed, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : $value;
    }

    private function looksUnsafe(string $value): bool
    {
        if (stripos($value, 'data:') === 0) {
            return true;
        }

        $trimmed = trim($value);
        if (strlen($trimmed) >= 256 && preg_match('/^[A-Za-z0-9+\/=\r\n]+$/', $trimmed) === 1) {
            return true;
        }

        return false;
    }
}
