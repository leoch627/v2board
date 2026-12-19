<?php

namespace App\Services\Bulk;

use App\Jobs\SendEmailJob;
use App\Jobs\SendTelegramJob;
use App\Models\BulkUserJob;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

/**
 * Bulk user operations selected by the admin user filter (area: rbac / bulk ops).
 * Runs in chunks (by id) and records a result summary in v2_ext_bulk_job.
 */
class BulkUserService
{
    const GB = 1073741824;
    const CHUNK = 200;
    const MAX_ERRORS = 50;
    const BALANCE_MAX = 2147483647;

    const ACTIONS = [
        'extend_expiry' => '延长到期时间',
        'add_traffic' => '增加流量',
        'change_plan' => '更换订阅计划',
        'balance' => '设置 / 调整余额',
        'send_mail' => '发送邮件',
        'send_telegram' => '发送 Telegram 消息',
    ];

    /** Validates and normalises the parameters of an action. */
    public static function validateParams(string $action, $params): array
    {
        $params = is_array($params) ? $params : [];
        $fail = function (string $message) {
            throw ValidationException::withMessages(['params' => [$message]]);
        };
        switch ($action) {
            case 'extend_expiry':
                $days = filter_var($params['days'] ?? null, FILTER_VALIDATE_INT);
                if ($days === false || $days === 0 || abs($days) > 3650) $fail('天数需为 -3650 到 3650 之间的非零整数');
                return ['days' => $days, 'from_now_if_expired' => self::bool($params['from_now_if_expired'] ?? true)];
            case 'add_traffic':
                $gb = filter_var($params['gb'] ?? null, FILTER_VALIDATE_INT);
                if ($gb === false || $gb === 0 || abs($gb) > 1000000) $fail('流量需为 -1000000 到 1000000 之间的非零整数 (GB)');
                return ['gb' => $gb];
            case 'change_plan':
                $planId = filter_var($params['plan_id'] ?? null, FILTER_VALIDATE_INT);
                if (!$planId || !Plan::find($planId)) $fail('订阅计划不存在');
                return [
                    'plan_id' => $planId,
                    'apply_plan_traffic' => self::bool($params['apply_plan_traffic'] ?? false),
                    'apply_plan_limits' => self::bool($params['apply_plan_limits'] ?? false),
                ];
            case 'balance':
                $mode = $params['mode'] ?? '';
                if (!in_array($mode, ['set', 'adjust'], true)) $fail('余额模式需为 set 或 adjust');
                $amount = filter_var($params['amount'] ?? null, FILTER_VALIDATE_INT);
                if ($amount === false || abs($amount) > self::BALANCE_MAX) $fail('金额需为整数（单位：分）');
                if ($mode === 'set' && $amount < 0) $fail('设置的余额不能为负数');
                if ($mode === 'adjust' && $amount === 0) $fail('调整金额不能为 0');
                return ['mode' => $mode, 'amount' => $amount];
            case 'send_mail':
                $subject = trim((string)($params['subject'] ?? ''));
                $content = trim((string)($params['content'] ?? ''));
                if ($subject === '' || mb_strlen($subject) > 255) $fail('邮件主题不能为空且不超过 255 字');
                if ($content === '' || mb_strlen($content) > 20000) $fail('邮件内容不能为空且不超过 20000 字');
                return ['subject' => $subject, 'content' => $content];
            case 'send_telegram':
                if (!config('v2board.telegram_bot_enable', 0)) $fail('Telegram 机器人未启用');
                $message = trim((string)($params['message'] ?? ''));
                if ($message === '' || mb_strlen($message) > 4000) $fail('消息不能为空且不超过 4000 字');
                return ['message' => $message];
        }
        throw ValidationException::withMessages(['action' => ['不支持的操作']]);
    }

    private static function bool($v): bool
    {
        return filter_var($v, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    public function count(array $filters): int
    {
        return UserFilter::query($filters)->count();
    }

    public function preview(array $filters, int $sampleSize = 10): array
    {
        return [
            'count' => $this->count($filters),
            'sample' => UserFilter::query($filters)->orderBy('id')->limit($sampleSize)->get(['id', 'email'])->toArray(),
        ];
    }

    /**
     * @param array $admin ['id' => int, 'email' => string] the operator
     */
    public function execute(array $filters, string $action, array $params, array $admin): BulkUserJob
    {
        $job = BulkUserJob::create([
            'admin_id' => (int)($admin['id'] ?? 0),
            'admin_email' => (string)($admin['email'] ?? ''),
            'action' => $action,
            'filter' => $filters,
            'params' => $params,
            'status' => 'running',
            'created_at' => time(),
        ]);
        $started = microtime(true);
        $stats = ['matched' => 0, 'succeeded' => 0, 'skipped' => 0, 'failed' => 0];
        $errors = [];
        $skipReasons = [];
        $context = ['job_id' => $job->id, 'operator_id' => (int)($admin['id'] ?? 0)];
        if ($action === 'change_plan') {
            $context['plan'] = Plan::find($params['plan_id']);
        }
        try {
            UserFilter::query($filters)->chunkById(self::CHUNK, function ($users) use ($action, $params, $context, &$stats, &$errors, &$skipReasons) {
                foreach ($users as $user) {
                    $stats['matched']++;
                    try {
                        $result = $this->applyOne($user, $action, $params, $context);
                    } catch (\Throwable $e) {
                        $stats['failed']++;
                        if (count($errors) < self::MAX_ERRORS) {
                            $errors[] = ['user_id' => $user->id, 'error' => mb_substr($e->getMessage(), 0, 200)];
                        }
                        continue;
                    }
                    if ($result === true) {
                        $stats['succeeded']++;
                    } else {
                        $stats['skipped']++;
                        $skipReasons[$result] = ($skipReasons[$result] ?? 0) + 1;
                    }
                }
            });
            $status = 'done';
        } catch (\Throwable $e) {
            $status = 'failed';
            $errors[] = ['user_id' => null, 'error' => mb_substr($e->getMessage(), 0, 200)];
        }
        $job->fill($stats);
        $job->status = $status;
        $job->summary = [
            'skipped_reasons' => $skipReasons,
            'errors' => $errors,
            'duration_ms' => (int)round((microtime(true) - $started) * 1000),
        ];
        $job->finished_at = time();
        $job->save();
        return $job;
    }

    /** @return true|string true on success, otherwise the reason it was skipped */
    private function applyOne(User $user, string $action, array $params, array $context)
    {
        switch ($action) {
            case 'extend_expiry':
                if ($user->expired_at === null) return '长期有效';
                $base = (int)$user->expired_at;
                if ($params['days'] > 0 && $params['from_now_if_expired'] && $base < time()) {
                    $base = time();
                }
                User::where('id', $user->id)->update(['expired_at' => $base + $params['days'] * 86400, 'updated_at' => time()]);
                return true;
            case 'add_traffic':
                $value = max(0, (int)$user->transfer_enable + $params['gb'] * self::GB);
                if ($value === (int)$user->transfer_enable) return '流量未变化';
                User::where('id', $user->id)->update(['transfer_enable' => $value, 'updated_at' => time()]);
                return true;
            case 'change_plan':
                $plan = $context['plan'];
                $update = ['plan_id' => $plan->id, 'group_id' => $plan->group_id, 'updated_at' => time()];
                if ($params['apply_plan_traffic']) $update['transfer_enable'] = (int)$plan->transfer_enable * self::GB;
                if ($params['apply_plan_limits']) {
                    $update['device_limit'] = $plan->device_limit;
                    $update['speed_limit'] = $plan->speed_limit;
                }
                User::where('id', $user->id)->update($update);
                return true;
            case 'balance':
                $result = self::changeBalance($user->id, $params['mode'], $params['amount'], 'bulk_adjust', 'bulk_job', $context['job_id'], $context['operator_id']);
                return $result['status'] === 'ok' ? true : $result['status'];
            case 'send_mail':
                SendEmailJob::dispatch([
                    'email' => $user->email,
                    'subject' => $params['subject'],
                    'template_name' => 'notify',
                    'template_value' => [
                        'name' => config('v2board.app_name', 'V2Board'),
                        'url' => config('v2board.app_url'),
                        'content' => $params['content'],
                    ],
                ], 'send_email_mass');
                return true;
            case 'send_telegram':
                if (!$user->telegram_id) return '未绑定 Telegram';
                SendTelegramJob::dispatch((int)$user->telegram_id, $params['message']);
                return true;
        }
        throw new \InvalidArgumentException('unsupported action');
    }

    /**
     * The single place where bulk operations change a balance. Locks the row,
     * refuses negative or overflowing results, and fires ext.balance.changed
     * (see docs/EXTENSIONS events) after the change is committed.
     *
     * @param string $mode 'set' (balance = amount) or 'adjust' (balance += amount); amounts in cents
     * @return array ['status' => 'ok'|<skip reason>, 'delta' => int, 'balance_after' => int]
     */
    public static function changeBalance(int $userId, string $mode, int $amount, string $reason, string $refType, $refId, int $operatorId): array
    {
        $result = DB::transaction(function () use ($userId, $mode, $amount) {
            $user = User::where('id', $userId)->lockForUpdate()->first(['id', 'balance']);
            if (!$user) return ['status' => '用户不存在', 'delta' => 0, 'balance_after' => 0];
            $before = (int)$user->balance;
            $after = $mode === 'set' ? $amount : $before + $amount;
            if ($after < 0) return ['status' => '余额不足', 'delta' => 0, 'balance_after' => $before];
            if ($after > self::BALANCE_MAX) return ['status' => '余额超出上限', 'delta' => 0, 'balance_after' => $before];
            if ($after === $before) return ['status' => '余额未变化', 'delta' => 0, 'balance_after' => $before];
            User::where('id', $userId)->update(['balance' => $after, 'updated_at' => time()]);
            return ['status' => 'ok', 'delta' => $after - $before, 'balance_after' => $after];
        });
        if ($result['status'] === 'ok') {
            Event::dispatch('ext.balance.changed', [[
                'user_id' => $userId,
                'delta' => $result['delta'],
                'balance_after' => $result['balance_after'],
                'reason' => $reason,
                'ref_type' => $refType,
                'ref_id' => $refId,
                'operator_id' => $operatorId,
            ]]);
        }
        return $result;
    }
}
