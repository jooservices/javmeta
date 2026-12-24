<?php

declare(strict_types=1);

namespace App\Services\Api\V2\Catalogue;

/** Replaces the cached whole-catalogue answers after the read models changed, so no visitor runs the slow query. */
final class CatalogueWarmer
{
    public function __construct(private readonly CatalogueService $catalogue, private readonly CatalogEntries $entries) {}

    public function warm(): void
    {
        $this->catalogue->warmFacets();
        $this->entries->warm();
    }
}
