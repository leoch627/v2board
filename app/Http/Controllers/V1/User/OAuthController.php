<?php

namespace App\Http\Controllers\V1\User;

use App\Ext\OAuth\OAuthAccountService;
use App\Ext\OAuth\OAuthException;
use App\Ext\OAuth\OAuthManager;
use App\Ext\OAuth\TelegramAuth;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

/** Third-party account bindings of the logged-in user (middleware: user). */
class OAuthController extends Controller
{
    /** GET /user/ext/oauth/bindings */
    public function bindings(Request $request)
    {
        try {
            return response(['data' => OAuthAccountService::bindings((int)$request->user['id'])]);
        } catch (OAuthException $e) {
            return $this->error($e);
        }
    }

    /** POST /user/ext/oauth/bind_url  provider=github|google  ->  {url} to navigate to */
    public function bindUrl(Request $request)
    {
        $provider = $request->input('provider');
        try {
            OAuthManager::oauth2Provider($provider); // enabled + supported, string-typed
            $ticket = OAuthManager::createBindTicket((int)$request->user['id'], $provider);
            return response(['data' => ['url' => OAuthManager::redirectEndpoint($provider, ['bind_ticket' => $ticket])]]);
        } catch (OAuthException $e) {
            return $this->error($e);
        }
    }

    /** POST /user/ext/oauth/telegram/bind  tg_auth=<JSON from the widget's onauth callback> */
    public function bindTelegram(Request $request)
    {
        try {
            if (!OAuthManager::isEnabled('telegram')) {
                throw new OAuthException('disabled');
            }
            $identity = TelegramAuth::verify($request->input('tg_auth'), OAuthManager::telegramBotToken());
            OAuthAccountService::bind((int)$request->user['id'], $identity);
            return response(['data' => true]);
        } catch (OAuthException $e) {
            return $this->error($e);
        }
    }

    /** POST /user/ext/oauth/unbind  provider=github|google|telegram */
    public function unbind(Request $request)
    {
        $provider = $request->input('provider');
        try {
            if (!OAuthManager::isProvider($provider)) {
                throw new OAuthException('invalid');
            }
            OAuthAccountService::unbind((int)$request->user['id'], $provider);
            return response(['data' => true]);
        } catch (OAuthException $e) {
            return $this->error($e);
        }
    }

    private function error(OAuthException $e)
    {
        return response(['message' => $e->getMessage(), 'reason' => $e->reason()], 400);
    }
}
