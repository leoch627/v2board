<?php

namespace App\Ext\OAuth\Providers;

use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\OAuthIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GoogleProvider extends OAuth2Provider
{
    const AUTHORIZE_URL = 'https://accounts.google.com/o/oauth2/v2/auth';
    const TOKEN_URL = 'https://oauth2.googleapis.com/token';
    const USERINFO_URL = 'https://openidconnect.googleapis.com/v1/userinfo';

    public function name(): string
    {
        return 'google';
    }

    public function usesPkce(): bool
    {
        return true;
    }

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeChallenge): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => 'openid email profile',
            'state' => $state,
            'code_challenge' => $codeChallenge,
            'code_challenge_method' => 'S256',
            'prompt' => 'select_account',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function identity(string $code, string $redirectUri, ?string $codeVerifier): OAuthIdentity
    {
        if ($codeVerifier === null || $codeVerifier === '') {
            throw new OAuthException('state');
        }
        try {
            $token = $this->accessToken($this->jsonObject(
                Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'code' => $code,
                    'code_verifier' => $codeVerifier,
                    'redirect_uri' => $redirectUri,
                    'grant_type' => 'authorization_code',
                ])
            ));
            $info = $this->jsonObject(
                Http::withToken($token)->acceptJson()->timeout(self::TIMEOUT)->get(self::USERINFO_URL)
            );
        } catch (ConnectionException $e) {
            throw new OAuthException('provider', $e);
        }
        $sub = $info['sub'] ?? null;
        if (!is_string($sub) || $sub === '') {
            throw new OAuthException('invalid');
        }
        $verified = $info['email_verified'] ?? null;
        $verified = $verified === true || $verified === 'true';
        $email = $verified ? self::optionalString($info['email'] ?? null) : null;
        $name = self::optionalString($info['name'] ?? null) ?? $email;
        return new OAuthIdentity('google', $sub, $name, $email);
    }
}
