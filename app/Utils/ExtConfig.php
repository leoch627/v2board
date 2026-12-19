<?php

namespace App\Utils;

/**
 * Collects the public (non-secret!) settings that the extension-layer JS
 * modules need, e.g. a captcha site key or enabled OAuth providers.
 *
 * Each feature contributes a class in app/Ext/PublicConfig/ with
 *     public static function get(string $mode): array   // $mode: 'admin' | 'user'
 * Results are merged into window.V2ExtConfig.publicConfig.
 * NEVER return secrets from these classes: the output is rendered into HTML.
 */
class ExtConfig
{
    public static function publicConfig(string $mode): array
    {
        $result = [];
        foreach (glob(app_path('Ext/PublicConfig/*.php')) ?: [] as $file) {
            $class = 'App\\Ext\\PublicConfig\\' . basename($file, '.php');
            if (!class_exists($class) || !method_exists($class, 'get')) continue;
            try {
                $result = array_merge($result, (array)$class::get($mode));
            } catch (\Throwable $e) {
                // a broken contributor must never break page rendering
            }
        }
        return $result;
    }
}
