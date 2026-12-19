<?php

namespace App\Ext\OAuth\Providers;

use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\OAuthIdentity;
use Illuminate\Http\Client\Response;

/**
 * Authorization-code flow provider. Implementations must treat every value
 * from the provider as untrusted and validate its type.
 */
abstract class OAuth2Provider
{
    const TIMEOUT = 10;

    /** @var string */
    protected $clientId;
    /** @var string */
    protected $clientSecret;

    public function __construct(string $clientId, string $clientSecret)
    {
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
    }

    abstract public function name(): string;

    abstract public function usesPkce(): bool;

    abstract public function authorizeUrl(string $state, string $redirectUri, ?string $codeChallenge): string;

    /** Exchanges the code and returns the verified identity. Throws OAuthException. */
    abstract public function identity(string $code, string $redirectUri, ?string $codeVerifier): OAuthIdentity;

    /** Decodes a JSON object response or throws. */
    protected function jsonObject(Response $response): array
    {
        if (!$response->successful()) {
            throw new OAuthException('provider');
        }
        $json = json_decode($response->body(), true, 32, JSON_BIGINT_AS_STRING);
        if (!is_array($json) || ($json !== [] && array_keys($json) === range(0, count($json) - 1))) {
            throw new OAuthException('invalid');
        }
        return $json;
    }

    protected function accessToken(array $json): string
    {
        $token = $json['access_token'] ?? null;
        if (!is_string($token) || $token === '' || strlen($token) > 4096 || preg_match('/[\s\x00-\x1f]/', $token)) {
            throw new OAuthException('provider');
        }
        return $token;
    }

    protected static function optionalString($value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
