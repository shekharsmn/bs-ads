<?php

namespace App\Services\AuditMcp;

use App\Models\AdAccount;
use App\Models\User;
use App\Services\ClientAccess;

final class AuditAccountAccess
{
    public static function authorize(User $user, int $accountId): AdAccount
    {
        abort_unless($user->canRunPerformanceAudits() && ! $user->isClient(), 403);
        $account = AdAccount::with('client')->findOrFail($accountId);
        if ($account->temporary) {
            abort_unless($account->status === 'active' && $account->client_id === null, 403);
        } else {
            ClientAccess::authorize($user, $account->client_id);
        }

        return $account;
    }
}
