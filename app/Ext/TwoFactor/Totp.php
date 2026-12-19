<?php

namespace App\Ext\TwoFactor;

/**
 * Minimal TOTP (RFC 6238) / HOTP (RFC 4226) implementation.
 * Defaults match what authenticator apps expect: HMAC-SHA1, 30 s period, 6 digits.
 */
class Totp
{
    const PERIOD = 30;
    const DIGITS = 6;
    const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    /** Random base32 secret (20 bytes = 160 bits, as recommended by RFC 4226). */
    public static function generateSecret(int $bytes = 20): string
    {
        return self::base32Encode(random_bytes($bytes));
    }

    public static function base32Encode(string $data): string
    {
        $bits = '';
        foreach (str_split($data) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0', STR_PAD_RIGHT))];
        }
        return $data === '' ? '' : $out;
    }

    /** Decodes base32 (case-insensitive, spaces and '=' padding ignored). Returns null on invalid input. */
    public static function base32Decode(string $secret): ?string
    {
        $secret = strtoupper(str_replace([' ', '-', '='], '', $secret));
        if ($secret === '' || strspn($secret, self::ALPHABET) !== strlen($secret)) {
            return null;
        }
        $bits = '';
        foreach (str_split($secret) as $c) {
            $bits .= str_pad(decbin(strpos(self::ALPHABET, $c)), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }

    public static function step(?int $time = null): int
    {
        return intdiv($time ?? time(), self::PERIOD);
    }

    /** HOTP value for a raw (binary) key and counter. */
    public static function hotp(string $key, int $counter, int $digits = self::DIGITS, string $algo = 'sha1'): string
    {
        $msg = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hash = hash_hmac($algo, $msg, $key, true);
        $offset = ord($hash[strlen($hash) - 1]) & 0x0F;
        $value = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string)($value % (10 ** $digits)), $digits, '0', STR_PAD_LEFT);
    }

    /** TOTP code for a base32 secret at the given time step. */
    public static function code(string $secret, int $step, int $digits = self::DIGITS, string $algo = 'sha1'): string
    {
        $key = self::base32Decode($secret);
        if ($key === null) {
            throw new \InvalidArgumentException('invalid base32 secret');
        }
        return self::hotp($key, $step, $digits, $algo);
    }

    /**
     * Checks $code against the steps around $time (±$window) and returns the
     * matching step, or null. Steps <= $afterStep (the last step already used)
     * never match, so the same code cannot be replayed.
     */
    public static function match(string $secret, string $code, ?int $time = null, int $window = 1, int $afterStep = -1): ?int
    {
        $code = preg_replace('/\s+/', '', $code);
        if (!preg_match('/^\d{' . self::DIGITS . '}$/', $code)) {
            return null;
        }
        $key = self::base32Decode($secret);
        if ($key === null) {
            return null;
        }
        $current = self::step($time);
        $found = null;
        // check every step (no early return) so timing does not reveal which one matched
        for ($i = -$window; $i <= $window; $i++) {
            $step = $current + $i;
            if ($step < 0 || $step <= $afterStep) continue;
            if (hash_equals(self::hotp($key, $step), $code) && $found === null) {
                $found = $step;
            }
        }
        return $found;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        $label = rawurlencode($issuer) . ':' . rawurlencode($account);
        return 'otpauth://totp/' . $label . '?' . http_build_query([
            'secret' => $secret,
            'issuer' => $issuer,
            'algorithm' => 'SHA1',
            'digits' => self::DIGITS,
            'period' => self::PERIOD,
        ], '', '&', PHP_QUERY_RFC3986);
    }
}
