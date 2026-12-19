<?php

namespace App\Ext\OAuth\Providers;

use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\OAuthIdentity;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

class GithubProvider extends OAuth2Provider
{
    const AUTHORIZE_URL = 'https://github.com/login/oauth/authorize';
    const TOKEN_URL = 'https://github.com/login/oauth/access_token';
    const USER_URL = 'https://api.github.com/user';
    const EMAILS_URL = 'https://api.github.com/user/emails';

    public function name(): string
    {
        return 'github';
    }

    public function usesPkce(): bool
    {
        return false;
    }

    public function authorizeUrl(string $state, string $redirectUri, ?string $codeChallenge): string
    {
        return self::AUTHORIZE_URL . '?' . http_build_query([
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'scope' => 'read:user user:email',
            'state' => $state,
            'allow_signup' => 'false',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    public function identity(string $code, string $redirectUri, ?string $codeVerifier): OAuthIdentity
    {
        try {
            $token = $this->accessToken($this->jsonObject(
                Http::asForm()->acceptJson()->timeout(self::TIMEOUT)->post(self::TOKEN_URL, [
                    'client_id' => $this->clientId,
                    'client_secret' => $this->clientSecret,
                    'code' => $code,
                    'redirect_uri' => $redirectUri,
                ])
            ));
            $api = Http::withToken($token)->timeout(self::TIMEOUT)->withHeaders([
                'Accept' => 'application/vnd.github+json',
                'User-Agent' => 'V2Board-OAuth',
                'X-GitHub-Api-Version' => '2022-11-28',
            ]);
            $user = $this->jsonObject($api->get(self::USER_URL));
            $id = $user['id'] ?? null;
            if (is_string($id) && ctype_digit($id)) {
                $id = (int)$id;
            }
            if (!is_int($id) || $id <= 0) {
                throw new OAuthException('invalid');
            }
            $login = self::optionalString($user['login'] ?? null);

            $email = null;
            $emailsResponse = $api->get(self::EMAILS_URL);
            if ($emailsResponse->successful()) {
                $emails = json_decode($emailsResponse->body(), true, 8);
                if (is_array($emails)) {
                    foreach ($emails as $item) {
                        // only the primary address, and only if GitHub verified it
                        if (is_array($item)
                            && ($item['primary'] ?? null) === true
                            && ($item['verified'] ?? null) === true
                            && is_string($item['email'] ?? null)) {
                            $email = $item['email'];
                            break;
                        }
                    }
                }
            }
            return new OAuthIdentity('github', (string)$id, $login, $email);
        } catch (ConnectionException $e) {
            throw new OAuthException('provider', $e);
        }
    }
}
