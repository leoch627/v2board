<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\Notify\NotifyPrefService;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\Request;

/**
 * 通知偏好 (area: notify): which reminders (expire / traffic) go to which channel (email / telegram).
 */
class NotifyController extends Controller
{
    const KEYS = ['remind_expire_email', 'remind_traffic_email', 'remind_expire_telegram', 'remind_traffic_telegram'];

    public function fetch(Request $request)
    {
        $user = $this->user($request);
        return response(['data' => NotifyPrefService::get($user)]);
    }

    public function save(Request $request)
    {
        $rules = [];
        foreach (self::KEYS as $key) {
            $rules[$key] = 'nullable|boolean';
        }
        $request->validate($rules);
        $user = $this->user($request);
        $values = [];
        foreach (self::KEYS as $key) {
            if ($request->has($key) && $request->input($key) !== null) {
                $values[$key] = filter_var($request->input($key), FILTER_VALIDATE_BOOLEAN);
            }
        }
        $enablesTelegram = !empty($values['remind_expire_telegram']) || !empty($values['remind_traffic_telegram']);
        if ($enablesTelegram) {
            if (!NotifyPrefService::telegramAvailable()) {
                abort(500, '本站暂未开启 Telegram 提醒');
            }
            if (!$user->telegram_id) {
                abort(500, '请先绑定 Telegram 后再开启 Telegram 提醒');
            }
        }
        return response(['data' => NotifyPrefService::update($user, $values)]);
    }

    private function user(Request $request): User
    {
        $user = User::find($request->user['id']);
        if (!$user) {
            abort(500, __('The user does not exist'));
        }
        return $user;
    }
}
