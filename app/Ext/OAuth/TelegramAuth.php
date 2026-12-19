<?php

namespace App\Ext\OAuth;

use Illuminate\Support\Facades\Cache;

/**
 * Verifies data produced by the Telegram Login Widget, see
 * https://core.telegram.org/widgets/login#checking-authorization
 */
class TelegramAuth
{
    const MAX_AGE = 86400;      // auth_date must not be older than one day
    const MAX_SKEW = 300;       // tolerate small clock differences into the future
    const MAX_FIELDS = 16;

    /**
     * @param mixed $payload JSON string (or array) exactly as the widget passed it to the onauth callback
     * @throws OAuthException
     */
    public static function verify($payload, string $botToken, ?int $now = null): OAuthIdentity
    {
        $now = $now ?? time();
        if ($botToken === '') {
            throw new OAuthException('disabled');
        }
        if (is_string($payload)) {
            if (strlen($payload) > 4096) throw new OAuthException('invalid');
            $payload = json_decode($payload, true, 4, JSON_BIGINT_AS_STRING);
        }
        if (!is_array($payload) || count($payload) > self::MAX_FIELDS) {
            throw new OAuthException('invalid');
        }
        $hash = $payload['hash'] ?? null;
        if (!is_string($hash) || !preg_match('/^[0-9a-f]{64}$/', $hash)) {
            throw new OAuthException('invalid');
        }
        $fields = [];
        foreach ($payload as $key => $value) {
            if ($key === 'hash') continue;
            if (!is_string($key) || !preg_match('/^[a-z_]{1,32}$/', $key)) {
                throw new OAuthException('invalid');
            }
            if (is_int($value)) {
                $value = (string)$value;
            }
            if (!is_string($value) || strlen($value) > 1024) {
                throw new OAuthException('invalid');
            }
            $fields[$key] = $value;
        }
        ksort($fields, SORT_STRING);
        $lines = [];
        foreach ($fields as $key => $value) {
            $lines[] = $key . '=' . $value;
        }
        $expected = hash_hmac('sha256', implode("\n", $lines), hash('sha256', $botToken, true));
        if (!hash_equals($expected, $hash)) {
            throw new OAuthException('invalid');
        }

        $id = $fields['id'] ?? '';
        $authDate = $fields['auth_date'] ?? '';
        if (!preg_match('/^[1-9][0-9]{0,19}$/', $id) || !preg_match('/^[0-9]{1,12}$/', $authDate)) {
            throw new OAuthException('invalid');
        }
        $authDate = (int)$authDate;
        if ($authDate < $now - self::MAX_AGE || $authDate > $now + self::MAX_SKEW) {
            throw new OAuthException('state');
        }
        // every signed payload may be used once (protects against replays of leaked data)
        if (!Cache::add('ext_oauth_tg_used_' . $hash, 1, self::MAX_AGE + self::MAX_SKEW)) {
            throw new OAuthException('state');
        }
        $username = $fields['username'] ?? trim(($fields['first_name'] ?? '') . ' ' . ($fields['last_name'] ?? ''));
        return new OAuthIdentity('telegram', $id, $username === '' ? null : $username, null);
    }
}
