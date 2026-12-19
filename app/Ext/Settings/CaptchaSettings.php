<?php

namespace App\Ext\Settings;

use App\Ext\Captcha\CaptchaService;

/** Captcha provider (reCAPTCHA / Turnstile / hCaptcha) and the pages it protects. */
class CaptchaSettings
{
    public static function definitions(): array
    {
        return [
            'group' => 'captcha',
            'title' => '人机验证',
            'order' => 41,
            'fields' => [
                'captcha_provider' => [
                    'label' => '验证服务',
                    'type' => 'select',
                    'options' => [
                        'recaptcha' => 'Google reCAPTCHA v2',
                        'turnstile' => 'Cloudflare Turnstile',
                        'hcaptcha' => 'hCaptcha',
                    ],
                    'default' => 'recaptcha',
                    'rules' => 'in:recaptcha,turnstile,hcaptcha',
                ],
                'captcha_site_key' => [
                    'label' => '站点密钥 (Site Key)',
                    'type' => 'text',
                    'rules' => 'string|max:255',
                    'help' => '公开密钥，会下发到前端。选择 reCAPTCHA 且留空时沿用系统配置中的 reCAPTCHA 密钥',
                ],
                'captcha_secret_key' => [
                    'label' => '服务端密钥 (Secret Key)',
                    'type' => 'password',
                    'rules' => 'string|max:255',
                    'help' => '留空不修改。选择 reCAPTCHA 且未填写时沿用系统配置中的 reCAPTCHA 密钥',
                ],
                'captcha_scene_register' => [
                    'label' => '注册时验证',
                    'type' => 'switch',
                    'default' => CaptchaService::sceneDefault('register'),
                    'help' => '保存前跟随系统配置中的「启用 reCAPTCHA」开关；保存后以此处为准',
                ],
                'captcha_scene_email_verify' => [
                    'label' => '发送邮箱验证码时验证',
                    'type' => 'switch',
                    'default' => CaptchaService::sceneDefault('email_verify'),
                    'help' => '保存前跟随系统配置中的「启用 reCAPTCHA」开关；保存后以此处为准',
                ],
                'captcha_scene_login' => [
                    'label' => '登录时验证',
                    'type' => 'switch',
                    'default' => 0,
                    'help' => '用户端与管理端登录都会弹出验证窗口。注意：不支持人机验证的第三方客户端将无法登录',
                ],
                'captcha_scene_forget' => [
                    'label' => '重置密码时验证',
                    'type' => 'switch',
                    'default' => 0,
                ],
            ],
        ];
    }
}
