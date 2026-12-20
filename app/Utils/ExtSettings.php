<?php

namespace App\Utils;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Illuminate\Validation\ValidationException;

/**
 * Registry of extension settings stored in config/v2board.php, so new
 * features don't have to touch the compiled admin UI or ConfigSave::RULES.
 *
 * Each feature adds a class in app/Ext/Settings/ with
 *
 *   public static function definitions(): array
 *   {
 *       return [
 *           'group' => 'turnstile',             // unique group id
 *           'title' => '人机验证',               // shown in admin
 *           'order' => 20,                      // optional
 *           'fields' => [
 *               'captcha_driver' => [
 *                   'label'   => '验证方式',
 *                   'type'    => 'select',      // text|number|switch|select|textarea|password|json
 *                   'options' => ['recaptcha' => 'reCAPTCHA', 'turnstile' => 'Turnstile'],
 *                   'default' => 'recaptcha',
 *                   'rules'   => 'in:recaptcha,turnstile',   // Laravel rules (nullable is added)
 *                   'help'    => '...',
 *               ],
 *           ],
 *       ];
 *   }
 *
 * Read values with config('v2board.<key>', <default>) as usual, or ExtSettings::get().
 */
class ExtSettings
{
    public static function groups(): array
    {
        $groups = [];
        foreach (glob(app_path('Ext/Settings/*.php')) ?: [] as $file) {
            $class = 'App\\Ext\\Settings\\' . basename($file, '.php');
            if (!class_exists($class) || !method_exists($class, 'definitions')) continue;
            $def = $class::definitions();
            if (empty($def['group']) || empty($def['fields'])) continue;
            $groups[] = $def;
        }
        usort($groups, function ($a, $b) {
            return ($a['order'] ?? 100) <=> ($b['order'] ?? 100);
        });
        return $groups;
    }

    public static function fields(): array
    {
        $fields = [];
        foreach (self::groups() as $group) {
            foreach ($group['fields'] as $key => $field) {
                $fields[$key] = $field;
            }
        }
        return $fields;
    }

    public static function get(string $key)
    {
        $fields = self::fields();
        return config('v2board.' . $key, $fields[$key]['default'] ?? null);
    }

    /** Groups with current values, for the admin UI. */
    public static function fetch(): array
    {
        return array_map(function ($group) {
            foreach ($group['fields'] as $key => &$field) {
                $value = config('v2board.' . $key, $field['default'] ?? null);
                if (($field['type'] ?? 'text') === 'password') {
                    // never send secrets back to the browser
                    $field['has_value'] = $value !== null && $value !== '';
                    $value = '';
                }
                $field['value'] = $value;
                unset($field['rules']);
            }
            return $group;
        }, self::groups());
    }

    /** Validate + persist. Only keys that belong to registered fields are written. */
    public static function save(array $input): void
    {
        $fields = self::fields();
        $rules = [];
        $data = [];
        foreach ($fields as $key => $field) {
            if (!array_key_exists($key, $input)) continue;
            $value = $input[$key];
            $type = $field['type'] ?? 'text';
            if ($type === 'password' && ($value === null || $value === '')) {
                continue; // empty secret field = keep the stored value
            }
            if ($type === 'switch') {
                $value = (int)(bool)$value;
            } elseif ($type === 'number' && $value !== null && $value !== '') {
                $value = is_numeric($value) ? $value + 0 : $value;
            } elseif ($type === 'json' && is_string($value)) {
                $decoded = trim($value) === '' ? null : json_decode($value, true);
                if (trim($value) !== '' && json_last_error() !== JSON_ERROR_NONE) {
                    throw ValidationException::withMessages([$key => ($field['label'] ?? $key) . ' 不是合法的 JSON']);
                }
                $value = $decoded;
            }
            if ($value === '') $value = null;
            $data[$key] = $value;
            $rule = $field['rules'] ?? null;
            $rules[$key] = $rule ? (is_array($rule) ? array_merge(['nullable'], $rule) : 'nullable|' . $rule) : 'nullable';
        }
        validator($data, $rules)->validate();
        self::write($data);
    }

    /** Merge $values into config/v2board.php and refresh the config cache. */
    public static function write(array $values): void
    {
        $config = config('v2board') ?? [];
        foreach ($values as $key => $value) {
            $config[$key] = $value;
        }
        if (app()->environment('testing')) {
            config(['v2board' => $config]);
            return;
        }
        $export = var_export($config, true);
        if (!File::put(base_path('config/v2board.php'), "<?php\n return $export ;")) {
            abort(500, '修改失败');
        }
        if (function_exists('opcache_reset')) {
            @opcache_reset();
        }
        Artisan::call('config:cache');
        // 与系统配置保存一致：让常驻的 webman worker 重启以加载新配置，否则节点配置等接口仍读旧值
        if (\Illuminate\Support\Facades\Cache::has('WEBMANPID')) {
            $pid = \Illuminate\Support\Facades\Cache::get('WEBMANPID');
            \Illuminate\Support\Facades\Cache::forget('WEBMANPID');
            if (function_exists('posix_kill')) {
                @posix_kill($pid, 15);
            }
        }
    }
}
