<?php

declare(strict_types=1);

namespace Atwx\FriendlyTeam\Extension;

use SilverStripe\Core\Extension;
use SilverStripe\Security\Member;

/**
 * Links a local member to its FriendlyTeam identity. The `sub` claim is the
 * only key; the email address is never used to match or merge accounts.
 *
 * @property Member|MemberExtension $owner
 * @property ?string $FriendlyTeamSubject
 * @property ?string $FriendlyTeamSyncedAt
 */
class MemberExtension extends Extension
{
    private static array $db = [
        'FriendlyTeamSubject' => 'Varchar(128)',
        'FriendlyTeamSyncedAt' => 'Datetime',
    ];

    private static array $indexes = [
        'FriendlyTeamSubject' => ['type' => 'unique', 'columns' => ['FriendlyTeamSubject']],
    ];

    public function onBeforeWrite(): void
    {
        // Unique index: an empty string would collide, NULL does not.
        if ($this->owner->FriendlyTeamSubject === '') {
            $this->owner->FriendlyTeamSubject = null;
        }
    }
}
