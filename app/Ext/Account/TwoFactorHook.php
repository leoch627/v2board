<?php

namespace App\Ext\Account;

use App\Models\User;

/**
 * Optional integration with the two-factor feature (another workstream).
 *
 * If App\Ext\TwoFactor\TwoFactorService exists, sensitive account actions require
 * a 'code' when isEnabled($user) is true, checked with verify($user, $code).
 * Both methods may be static or instance methods (instances are resolved
 * through the container). Without the class nothing is required.
 */
class TwoFactorHook
{
    const SERVICE = 'App\\Ext\\TwoFactor\\TwoFactorService';

    public static function available(): bool
    {
        return class_exists(self::SERVICE);
    }

    public static function required(User $user): bool
    {
        if (!self::available()) {
            return false;
        }
        return (bool)self::call('isEnabled', [$user]);
    }

    public static function verify(User $user, $code): bool
    {
        if (!is_string($code) || $code === '') {
            return false;
        }
        return (bool)self::call('verify', [$user, $code]);
    }

    private static function call(string $method, array $args)
    {
        $class = self::SERVICE;
        if (!method_exists($class, $method)) {
            // the feature exists but does not offer the method: fail closed
            throw new \RuntimeException('two-factor service has no ' . $method . '()');
        }
        $ref = new \ReflectionMethod($class, $method);
        if ($ref->isStatic()) {
            return $class::$method(...$args);
        }
        return app($class)->$method(...$args);
    }
}
