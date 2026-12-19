<?php

namespace App\Ext\Notify;

use App\Ext\Settings\NotifySettings;
use App\Models\NotifyPref;
use App\Models\User;

/**
 * Per-user reminder preferences: which reminders (expire / traffic) on which channels (email / telegram).
 *
 * The email channel keeps using the existing v2_user.remind_expire / remind_traffic columns, so the
 * theme's own switches and SendRemindMail keep working unchanged. The Telegram channel lives in
 * v2_notify_pref and defaults to off.
 */
class NotifyPrefService
{
    const REMINDERS = ['expire', 'traffic'];
    const CHANNELS = ['email', 'telegram'];

    public static function telegramAvailable(): bool
    {
        return (bool)config('v2board.telegram_bot_enable', 0)
            && (bool)NotifySettings::value('notify_telegram_remind_enable');
    }

    public static function get(User $user): array
    {
        $pref = NotifyPref::find($user->id);
        return [
            'remind_expire_email' => (int)(bool)$user->remind_expire,
            'remind_traffic_email' => (int)(bool)$user->remind_traffic,
            'remind_expire_telegram' => $pref ? (int)$pref->remind_expire_telegram : 0,
            'remind_traffic_telegram' => $pref ? (int)$pref->remind_traffic_telegram : 0,
            'telegram_bound' => (bool)$user->telegram_id,
            'telegram_available' => self::telegramAvailable(),
        ];
    }

    /** @param array $values subset of remind_{expire,traffic}_{email,telegram} => bool */
    public static function update(User $user, array $values): array
    {
        $userDirty = false;
        foreach (self::REMINDERS as $reminder) {
            $key = "remind_{$reminder}_email";
            if (array_key_exists($key, $values)) {
                $user->{"remind_{$reminder}"} = (int)(bool)$values[$key];
                $userDirty = true;
            }
        }
        if ($userDirty && !$user->save()) {
            abort(500, '保存失败');
        }
        $telegram = [];
        foreach (self::REMINDERS as $reminder) {
            $key = "remind_{$reminder}_telegram";
            if (array_key_exists($key, $values)) {
                $telegram[$key] = (int)(bool)$values[$key];
            }
        }
        if ($telegram) {
            $pref = NotifyPref::find($user->id) ?: new NotifyPref(['user_id' => $user->id]);
            $pref->fill($telegram);
            if (!$pref->save()) {
                abort(500, '保存失败');
            }
        }
        return self::get($user->fresh());
    }
}
