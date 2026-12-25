<?php

namespace App\Ext\V2node;

use App\Ext\Settings\V2nodeSettings;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * v2node 部署脚本和 Release 包的面板缓存：节点只连面板就能安装，不需要访问 GitHub。
 *
 * - 只有「当前最新版本」会触发下载，且文件名是白名单，外人不能借此占满磁盘；
 * - 包按 GitHub API 给出的 SHA256 摘要校验后才落盘（临时文件 + rename）；
 * - 脚本和版本信息缓存 10 分钟，GitHub 连不上时继续用上一份，1 分钟后再试。
 */
class PackageStore
{
    const REPO = 'leoch627/v2node';
    const ASSETS = ['v2node-linux-64.zip', 'v2node-linux-arm64-v8a.zip', 'SHA256SUMS'];
    const TTL = 600;
    const RETRY_AFTER_FAILURE = 60;
    const KEEP_TAGS = 2;

    public static function dir(): string
    {
        return storage_path('app/v2node');
    }

    public static function validTag(string $tag): bool
    {
        return preg_match('/\Av?[0-9][A-Za-z0-9._-]{0,63}\z/', $tag) === 1 && strpos($tag, '..') === false;
    }

    /** Deploy script body, or null when GitHub is unreachable and nothing is cached. */
    public static function script(): ?string
    {
        return self::cached('deploy.sh', function () {
            $body = Http::timeout(20)->get(V2nodeSettings::DEFAULT_SCRIPT_URL)->throw()->body();
            if (strpos($body, '#!') !== 0) {
                throw new \RuntimeException('unexpected deploy.sh content');
            }
            return $body;
        });
    }

    /** @return array{tag:string,assets:array<string,string>}|null assets: name => sha256 */
    public static function release(): ?array
    {
        $json = self::cached('release.json', function () {
            $data = Http::timeout(20)->withHeaders(['User-Agent' => 'v2board'])
                ->get('https://api.github.com/repos/' . self::REPO . '/releases/latest')->throw()->json();
            $tag = (string)($data['tag_name'] ?? '');
            if (!self::validTag($tag)) {
                throw new \RuntimeException('unexpected release tag');
            }
            $assets = [];
            foreach ($data['assets'] ?? [] as $asset) {
                if (in_array($asset['name'] ?? '', self::ASSETS, true)
                    && preg_match('/\Asha256:([0-9a-f]{64})\z/', (string)($asset['digest'] ?? ''), $m)) {
                    $assets[$asset['name']] = $m[1];
                }
            }
            return json_encode(['tag' => $tag, 'assets' => $assets]);
        });
        $release = $json === null ? null : json_decode($json, true);
        return is_array($release) && isset($release['tag'], $release['assets']) ? $release : null;
    }

    /**
     * Path of a release asset on disk, fetching it first if it belongs to the latest release.
     * null = not found; throws PackageBusyException while another request is downloading it.
     */
    public static function package(string $tag, string $asset): ?string
    {
        if (!self::validTag($tag) || !in_array($asset, self::ASSETS, true)) {
            return null;
        }
        $path = self::dir() . '/pkg/' . $tag . '/' . $asset;
        $release = self::release();
        if (self::fresh($path, $tag, $asset, $release)) {
            return $path;
        }
        if (!$release || $release['tag'] !== $tag || !isset($release['assets'][$asset])) {
            return null;
        }
        $lock = self::lock($asset);
        if (!$lock) {
            throw new PackageBusyException();
        }
        try {
            clearstatcache();
            if (self::fresh($path, $tag, $asset, $release)) {
                return $path;
            }
            $failed = self::dir() . '/' . $asset . '.failed';
            if (is_file($failed) && time() - filemtime($failed) < self::RETRY_AFTER_FAILURE) {
                return null;
            }
            try {
                @set_time_limit(240);
                $body = Http::timeout(180)
                    ->get('https://github.com/' . self::REPO . '/releases/download/' . $tag . '/' . $asset)
                    ->throw()->body();
                if (!hash_equals($release['assets'][$asset], hash('sha256', $body))) {
                    throw new \RuntimeException('sha256 mismatch');
                }
                self::write($path, $body);
                self::write($path . '.sha256', $release['assets'][$asset]);
            } catch (\Throwable $e) {
                Log::warning('v2node package fetch failed: ' . $tag . '/' . $asset . ': ' . $e->getMessage());
                @touch($failed);
                return null;
            }
            @unlink($failed);
            self::prune($tag);
            return $path;
        } finally {
            fclose($lock);
        }
    }

    /** 缓存的包可用；同一个版本重新发布过（摘要变了）就要重新下载。 */
    private static function fresh(string $path, string $tag, string $asset, ?array $release): bool
    {
        if (!is_file($path)) {
            return false;
        }
        if (!$release || $release['tag'] !== $tag || !isset($release['assets'][$asset])) {
            return true;
        }
        $have = is_file($path . '.sha256') ? (string)file_get_contents($path . '.sha256') : hash_file('sha256', $path);
        return hash_equals($release['assets'][$asset], $have);
    }

    /** Small file cached for TTL seconds; the last good copy outlives GitHub outages. */
    private static function cached(string $name, callable $fetch): ?string
    {
        $path = self::dir() . '/' . $name;
        $stamp = $path . '.next'; // mtime = 下次允许刷新的时间
        clearstatcache();
        $have = is_file($path);
        if (!is_file($stamp) || filemtime($stamp) <= time()) {
            $lock = self::lock($name);
            if ($lock) {
                try {
                    $body = $fetch();
                    self::write($path, $body);
                    @touch($stamp, time() + self::TTL);
                    return $body;
                } catch (\Throwable $e) {
                    Log::warning('v2node ' . $name . ' refresh failed: ' . $e->getMessage());
                    @touch($stamp, time() + self::RETRY_AFTER_FAILURE);
                } finally {
                    fclose($lock);
                }
            } elseif (!$have) {
                throw new PackageBusyException();
            }
        }
        return $have ? (string)file_get_contents($path) : null;
    }

    /** @return resource|null non-blocking, so a slow download never ties up other workers */
    private static function lock(string $name)
    {
        File::ensureDirectoryExists(self::dir());
        $fp = @fopen(self::dir() . '/' . $name . '.lock', 'c');
        if (!$fp) {
            throw new \RuntimeException(self::dir() . ' is not writable');
        }
        if (!flock($fp, LOCK_EX | LOCK_NB)) {
            fclose($fp);
            return null;
        }
        return $fp;
    }

    private static function write(string $path, string $body): void
    {
        File::ensureDirectoryExists(dirname($path));
        $tmp = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, $body) !== strlen($body) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new \RuntimeException('cannot write ' . $path);
        }
    }

    private static function prune(string $current): void
    {
        $dirs = array_filter(File::directories(self::dir() . '/pkg'), function ($d) use ($current) {
            return basename($d) !== $current;
        });
        usort($dirs, function ($a, $b) { return filemtime($b) <=> filemtime($a); });
        foreach (array_slice($dirs, self::KEEP_TAGS - 1) as $dir) {
            File::deleteDirectory($dir);
        }
    }
}
