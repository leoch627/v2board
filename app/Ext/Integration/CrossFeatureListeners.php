<?php

namespace App\Ext\Integration;

use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Glue between features that were built independently (see docs/EXTENSIONS.md, "Cross-feature events").
 *
 * - ext.account.deleted: the account row is anonymised, not deleted, so per-user rows of other
 *   features that foreign keys would remove on a real delete are cleaned up here
 *   (two-factor secret and recovery codes, notification preferences).
 */
class CrossFeatureListeners
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen('ext.account.deleted', [self::class, 'onAccountDeleted']);
    }

    public function onAccountDeleted($payload = null): void
    {
        $userId = (int)(is_array($payload) ? ($payload['user_id'] ?? 0) : 0);
        if ($userId <= 0) return;
        try {
            \App\Ext\TwoFactor\TwoFactorService::reset($userId);
        } catch (\Throwable $e) {
            Log::warning('account deleted: 2FA cleanup failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
        try {
            DB::table('v2_notify_pref')->where('user_id', $userId)->delete();
        } catch (\Throwable $e) {
            Log::warning('account deleted: notify prefs cleanup failed', ['user_id' => $userId, 'error' => $e->getMessage()]);
        }
    }
}
