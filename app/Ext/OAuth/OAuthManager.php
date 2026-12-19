<?php

namespace App\Ext\OAuth;

use App\Ext\OAuth\Providers\GithubProvider;
use App\Ext\OAuth\Providers\GoogleProvider;
use App\Ext\OAuth\Providers\OAuth2Provider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Settings, URLs, one-time state handling and provider factory for third-party login.
 *
 * State lifecycle (authorization-code providers):
 *   - the browser gets an HttpOnly cookie with a random nonce (reused for parallel flows),
 *   - the cache stores state => {provider, intent, user_id, sha256(nonce), ...} for 10 minutes,
 *   - the callback accepts a state only once, only for the same provider and only when
 *     the cookie of the browser that started the flow is presented.
 */
class OAuthManager
{
    const PROVIDERS = ['github', 'google', 'telegram'];
    const REDIRECT_PROVIDERS = ['github', 'google'];
    const LABELS = ['github' => 'GitHub', 'google' => 'Google', 'telegram' => 'Telegram'];

    const STATE_TTL = 600;
    const TICKET_TTL = 120;
    const COOKIE = 'v2ext_oauth';
    const COOKIE_PATH = '/api/v1/passport/oauth';

    const INTENT_LOGIN = 'login';
    const INTENT_BIND = 'bind';

    public static function setting(string $key, $default = null)
    {
        $value = config('v2board.' . $key, $default);
        return $value === null ? $default : $value;
    }

    public static function isProvider($provider): bool
    {
        return is_string($provider) && in_array($provider, self::PROVIDERS, true);
    }

    /** Enabled by the admin AND fully configured. */
    public static function isEnabled(string $provider): bool
    {
        if (!self::isProvider($provider) || !(int)self::setting('oauth_' . $provider . '_enable', 0)) {
            return false;
        }
        if ($provider === 'telegram') {
            return self::telegramBotToken() !== '';
        }
        return self::clientId($provider) !== '' && self::clientSecret($provider) !== '';
    }

    public static function enabledProviders(): array
    {
        return array_values(array_filter(self::PROVIDERS, function ($p) {
            return self::isEnabled($p);
        }));
    }

    private static function clientId(string $provider): string
    {
        $v = self::setting('oauth_' . $provider . '_client_id', '');
        return is_string($v) ? trim($v) : '';
    }

    private static function clientSecret(string $provider): string
    {
        $v = self::setting('oauth_' . $provider . '_client_secret', '');
        return is_string($v) ? trim($v) : '';
    }

    /** @throws OAuthException */
    public static function oauth2Provider($provider): OAuth2Provider
    {
        if (!is_string($provider) || !in_array($provider, self::REDIRECT_PROVIDERS, true) || !self::isEnabled($provider)) {
            throw new OAuthException('disabled');
        }
        if ($provider === 'github') {
            return new GithubProvider(self::clientId($provider), self::clientSecret($provider));
        }
        return new GoogleProvider(self::clientId($provider), self::clientSecret($provider));
    }

    public static function telegramBotToken(): string
    {
        $v = config('v2board.telegram_bot_token');
        return is_string($v) ? trim($v) : '';
    }

    /**
     * Bot username for the login widget: the setting if present, otherwise getMe (cached).
     * Only [A-Za-z0-9_] is ever returned because the value is rendered into the page config.
     */
    public static function telegramBotUsername(): ?string
    {
        $configured = self::setting('oauth_telegram_bot_username', '');
        if (is_string($configured) && $configured !== '') {
            $configured = ltrim(trim($configured), '@');
            return preg_match('/^[A-Za-z0-9_]{3,64}$/', $configured) ? $configured : null;
        }
        $token = self::telegramBotToken();
        if ($token === '') return null;
        $cacheKey = 'ext_oauth_tg_bot_' . substr(hash('sha256', $token), 0, 16);
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }
        $username = '';
        try {
            $response = Http::timeout(3)->get('https://api.telegram.org/bot' . $token . '/getMe');
            $json = $response->successful() ? $response->json() : null;
            $candidate = is_array($json) && ($json['ok'] ?? false) === true && is_array($json['result'] ?? null)
                ? ($json['result']['username'] ?? null) : null;
            if (is_string($candidate) && preg_match('/^[A-Za-z0-9_]{3,64}$/', $candidate)) {
                $username = $candidate;
            }
        } catch (\Throwable $e) {
            // never log the exception: its message contains the bot token
        }
        Cache::put($cacheKey, $username, $username === '' ? 300 : 86400);
        return $username === '' ? null : $username;
    }

    // ---- URLs ---------------------------------------------------------------

    /** Base URL the provider redirects back to (must be registered at the provider). */
    public static function callbackBase(): string
    {
        foreach ([self::setting('oauth_callback_base', ''), config('v2board.app_url')] as $candidate) {
            if (is_string($candidate) && preg_match('#^https?://[^/?\#\s]+#i', trim($candidate))) {
                return rtrim(trim($candidate), '/');
            }
        }
        return rtrim(url('/'), '/');
    }

    public static function callbackUrl(string $provider): string
    {
        return self::callbackBase() . self::COOKIE_PATH . '/' . $provider . '/callback';
    }

    public static function redirectEndpoint(string $provider, array $query = []): string
    {
        $url = self::callbackBase() . self::COOKIE_PATH . '/' . $provider . '/redirect';
        return $query ? $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $url;
    }

    /** URL of the user frontend (same rule as AuthController@token2Login). */
    public static function frontendUrl(string $route, array $query = []): string
    {
        $base = config('v2board.app_url');
        $base = is_string($base) && $base !== '' ? rtrim($base, '/') : rtrim(url('/'), '/');
        $url = $base . '/#/' . $route;
        return $query ? $url . '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986) : $url;
    }

    public static function loginErrorUrl(string $reason): string
    {
        return self::frontendUrl('login', ['oauth_error' => $reason]);
    }

    public static function bindResultUrl(string $provider, ?string $failure = null): string
    {
        $query = ['oauth_bind' => $failure === null ? 'ok' : 'fail', 'provider' => $provider];
        if ($failure !== null) $query['reason'] = $failure;
        return self::frontendUrl('dashboard', $query);
    }

    /**
     * When the browser is not on the callback host, the state cookie would be set on the
     * wrong host. Returns the same endpoint on the callback host, or null if already there.
     */
    public static function hopUrl(Request $request, string $provider, array $query): ?string
    {
        $host = parse_url(self::callbackBase(), PHP_URL_HOST);
        if (!is_string($host) || strcasecmp($host, $request->getHost()) === 0) {
            return null;
        }
        return self::redirectEndpoint($provider, $query);
    }

    // ---- input sanitizers -----------------------------------------------------

    /** Route name inside the SPA to go to after login (never a URL). */
    public static function cleanRedirect($redirect): string
    {
        if (is_string($redirect) && preg_match('#^[A-Za-z0-9][A-Za-z0-9_\-/]{0,63}$#', $redirect) && strpos($redirect, '//') === false) {
            return $redirect;
        }
        return 'dashboard';
    }

    public static function cleanInviteCode($code): ?string
    {
        return is_string($code) && preg_match('/^[A-Za-z0-9]{1,32}$/', $code) ? $code : null;
    }

    // ---- one-time tokens ------------------------------------------------------

    private static function randomToken(): string
    {
        return bin2hex(random_bytes(32));
    }

    /** Atomically consumes a one-time cache entry. */
    private static function consume(string $key)
    {
        $data = Cache::get($key);
        if ($data === null) return null;
        if (!Cache::add($key . '_used', 1, self::STATE_TTL)) return null;
        Cache::forget($key);
        return $data;
    }

    /**
     * Creates the state for an authorization request.
     * @return array [string $state, Cookie $cookie, ?string $codeChallenge]
     */
    public static function createState(Request $request, OAuth2Provider $provider, string $intent, array $data): array
    {
        $nonce = $request->cookies->get(self::COOKIE);
        if (!is_string($nonce) || !preg_match('/^[0-9a-f]{64}$/', $nonce)) {
            $nonce = self::randomToken();
        }
        $state = self::randomToken();
        $verifier = null;
        $challenge = null;
        if ($provider->usesPkce()) {
            $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        }
        Cache::put('ext_oauth_state_' . $state, array_merge($data, [
            'provider' => $provider->name(),
            'intent' => $intent,
            'nonce' => hash('sha256', $nonce),
            'verifier' => $verifier,
            'created_at' => time(),
        ]), self::STATE_TTL);
        $cookie = new Cookie(self::COOKIE, $nonce, time() + self::STATE_TTL, self::COOKIE_PATH, null,
            $request->isSecure(), true, false, Cookie::SAMESITE_LAX);
        return [$state, $cookie, $challenge];
    }

    /** @throws OAuthException */
    public static function consumeState(Request $request, string $provider, $state): array
    {
        if (!is_string($state) || !preg_match('/^[0-9a-f]{64}$/', $state)) {
            throw new OAuthException('state');
        }
        $data = self::consume('ext_oauth_state_' . $state);
        $nonce = $request->cookies->get(self::COOKIE);
        if (!is_array($data)
            || ($data['provider'] ?? null) !== $provider
            || !is_string($nonce) || $nonce === ''
            || !is_string($data['nonce'] ?? null)
            || !hash_equals($data['nonce'], hash('sha256', $nonce))
            || (int)($data['created_at'] ?? 0) < time() - self::STATE_TTL) {
            throw new OAuthException('state');
        }
        return $data;
    }

    public static function createBindTicket(int $userId, string $provider): string
    {
        $ticket = self::randomToken();
        Cache::put('ext_oauth_ticket_' . $ticket, ['user_id' => $userId, 'provider' => $provider], self::TICKET_TTL);
        return $ticket;
    }

    /** @throws OAuthException */
    public static function consumeBindTicket($ticket, string $provider): int
    {
        if (!is_string($ticket) || !preg_match('/^[0-9a-f]{64}$/', $ticket)) {
            throw new OAuthException('state');
        }
        $data = self::consume('ext_oauth_ticket_' . $ticket);
        if (!is_array($data) || ($data['provider'] ?? null) !== $provider || (int)($data['user_id'] ?? 0) <= 0) {
            throw new OAuthException('state');
        }
        return (int)$data['user_id'];
    }

    /** Simple per-IP limiter for the unauthenticated endpoints. @throws OAuthException */
    public static function throttle(Request $request, string $bucket, int $maxPerMinute = 30): void
    {
        $key = 'ext_oauth_rl_' . $bucket . '_' . sha1((string)$request->ip());
        if (RateLimiter::tooManyAttempts($key, $maxPerMinute)) {
            throw new OAuthException('rate_limit');
        }
        RateLimiter::hit($key, 60);
    }
}
