<?php

namespace App\Ext\Account\Listeners;

use App\Ext\Account\AccountDeletionService;

/**
 * Listens to 'ext.user.login' {user_id, ip} (fired by AuthService::generateAuthData
 * for every successful login): logging in during the grace period cancels a pending deletion.
 */
class CancelDeletionOnLogin
{
    public function handle($payload)
    {
        $userId = (int)(is_array($payload) ? ($payload['user_id'] ?? 0) : 0);
        if ($userId <= 0) {
            return;
        }
        try {
            (new AccountDeletionService())->cancel($userId, 'login');
        } catch (\Throwable $e) {
            // never break a login; process-deletions also checks sessions before executing
            report($e);
        }
    }
}
