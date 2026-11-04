<?php

namespace App\Services\CMS\Contracts;

interface FormSubmissionPlanStore
{
    public function findParentByIdentityKey(string $identityKey): ?array;

    public function createParent(array $attributes): array;

    public function updateParent(int $parentId, array $attributes): void;

    public function findItemByIdempotencyKey(string $idempotencyKey): ?array;

    public function listItemsBySubmissionId(int $parentId): array;

    public function createItem(array $attributes): void;
}
