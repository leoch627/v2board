<?php

namespace App\Ext\TwoFactor;

use App\Models\User;
use App\Models\UserTwoFactor;
use App\Utils\Helper;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

/**
 * Two-factor authentication (TOTP + one-time recovery codes).
 *
 * Public API for other features:
 *   TwoFactorService::isEnabled(User $u): bool
 *   TwoFactorService::verify(User $u, string $codeOrRecovery): bool
 *     (accepts a current 6-digit TOTP code or an unused recovery code; a code
 *      is accepted only once; too many failures lock verification for a while)
 *
 * Fires ext.auth.two_factor_changed {user_id, action: enabled|disabled|reset}.
 */
class TwoFactorService
{
    const RECOVERY_COUNT = 10;
    const CHALLENGE_TTL = 300;
    const CHALLENGE_ATTEMPTS = 5;
    const FAIL_LIMIT = 10;
    const FAIL_WINDOW = 900;

    public static function setting(string $key, $default = null)
    {
        return config('v2board.' . $key, $default);
    }

    /** Whether users may enrol. Existing enrolments stay active even when this is off. */
    public static function enrolmentAllowed(): bool
    {
        return (bool)(int)self::setting('two_factor_enable', 1);
    }

    public static function adminForced(): bool
    {
        return (bool)(int)self::setting('two_factor_admin_force', 0);
    }

    public static function record(int $userId): ?UserTwoFactor
    {
        return UserTwoFactor::where('user_id', $userId)->first();
    }

    public static function isEnabled(User $user): bool
    {
        return self::isEnabledForId((int)$user->id);
    }

    public static function isEnabledForId(int $userId): bool
    {
        return UserTwoFactor::where('user_id', $userId)->where('enabled', 1)->exists();
    }

    /** Verifies a TOTP code or a recovery code (which is then used up). */
    public static function verify(User $user, string $codeOrRecovery): bool
    {
        if (self::isLocked((int)$user->id)) {
            return false;
        }
        $ok = DB::transaction(function () use ($user, $codeOrRecovery) {
            $record = UserTwoFactor::where('user_id', $user->id)->where('enabled', 1)->lockForUpdate()->first();
            if (!$record) {
                return false;
            }
            return self::checkAndConsume($record, $codeOrRecovery);
        });
        if ($ok) {
            Cache::forget(self::failKey((int)$user->id));
        } else {
            self::registerFailure((int)$user->id);
        }
        return $ok;
    }

    public static function isLocked(int $userId): bool
    {
        return (int)Cache::get(self::failKey($userId), 0) >= self::FAIL_LIMIT;
    }

    /** {enabled, pending, recovery_remaining, enabled_at} — never the secret or codes. */
    public static function status(User $user): array
    {
        $record = self::record((int)$user->id);
        $enabled = $record && $record->enabled;
        return [
            'enabled' => (bool)$enabled,
            'pending' => $record !== null && !$enabled,
            'recovery_remaining' => $enabled ? count(self::recoveryHashes($record)) : 0,
            'enabled_at' => $enabled ? $record->enabled_at : null,
            'enrolment_allowed' => self::enrolmentAllowed(),
        ];
    }

    /** Starts (or restarts) enrolment: new pending secret. Returns {secret, uri, issuer, account}. */
    public static function beginSetup(User $user): array
    {
        if (!self::enrolmentAllowed() && !($user->is_admin && self::adminForced())) {
            throw new TwoFactorException('站点未开放两步验证', 'disabled');
        }
        return DB::transaction(function () use ($user) {
            $record = UserTwoFactor::where('user_id', $user->id)->lockForUpdate()->first();
            if ($record && $record->enabled) {
                throw new TwoFactorException('两步验证已开启，如需更换请先关闭', 'already_enabled');
            }
            $secret = Totp::generateSecret();
            if (!$record) {
                $record = new UserTwoFactor();
                $record->user_id = $user->id;
            }
            $record->secret = Crypt::encryptString($secret);
            $record->enabled = 0;
            $record->last_used_step = 0;
            $record->recovery_codes = null;
            $record->enabled_at = null;
            $record->save();
            $issuer = self::issuer();
            return [
                'secret' => $secret,
                'uri' => Totp::uri($secret, (string)$user->email, $issuer),
                'issuer' => $issuer,
                'account' => (string)$user->email,
            ];
        });
    }

    /** Confirms enrolment with a code from the app. Returns the plain recovery codes (shown once). */
    public static function confirmSetup(User $user, string $code): array
    {
        if (self::isLocked((int)$user->id)) {
            throw new TwoFactorException('验证失败次数过多，请稍后再试', 'locked');
        }
        $codes = DB::transaction(function () use ($user, $code) {
            $record = UserTwoFactor::where('user_id', $user->id)->lockForUpdate()->first();
            if (!$record) {
                throw new TwoFactorException('请先生成两步验证密钥', 'not_setup');
            }
            if ($record->enabled) {
                throw new TwoFactorException('两步验证已开启', 'already_enabled');
            }
            $secret = self::secretOf($record);
            $step = $secret === null ? null : Totp::match($secret, $code, null, 1, (int)$record->last_used_step);
            if ($step === null) {
                return null;
            }
            [$plain, $hashes] = self::newRecoveryCodes();
            $record->enabled = 1;
            $record->enabled_at = time();
            $record->last_used_step = $step;
            $record->recovery_codes = json_encode($hashes);
            $record->save();
            return $plain;
        });
        if ($codes === null) {
            self::registerFailure((int)$user->id);
            throw new TwoFactorException('验证码错误', 'invalid_code');
        }
        Cache::forget(self::failKey((int)$user->id));
        self::fire((int)$user->id, 'enabled');
        return $codes;
    }

    /** Turns 2FA off; needs the account password and a current code or recovery code. */
    public static function disable(User $user, string $code, string $password): void
    {
        if (!self::isEnabled($user)) {
            throw new TwoFactorException('未开启两步验证', 'not_enabled');
        }
        if ($user->is_admin && self::adminForced()) {
            throw new TwoFactorException('站点要求管理员开启两步验证，无法关闭', 'admin_forced');
        }
        if (!Helper::multiPasswordVerify($user->password_algo, $user->password_salt, $password, $user->password)) {
            throw new TwoFactorException('密码错误', 'invalid_password');
        }
        self::requireCode($user, $code);
        UserTwoFactor::where('user_id', $user->id)->delete();
        self::fire((int)$user->id, 'disabled');
    }

    /** Replaces all recovery codes; needs a current code or recovery code. */
    public static function regenerateRecoveryCodes(User $user, string $code): array
    {
        if (!self::isEnabled($user)) {
            throw new TwoFactorException('未开启两步验证', 'not_enabled');
        }
        self::requireCode($user, $code);
        [$plain, $hashes] = self::newRecoveryCodes();
        UserTwoFactor::where('user_id', $user->id)->update([
            'recovery_codes' => json_encode($hashes),
            'updated_at' => time(),
        ]);
        return $plain;
    }

    /** Admin reset: removes 2FA (and any pending enrolment) of the user. */
    public static function reset(int $userId): bool
    {
        $deleted = UserTwoFactor::where('user_id', $userId)->delete() > 0;
        Cache::forget(self::failKey($userId));
        if ($deleted) {
            self::fire($userId, 'reset');
        }
        return $deleted;
    }

    // ---- login challenge -----------------------------------------------------

    /** Short-lived token that stands for "password (or login link) OK, code still needed". */
    public static function createChallenge(User $user): string
    {
        $token = bin2hex(random_bytes(24));
        Cache::put(self::challengeKey($token), ['user_id' => (int)$user->id, 'attempts' => 0], self::CHALLENGE_TTL);
        return $token;
    }

    /**
     * Response for a login whose user has 2FA on (null when no code is needed).
     * HTTP 400 so clients without 2FA support do not treat it as a successful login.
     */
    public static function challengeResponse(User $user)
    {
        if (!self::isEnabled($user)) {
            return null;
        }
        return response([
            'message' => '此账户已开启两步验证，请输入验证器中的动态码或恢复码',
            'data' => [
                'two_factor_required' => true,
                'challenge' => self::createChallenge($user),
                'expires_in' => self::CHALLENGE_TTL,
            ],
        ], 400);
    }

    /** Checks the code for a challenge and returns the user on success. */
    public static function completeChallenge($token, $code): User
    {
        if (!is_string($token) || !preg_match('/^[a-f0-9]{48}$/', $token)) {
            throw new TwoFactorException('验证请求已过期，请重新登录', 'expired');
        }
        if (!is_string($code) || trim($code) === '' || strlen($code) > 64) {
            throw new TwoFactorException('请输入验证码', 'invalid_code');
        }
        $key = self::challengeKey($token);
        $data = Cache::get($key);
        if (!is_array($data) || empty($data['user_id'])) {
            throw new TwoFactorException('验证请求已过期，请重新登录', 'expired');
        }
        $user = User::find($data['user_id']);
        if (!$user) {
            Cache::forget($key);
            throw new TwoFactorException('验证请求已过期，请重新登录', 'expired');
        }
        if ($user->banned) {
            Cache::forget($key);
            throw new TwoFactorException(__('Your account has been suspended'), 'banned');
        }
        if (self::isLocked((int)$user->id)) {
            Cache::forget($key);
            throw new TwoFactorException('验证失败次数过多，请稍后再试', 'locked');
        }
        if (!self::verify($user, $code)) {
            $data['attempts'] = (int)($data['attempts'] ?? 0) + 1;
            if ($data['attempts'] >= self::CHALLENGE_ATTEMPTS) {
                Cache::forget($key);
                throw new TwoFactorException('验证码错误次数过多，请重新登录', 'expired');
            }
            Cache::put($key, $data, self::CHALLENGE_TTL);
            throw new TwoFactorException('验证码错误', 'invalid_code');
        }
        if (Cache::pull($key) === null) {
            // consumed in parallel by another request
            throw new TwoFactorException('验证请求已过期，请重新登录', 'expired');
        }
        return $user;
    }

    // ---- internals -----------------------------------------------------------

    public static function issuer(): string
    {
        $issuer = self::setting('two_factor_issuer') ?: config('v2board.app_name', 'V2Board');
        $issuer = trim(str_replace(':', ' ', (string)$issuer));
        return $issuer !== '' ? mb_substr($issuer, 0, 64) : 'V2Board';
    }

    public static function normalizeRecovery(string $code): string
    {
        return preg_replace('/[^a-z0-9]/', '', strtolower($code));
    }

    public static function hashRecovery(string $code): string
    {
        return hash_hmac('sha256', 'v2ext-2fa-recovery:' . self::normalizeRecovery($code), (string)config('app.key'));
    }

    private static function requireCode(User $user, string $code): void
    {
        if (self::isLocked((int)$user->id)) {
            throw new TwoFactorException('验证失败次数过多，请稍后再试', 'locked');
        }
        if (!self::verify($user, $code)) {
            throw new TwoFactorException('验证码错误', 'invalid_code');
        }
    }

    /** Must run inside a transaction holding the row lock. */
    private static function checkAndConsume(UserTwoFactor $record, string $input): bool
    {
        $input = trim($input);
        $digits = preg_replace('/\s+/', '', $input);
        if (preg_match('/^\d{' . Totp::DIGITS . '}$/', $digits)) {
            $secret = self::secretOf($record);
            if ($secret === null) {
                return false;
            }
            $step = Totp::match($secret, $digits, null, 1, (int)$record->last_used_step);
            if ($step === null) {
                return false;
            }
            $record->last_used_step = $step;
            $record->save();
            return true;
        }
        $normalized = self::normalizeRecovery($input);
        if (strlen($normalized) < 8 || strlen($normalized) > 32) {
            return false;
        }
        $hash = self::hashRecovery($normalized);
        $hashes = self::recoveryHashes($record);
        $match = null;
        foreach ($hashes as $i => $stored) {
            if (is_string($stored) && hash_equals($stored, $hash)) {
                $match = $i;
            }
        }
        if ($match === null) {
            return false;
        }
        unset($hashes[$match]);
        $record->recovery_codes = json_encode(array_values($hashes));
        $record->save();
        return true;
    }

    private static function secretOf(UserTwoFactor $record): ?string
    {
        try {
            return Crypt::decryptString($record->secret);
        } catch (\Throwable $e) {
            return null; // APP_KEY changed: the user needs an admin reset
        }
    }

    private static function recoveryHashes(UserTwoFactor $record): array
    {
        $list = json_decode((string)$record->recovery_codes, true);
        return is_array($list) ? array_values(array_filter($list, 'is_string')) : [];
    }

    /** @return array{0: string[], 1: string[]} plain codes (xxxxx-xxxxx) and their hashes */
    private static function newRecoveryCodes(): array
    {
        $alphabet = 'abcdefghjkmnpqrstuvwxyz23456789';
        $plain = [];
        while (count($plain) < self::RECOVERY_COUNT) {
            $code = '';
            for ($i = 0; $i < 10; $i++) {
                $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $plain[$code] = substr($code, 0, 5) . '-' . substr($code, 5);
        }
        $plain = array_values($plain);
        return [$plain, array_map([self::class, 'hashRecovery'], $plain)];
    }

    private static function registerFailure(int $userId): void
    {
        $key = self::failKey($userId);
        $count = (int)Cache::get($key, 0) + 1;
        Cache::put($key, $count, self::FAIL_WINDOW);
    }

    private static function failKey(int $userId): string
    {
        return 'v2ext_2fa_fail_' . $userId;
    }

    private static function challengeKey(string $token): string
    {
        return 'v2ext_2fa_challenge_' . hash('sha256', $token);
    }

    private static function fire(int $userId, string $action): void
    {
        try {
            Event::dispatch('ext.auth.two_factor_changed', [['user_id' => $userId, 'action' => $action]]);
        } catch (\Throwable $e) {
            // listeners of other features must not break 2FA changes
        }
    }
}
