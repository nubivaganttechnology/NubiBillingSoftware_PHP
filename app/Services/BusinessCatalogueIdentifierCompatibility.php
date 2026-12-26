<?php

namespace App\Services;

class BusinessCatalogueIdentifierCompatibility
{
    public function businessTypeIds(string $businessTypeId): array
    {
        return match ($businessTypeId) {
            'HARDWARE', 'BT-HARDWARE' => ['HARDWARE', 'BT-HARDWARE'],
            default => [$businessTypeId],
        };
    }

    public function businessSubtypeIds(string $businessSubtypeId): array
    {
        return match ($businessSubtypeId) {
            'PAINTS', 'BST-PAINTS' => ['PAINTS', 'BST-PAINTS'],
            'CONSTRUCTION_HARDWARE',
            'CONSTRUCTION-HARDWARE',
            'BST-CONSTRUCTION-HARDWARE',
            'BST-CONSTRUCTION_HARDWARE' => [
                'BST-CONSTRUCTION-HARDWARE',
                'BST-CONSTRUCTION_HARDWARE',
                'CONSTRUCTION_HARDWARE',
                'CONSTRUCTION-HARDWARE',
            ],
            default => [$businessSubtypeId],
        };
    }

    public function businessTypesMatch(?string $left, ?string $right): bool
    {
        return $left !== null
            && $right !== null
            && in_array($right, $this->businessTypeIds($left), true);
    }

    public function businessSubtypesMatch(?string $left, ?string $right): bool
    {
        return $left !== null
            && $right !== null
            && in_array($right, $this->businessSubtypeIds($left), true);
    }
}
