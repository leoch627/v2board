<?php

namespace App\Services\Audit;

use Illuminate\Http\UploadedFile;

/**
 * Masks secrets in request parameters before they are written to the audit log.
 * Works recursively on nested arrays, truncates large values and replaces a
 * given secret string (the admin secure_path) wherever it appears.
 */
class ParamMasker
{
    const MASK = '******';
    const MAX_STRING = 500;
    const MAX_ITEMS = 50;
    const MAX_DEPTH = 6;

    /** keys that are masked when equal (case-insensitive) */
    const SENSITIVE_KEYS = [
        'password', 'passwd', 'pwd', 'pass', 'old_password', 'new_password',
        'token', 'secret', 'key', 'auth_data', 'authorization', 'cookie', 'session',
        'app_key', 'email_password', 'telegram_bot_token', 'server_token',
        'secure_path', 'frontend_admin_path', 'recaptcha_key', 'turnstile_secret',
        'private_key', 'public_key', 'api_key', 'apikey', 'apitoken', 'signature', 'sign',
        'otp', 'totp', 'mfa_code', 'two_factor_code', 'email_code', 'recovery_code',
        'stripe_sk_live', 'stripe_webhook_key',
    ];

    /** substrings / suffixes that make a key sensitive */
    const SENSITIVE_PATTERN = '/(passw|secret|token|private|credential|auth_data|authorization|cookie|signature|apikey|api_key|webhook|salt|hmac|_sk_|sk_live|_key$|^key_|_pwd$|(^|_)pass($|_)|(^|_)dsn$)/i';

    /** non-secret keys that would otherwise match SENSITIVE_PATTERN */
    const SAFE_KEYS = [
        'password_limit_enable', 'password_limit_count', 'password_limit_expire',
        'recaptcha_site_key', 'turnstile_site_key', 'stripe_pk_live',
    ];

    public static function isSensitiveKey($key): bool
    {
        if (!is_string($key) || $key === '') {
            return false;
        }
        $lower = strtolower($key);
        if (in_array($lower, self::SAFE_KEYS, true)) {
            return false;
        }
        if (in_array($lower, self::SENSITIVE_KEYS, true)) {
            return true;
        }
        return (bool)preg_match(self::SENSITIVE_PATTERN, $lower);
    }

    /**
     * @param array $params raw request input
     * @param string[] $scrub strings that must never be stored (replaced by "{admin}")
     */
    public static function mask(array $params, array $scrub = []): array
    {
        $scrub = array_values(array_filter($scrub, function ($s) {
            return is_string($s) && strlen($s) >= 6;
        }));
        return self::maskArray($params, $scrub, 0);
    }

    private static function maskArray(array $params, array $scrub, int $depth): array
    {
        $result = [];
        $count = 0;
        $total = count($params);
        foreach ($params as $key => $value) {
            if ($count >= self::MAX_ITEMS) {
                $result['__truncated__'] = ($total - $count) . ' more items';
                break;
            }
            $count++;
            $safeKey = is_string($key) ? self::scrub(self::truncate($key, 100), $scrub) : $key;
            if (self::isSensitiveKey($key)) {
                $result[$safeKey] = ($value === null || $value === '' || $value === []) ? $value : self::MASK;
                continue;
            }
            $result[$safeKey] = self::maskValue($value, $scrub, $depth + 1);
        }
        return $result;
    }

    private static function maskValue($value, array $scrub, int $depth)
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_DEPTH) {
                return '[depth limit]';
            }
            return self::maskArray($value, $scrub, $depth);
        }
        if ($value instanceof UploadedFile) {
            return '[file: ' . self::scrub(self::truncate((string)$value->getClientOriginalName(), 100), $scrub)
                . ', ' . (int)$value->getSize() . ' bytes]';
        }
        if (is_object($value)) {
            return '[object ' . get_class($value) . ']';
        }
        if (is_string($value)) {
            return self::scrub(self::truncate($value, self::MAX_STRING), $scrub);
        }
        return $value; // int, float, bool, null
    }

    private static function truncate(string $value, int $max): string
    {
        $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        $length = mb_strlen($value);
        if ($length <= $max) {
            return $value;
        }
        return mb_substr($value, 0, $max) . '…[truncated ' . $length . ' chars]';
    }

    private static function scrub(string $value, array $scrub): string
    {
        foreach ($scrub as $secret) {
            if (stripos($value, $secret) !== false) {
                $value = str_ireplace($secret, '{admin}', $value);
            }
        }
        return $value;
    }
}
