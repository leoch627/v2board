<?php

namespace App\Ext\OAuth;

use App\Models\InviteCode;
use App\Models\Plan;
use App\Models\User;
use App\Models\UserOAuth;
use App\Utils\CacheKey;
use App\Utils\Dict;
use App\Utils\Helper;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Account side of third-party login: who an identity logs in as, binding and unbinding.
 */
class OAuthAccountService
{
    /** Lifetime of the quick-login code, same as AuthController@getQuickLoginUrl. */
    const VERIFY_TTL = 60;

    /**
     * THE single place where a provider-verified identity turns into a login.
     *
     * Order of resolution:
     *   1. an explicit binding in v2_user_oauth (or, for Telegram, a bot binding in
     *      v2_user.telegram_id if oauth_telegram_legacy_login is on),
     *   2. oauth_link_by_email: an account whose email equals the provider-VERIFIED email,
     *   3. oauth_auto_register: a new account for the provider-verified email.
     * Banned accounts are rejected. The session itself is NOT created here: a one-time
     * TEMP_TOKEN code (60s) is issued and the frontend exchanges it through
     * /passport/auth/token2Login, so every check on that endpoint (e.g. 2FA) still applies.
     *
     * @param array $context ['redirect' => SPA route, 'invite_code' => ?string]
     * @return string frontend URL that completes the login
     * @throws OAuthException
     */
    public static function completeLogin(OAuthIdentity $identity, Request $request, array $context = []): string
    {
        $user = self::findBoundUser($identity);

        if (!$user && $identity->verifiedEmail !== null && (int)OAuthManager::setting('oauth_link_by_email', 0)) {
            $existing = self::findUserByExactEmail($identity->verifiedEmail);
            if ($existing) {
                if ($existing->banned) {
                    throw new OAuthException('banned');
                }
                self::attach($existing, $identity);
                $user = $existing;
            }
        }

        if (!$user && (int)OAuthManager::setting('oauth_auto_register', 0)) {
            $user = self::register($identity, $request, OAuthManager::cleanInviteCode($context['invite_code'] ?? null));
        }

        if (!$user) {
            throw new OAuthException('not_bound');
        }
        if ($user->banned) {
            throw new OAuthException('banned');
        }

        $code = Helper::guid();
        Cache::put(CacheKey::get('TEMP_TOKEN', $code), $user->id, self::VERIFY_TTL);
        return OAuthManager::frontendUrl('login', [
            'verify' => $code,
            'redirect' => OAuthManager::cleanRedirect($context['redirect'] ?? null),
        ]);
    }

    /** Binds $identity to the (already authenticated) $user. @throws OAuthException */
    public static function bind(int $userId, OAuthIdentity $identity): void
    {
        $user = User::find($userId);
        if (!$user) {
            throw new OAuthException('user');
        }
        if ($user->banned) {
            throw new OAuthException('banned');
        }
        self::attach($user, $identity);
    }

    /** @throws OAuthException */
    public static function unbind(int $userId, string $provider): void
    {
        $user = User::find($userId);
        if (!$user) {
            throw new OAuthException('user');
        }
        $deleted = UserOAuth::where('user_id', $user->id)->where('provider', $provider)->delete();
        $legacy = false;
        if ($provider === 'telegram' && $user->telegram_id) {
            // a bot binding (v2_user.telegram_id) also allows Telegram login, so remove it too
            $user->telegram_id = null;
            $user->save();
            $legacy = true;
        }
        if (!$deleted && !$legacy) {
            throw new OAuthException('unbound');
        }
    }

    /** Bindings of one user, one entry per known provider that is enabled or bound. */
    public static function bindings(int $userId): array
    {
        $user = User::find($userId);
        if (!$user) {
            throw new OAuthException('user');
        }
        $rows = UserOAuth::where('user_id', $user->id)->get()->keyBy('provider');
        $result = [];
        foreach (OAuthManager::PROVIDERS as $provider) {
            $row = $rows->get($provider);
            $legacy = $provider === 'telegram' && !$row && $user->telegram_id;
            $enabled = OAuthManager::isEnabled($provider);
            if (!$enabled && !$row && !$legacy) continue;
            $result[] = [
                'provider' => $provider,
                'label' => OAuthManager::LABELS[$provider],
                'enabled' => $enabled,
                'bound' => (bool)($row || $legacy),
                'source' => $row ? 'oauth' : ($legacy ? 'telegram_bot' : null),
                'provider_username' => $row ? $row->provider_username : null,
                'provider_email' => $row ? $row->provider_email : null,
                'created_at' => $row ? $row->created_at : null,
            ];
        }
        return $result;
    }

    // ---- internals ----------------------------------------------------------

    /** @throws OAuthException */
    private static function findBoundUser(OAuthIdentity $identity): ?User
    {
        $binding = UserOAuth::where('provider', $identity->provider)
            ->where('provider_user_id', $identity->id)
            ->first();
        if ($binding) {
            $user = User::find($binding->user_id);
            if (!$user || self::isStale($binding, $user)) {
                $binding->delete();
                return null;
            }
            $changed = false;
            if ($identity->username !== null && $binding->provider_username !== $identity->username) {
                $binding->provider_username = $identity->username;
                $changed = true;
            }
            if ($identity->verifiedEmail !== null && $binding->provider_email !== $identity->verifiedEmail) {
                $binding->provider_email = $identity->verifiedEmail;
                $changed = true;
            }
            if ($changed) $binding->save();
            return $user;
        }

        if ($identity->provider === 'telegram' && (int)OAuthManager::setting('oauth_telegram_legacy_login', 0)) {
            $telegramId = filter_var($identity->id, FILTER_VALIDATE_INT);
            if ($telegramId === false) return null;
            $users = User::where('telegram_id', $telegramId)->limit(2)->get();
            if ($users->count() > 1) {
                throw new OAuthException('ambiguous');
            }
            return $users->first();
        }
        return null;
    }

    /**
     * A binding whose user is gone, or that is older than its user (a deleted account
     * whose id was reused, only possible without the foreign key), must not be honoured.
     */
    private static function isStale(UserOAuth $binding, ?User $user = null): bool
    {
        $user = $user ?? User::find($binding->user_id);
        return !$user || (int)$binding->getRawOriginal('created_at') < (int)$user->getRawOriginal('created_at');
    }

    /** Email lookup that is not fooled by accent/case-insensitive collations. */
    private static function findUserByExactEmail(string $email): ?User
    {
        foreach (User::where('email', $email)->limit(5)->get() as $candidate) {
            if (strtolower($candidate->email) === $email) {
                return $candidate;
            }
        }
        return null;
    }

    /** @throws OAuthException */
    private static function attach(User $user, OAuthIdentity $identity): void
    {
        $existing = UserOAuth::where('provider', $identity->provider)
            ->where('provider_user_id', $identity->id)
            ->first();
        if ($existing && (int)$existing->user_id !== (int)$user->id && self::isStale($existing)) {
            $existing->delete();
            $existing = null;
        }
        if ($existing) {
            if ((int)$existing->user_id === (int)$user->id) return;
            throw new OAuthException('taken');
        }
        if (UserOAuth::where('user_id', $user->id)->where('provider', $identity->provider)->exists()) {
            throw new OAuthException('exists');
        }
        if ($identity->provider === 'telegram') {
            $telegramId = filter_var($identity->id, FILTER_VALIDATE_INT);
            if ($telegramId === false) {
                throw new OAuthException('invalid');
            }
            if ($user->telegram_id && (string)$user->telegram_id !== (string)$telegramId) {
                throw new OAuthException('exists');
            }
            if (User::where('telegram_id', $telegramId)->where('id', '!=', $user->id)->exists()) {
                throw new OAuthException('taken');
            }
        }
        try {
            UserOAuth::create([
                'user_id' => $user->id,
                'provider' => $identity->provider,
                'provider_user_id' => $identity->id,
                'provider_username' => $identity->username,
                'provider_email' => $identity->verifiedEmail,
            ]);
        } catch (QueryException $e) {
            // unique index race: the identity or the provider slot was taken meanwhile
            throw new OAuthException('taken', $e);
        }
    }

    /**
     * Mirrors the essentials of AuthController@register for a provider-verified email.
     * Captcha and the email code are replaced by the provider's verification.
     * @throws OAuthException
     */
    private static function register(OAuthIdentity $identity, Request $request, ?string $inviteCode): User
    {
        $email = $identity->verifiedEmail;
        if ($email === null) {
            throw new OAuthException('no_email');
        }
        $ipLimit = (int)config('v2board.register_limit_by_ip_enable', 0);
        $ipKey = CacheKey::get('REGISTER_IP_RATE_LIMIT', $request->ip());
        $ipCount = (int)(Cache::get($ipKey) ?? 0);
        if ($ipLimit && $ipCount >= (int)config('v2board.register_limit_count', 3)) {
            throw new OAuthException('register_limit');
        }
        if ((int)config('v2board.email_whitelist_enable', 0)
            && !Helper::emailSuffixVerify($email, config('v2board.email_whitelist_suffix', Dict::EMAIL_WHITELIST_SUFFIX_DEFAULT))) {
            throw new OAuthException('email_not_allowed');
        }
        if ((int)config('v2board.email_gmail_limit_enable', 0)) {
            $prefix = explode('@', $email)[0];
            if (strpos($prefix, '.') !== false || strpos($prefix, '+') !== false) {
                throw new OAuthException('email_not_allowed');
            }
        }
        if ((int)config('v2board.stop_register', 0)) {
            throw new OAuthException('register_closed');
        }
        if ((int)config('v2board.invite_force', 0) && $inviteCode === null) {
            throw new OAuthException('invite_required');
        }
        if (User::where('email', $email)->exists()) {
            throw new OAuthException('email_exists');
        }

        $user = DB::transaction(function () use ($email, $inviteCode, $identity) {
            $user = new User();
            $user->email = $email;
            // nobody knows this password: the user can set one through "forgot password"
            $user->password = password_hash(bin2hex(random_bytes(24)), PASSWORD_DEFAULT);
            $user->uuid = Helper::guid(true);
            $user->token = Helper::guid();
            if ($inviteCode !== null) {
                $invite = InviteCode::where('code', $inviteCode)->where('status', 0)->lockForUpdate()->first();
                if (!$invite) {
                    if ((int)config('v2board.invite_force', 0)) {
                        throw new OAuthException('invite_invalid');
                    }
                } else {
                    $user->invite_user_id = $invite->user_id ? $invite->user_id : null;
                    if (!(int)config('v2board.invite_never_expire', 0)) {
                        $invite->status = 1;
                        $invite->save();
                    }
                }
            }
            if ((int)config('v2board.try_out_plan_id', 0)) {
                $plan = Plan::find(config('v2board.try_out_plan_id'));
                if ($plan) {
                    $user->transfer_enable = $plan->transfer_enable * 1073741824;
                    $user->device_limit = $plan->device_limit;
                    $user->plan_id = $plan->id;
                    $user->group_id = $plan->group_id;
                    $user->expired_at = time() + (config('v2board.try_out_hour', 1) * 3600);
                    $user->speed_limit = $plan->speed_limit;
                }
            }
            $user->last_login_at = time();
            try {
                $user->save();
            } catch (QueryException $e) {
                throw new OAuthException('email_exists', $e);
            }
            self::attach($user, $identity);
            return $user;
        });
        \App\Ext\Notify\CoreEvents::userRegistered($user, 'oauth:' . $identity->provider);

        if ($ipLimit) {
            Cache::put($ipKey, $ipCount + 1, (int)config('v2board.register_limit_expire', 60) * 60);
        }
        return $user;
    }
}
