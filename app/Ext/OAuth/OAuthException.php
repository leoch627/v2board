<?php

namespace App\Ext\OAuth;

/**
 * A user-facing OAuth failure. $reason is a short machine code that is put in
 * the frontend URL (?oauth_error=<reason>) and mapped to a message by the JS
 * module, so no free text ever travels through the URL.
 */
class OAuthException extends \RuntimeException
{
    const MESSAGES = [
        'state' => '登录请求已过期或无效，请重新发起',
        'denied' => '已取消第三方授权',
        'provider' => '与第三方平台通信失败，请稍后再试',
        'disabled' => '该登录方式未启用',
        'invalid' => '第三方返回的数据无效',
        'not_bound' => '该第三方账号尚未绑定任何账户，请先使用邮箱密码登录，并在「第三方账号绑定」中绑定',
        'banned' => '该账户已被封禁',
        'email_exists' => '该邮箱已注册，请使用邮箱密码登录后在「第三方账号绑定」中绑定',
        'no_email' => '第三方账号未提供已验证的邮箱，无法自动注册',
        'register_closed' => '当前暂不开放注册',
        'invite_required' => '注册需要邀请码，请通过邀请链接注册',
        'invite_invalid' => '邀请码无效',
        'email_not_allowed' => '该邮箱不在允许注册的范围内',
        'register_limit' => '注册过于频繁，请稍后再试',
        'ambiguous' => '该 Telegram 账号关联了多个账户，请先使用邮箱密码登录后重新绑定',
        'taken' => '该第三方账号已绑定其他账户',
        'exists' => '当前账户已绑定该平台的其他账号，请先解绑',
        'user' => '账户不存在',
        'unbound' => '尚未绑定该平台账号',
        'rate_limit' => '操作过于频繁，请稍后再试',
        'failed' => '操作失败，请稍后再试',
    ];

    /** @var string */
    private $reason;

    public function __construct(string $reason, ?\Throwable $previous = null)
    {
        if (!isset(self::MESSAGES[$reason])) {
            $reason = 'failed';
        }
        $this->reason = $reason;
        parent::__construct(self::MESSAGES[$reason], 0, $previous);
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
