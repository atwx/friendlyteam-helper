<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Tenancy;

/**
 * What the host site tells FriendlyTeam about its own tenants. A site with several tenants
 * (e.g. one organisation per subdomain) implements this and registers it:
 *
 *   SilverStripe\Core\Injector\Injector:
 *     Atwx\FriendlyTeam\Tenancy\AppTenants:
 *       class: App\Security\MyAppTenants
 */
interface AppTenants
{
    /**
     * Key of the site's tenant this sign-in is for (e.g. its slug), or null for a
     * site without tenants of its own (then FRIENDLYMEMBERS_TENANT_ID is used).
     */
    public function currentKey(): ?string;

    /**
     * All tenants of the site, for FriendlyTeam's administration to assign them to its tenants.
     *
     * @return list<array{key:string,title:string}>
     */
    public function tenants(): array;
}
