<?php

namespace App\Ext\Captcha;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;

/**
 * Human verification for the passport endpoints: Google reCAPTCHA (v2),
 * Cloudflare Turnstile or hCaptcha, verified server side through the Http facade.
 *
 * Scenes: register, email_verify (send email code), login, forget (reset password).
 * register / email_verify default to the core "recaptcha_enable" switch, so
 * existing installations keep their behaviour until the new settings are saved.
 * The token is read from `captcha_data` (ext module) or `recaptcha_data` (core bundle).
 */
class CaptchaService
{
    const PROVIDERS = ['recaptcha', 'turnstile', 'hcaptcha'];
    const SCENES = ['register', 'email_verify', 'login', 'forget'];

    const VERIFY_URLS = [
        'recaptcha' => 'https://www.google.com/recaptcha/api/siteverify',
        'turnstile' => 'https://challenges.cloudflare.com/turnstile/v0/siteverify',
        'hcaptcha' => 'https://api.hcaptcha.com/siteverify',
    ];

    public static function provider(): string
    {
        $provider = config('v2board.captcha_provider', 'recaptcha');
        return in_array($provider, self::PROVIDERS, true) ? $provider : 'recaptcha';
    }

    public static function siteKey(): ?string
    {
        $key = config('v2board.captcha_site_key');
        if (($key === null || $key === '') && self::provider() === 'recaptcha') {
            $key = config('v2board.recaptcha_site_key');
        }
        return $key === null || $key === '' ? null : (string)$key;
    }

    private static function secret(): ?string
    {
        $secret = config('v2board.captcha_secret_key');
        if (($secret === null || $secret === '') && self::provider() === 'recaptcha') {
            $secret = config('v2board.recaptcha_key');
        }
        return $secret === null || $secret === '' ? null : (string)$secret;
    }

    public static function sceneDefault(string $scene): int
    {
        return in_array($scene, ['register', 'email_verify'], true)
            ? (int)(bool)(int)config('v2board.recaptcha_enable', 0)
            : 0;
    }

    public static function sceneEnabled(string $scene): bool
    {
        if (!in_array($scene, self::SCENES, true)) {
            return false;
        }
        $value = config('v2board.captcha_scene_' . $scene);
        return (bool)(int)($value === null || $value === '' ? self::sceneDefault($scene) : $value);
    }

    /**
     * Whether the core user bundle should draw its own reCAPTCHA widget
     * (guest/comm/config is_recaptcha): only for the reCAPTCHA provider; it
     * covers the register button and the "send email code" buttons.
     */
    public static function bundleRecaptcha(): bool
    {
        return self::provider() === 'recaptcha'
            && (self::sceneEnabled('register') || self::sceneEnabled('email_verify'));
    }

    /** Aborts with the usual error when the scene is protected and the token does not verify. */
    public static function check(string $scene, Request $request): void
    {
        if (!self::sceneEnabled($scene)) {
            return;
        }
        $token = $request->input('captcha_data');
        if (!is_string($token) || $token === '') {
            $token = $request->input('recaptcha_data');
        }
        if (!self::verifyToken(is_string($token) ? $token : '', $request->ip())) {
            abort(500, __('Invalid code is incorrect'));
        }
    }

    public static function verifyToken(string $token, ?string $ip = null): bool
    {
        $secret = self::secret();
        if ($token === '' || strlen($token) > 4096 || $secret === null) {
            return false;
        }
        $provider = self::provider();
        $payload = array_filter([
            'secret' => $secret,
            'response' => $token,
            'remoteip' => $ip,
            'sitekey' => $provider === 'hcaptcha' ? self::siteKey() : null,
        ], function ($v) {
            return $v !== null && $v !== '';
        });
        try {
            $response = Http::asForm()->timeout(8)->post(self::VERIFY_URLS[$provider], $payload);
            return $response->successful() && $response->json('success') === true;
        } catch (\Throwable $e) {
            return false; // provider unreachable: fail closed
        }
    }
}
