<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Tenancy;

/**
 * Default: the site has no tenants of its own.
 */
class NoAppTenants implements AppTenants
{
    public function currentKey(): ?string
    {
        return null;
    }

    public function tenants(): array
    {
        return [];
    }
}
