<?php

namespace App\Http\Controllers\V1\Passport;

use App\Ext\OAuth\OAuthAccountService;
use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\OAuthManager;
use App\Ext\OAuth\TelegramAuth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/**
 * Unauthenticated third-party login endpoints. Browser-facing endpoints never
 * render errors: they redirect to the frontend with a short ?oauth_error=code.
 */
class OAuthController extends Controller
{
    /**
     * GET /passport/oauth/{provider}/redirect?redirect=<spa route>&invite_code=..   (login)
     * GET /passport/oauth/{provider}/redirect?bind_ticket=<ticket>                 (bind, ticket from the user API)
     */
    public function redirect(Request $request, string $provider)
    {
        $bindTicket = $request->query('bind_ticket');
        $isBind = $bindTicket !== null;
        try {
            $client = OAuthManager::oauth2Provider($provider);
            $query = $isBind
                ? ['bind_ticket' => is_string($bindTicket) ? $bindTicket : '']
                : array_filter([
                    'redirect' => OAuthManager::cleanRedirect($request->query('redirect')),
                    'invite_code' => OAuthManager::cleanInviteCode($request->query('invite_code')),
                ]);
            $hop = OAuthManager::hopUrl($request, $provider, $query);
            if ($hop !== null) {
                return redirect()->away($hop);
            }
            OAuthManager::throttle($request, 'redirect');
            if ($isBind) {
                $data = ['user_id' => OAuthManager::consumeBindTicket($bindTicket, $provider)];
                $intent = OAuthManager::INTENT_BIND;
            } else {
                $data = [
                    'redirect' => $query['redirect'],
                    'invite_code' => $query['invite_code'] ?? null,
                ];
                $intent = OAuthManager::INTENT_LOGIN;
            }
            [$state, $cookie, $challenge] = OAuthManager::createState($request, $client, $intent, $data);
            return redirect()->away($client->authorizeUrl($state, OAuthManager::callbackUrl($provider), $challenge))
                ->withCookie($cookie)
                ->header('Cache-Control', 'no-store')
                ->header('Referrer-Policy', 'no-referrer');
        } catch (OAuthException $e) {
            return $this->fail($isBind ? $provider : null, $e->reason());
        }
    }

    /** GET /passport/oauth/{provider}/callback?code=..&state=.. */
    public function callback(Request $request, string $provider)
    {
        try {
            $state = OAuthManager::consumeState($request, $provider, $request->query('state'));
        } catch (OAuthException $e) {
            return $this->fail(null, $e->reason());
        }
        $isBind = ($state['intent'] ?? null) === OAuthManager::INTENT_BIND;
        try {
            if ($request->query('error') !== null) {
                throw new OAuthException('denied');
            }
            $code = $request->query('code');
            if (!is_string($code) || $code === '' || strlen($code) > 2048) {
                throw new OAuthException('invalid');
            }
            $client = OAuthManager::oauth2Provider($provider);
            $identity = $client->identity($code, OAuthManager::callbackUrl($provider), $state['verifier'] ?? null);
            if ($isBind) {
                OAuthAccountService::bind((int)($state['user_id'] ?? 0), $identity);
                $url = OAuthManager::bindResultUrl($provider);
            } else {
                $url = OAuthAccountService::completeLogin($identity, $request, $state);
            }
            return $this->go($url);
        } catch (OAuthException $e) {
            return $this->fail($isBind ? $provider : null, $e->reason());
        }
    }

    /**
     * POST /passport/oauth/telegram/callback  tg_auth=<JSON from the widget's onauth callback>
     * Returns {data: {url}} — the frontend navigates there to finish the login.
     */
    public function telegram(Request $request)
    {
        try {
            if (!OAuthManager::isEnabled('telegram')) {
                throw new OAuthException('disabled');
            }
            OAuthManager::throttle($request, 'telegram');
            $identity = TelegramAuth::verify($request->input('tg_auth'), OAuthManager::telegramBotToken());
            $url = OAuthAccountService::completeLogin($identity, $request, [
                'redirect' => $request->input('redirect'),
                'invite_code' => $request->input('invite_code'),
            ]);
            return response(['data' => ['url' => $url]]);
        } catch (OAuthException $e) {
            return response(['message' => $e->getMessage(), 'reason' => $e->reason()], 400);
        }
    }

    private function go(string $url)
    {
        return redirect()->away($url)
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    private function fail(?string $bindProvider, string $reason)
    {
        return $this->go($bindProvider !== null
            ? OAuthManager::bindResultUrl($bindProvider, $reason)
            : OAuthManager::loginErrorUrl($reason));
    }
}
