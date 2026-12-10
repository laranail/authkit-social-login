<?php

declare(strict_types=1);

namespace Simtabi\Laranail\AuthKit\Social\Listeners;

use Simtabi\Laranail\AuthKit\Social\Models\Social;
use Simtabi\Laranail\AuthKit\Events\AccountClaimed;

/**
 * Removes every provider linked to an account when the owner of its address claims it.
 *
 * Until then the account's address was never proven, so a linked GitHub or Google account may be
 * the registrant's rather than the owner's, and it would sign them straight back in. AuthKit
 * dispatches `AccountClaimed` inside the claim's transaction, so these rows go with everything
 * else, and a failure here rolls the whole claim back. When the claim comes from a provider sign-in,
 * the provider that proved the address is linked straight afterwards, so it is not removed here.
 *
 * No `IdentityUnlinked` is dispatched per row: that event, and the notice it would send, describe
 * a choice the account's owner made, and this is not one.
 */
final class RemoveLinkedIdentities
{
    public function handle(AccountClaimed $event): void
    {
        Social::query()
            ->where('socialable_type', $event->userType)
            ->where('socialable_id', $event->userId)
            ->delete();
    }
}
