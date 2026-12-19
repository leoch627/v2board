<?php

namespace App\Ext\OAuth;

/**
 * Identity returned by a provider after a successful, verified authorization.
 * Only build it from data that the provider itself vouched for.
 */
class OAuthIdentity
{
    /** @var string */
    public $provider;
    /** @var string stable provider-side account id */
    public $id;
    /** @var string|null display name / login, informational only */
    public $username;
    /** @var string|null lower-cased email, only set when the provider says it is verified */
    public $verifiedEmail;

    public function __construct(string $provider, string $id, ?string $username = null, ?string $verifiedEmail = null)
    {
        if (!preg_match('/^[\x21-\x7e]{1,128}$/', $id)) {
            throw new OAuthException('invalid');
        }
        $this->provider = $provider;
        $this->id = $id;
        $this->username = $username === null ? null : self::clip($username);
        $this->verifiedEmail = self::normalizeEmail($verifiedEmail);
    }

    public static function normalizeEmail($email): ?string
    {
        if (!is_string($email)) return null;
        $email = strtolower(trim($email));
        if ($email === '' || strlen($email) > 64 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        return $email;
    }

    private static function clip(string $value): ?string
    {
        $value = trim(preg_replace('/[\x00-\x1f\x7f]/u', '', $value) ?? '');
        if ($value === '') return null;
        return mb_substr($value, 0, 128);
    }
}
