<?php

namespace App\Http\Controllers\V1\Guest;

use App\Ext\V2node\PackageBusyException;
use App\Ext\V2node\PackageStore;
use App\Http\Controllers\Controller;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;

/** Public mirror of the v2node deploy script and release packages (no secrets in any response). */
class V2nodePackageController extends Controller
{
    public function script(Request $request)
    {
        return $this->serve($request, 'meta', 60, function () {
            return PackageStore::script();
        }, 'text/plain; charset=utf-8');
    }

    public function latest(Request $request)
    {
        return $this->serve($request, 'meta', 60, function () {
            $release = PackageStore::release();
            return $release ? $release['tag'] . "\n" : null;
        }, 'text/plain; charset=utf-8');
    }

    public function package(Request $request, $tag, $asset)
    {
        return $this->serve($request, 'pkg', 20, function () use ($tag, $asset) {
            $path = PackageStore::package((string)$tag, (string)$asset);
            if ($path === null) {
                return null;
            }
            // 所有来源合计每分钟最多 30 个包，免得有人反复下载占满带宽和 php-fpm；超出时节点会改走 GitHub
            $limiter = app(RateLimiter::class);
            if ($limiter->tooManyAttempts('ext_v2node_pkg_all', 30)) {
                throw new PackageBusyException();
            }
            $limiter->hit('ext_v2node_pkg_all', 60);
            return (string)file_get_contents($path);
        }, 'application/octet-stream');
    }

    // 返回普通 Response（不用 BinaryFileResponse）：CORS 中间件要用 header()，webman 也要拿到完整内容
    private function serve(Request $request, string $bucket, int $perMinute, callable $body, string $type)
    {
        $limiter = app(RateLimiter::class);
        $key = 'ext_v2node_pkg_' . $bucket . '_' . sha1((string)$request->ip());
        if ($limiter->tooManyAttempts($key, $perMinute)) {
            return $this->text("rate limited\n", 429)->header('Retry-After', max(1, $limiter->availableIn($key)));
        }
        $limiter->hit($key, 60);
        try {
            $content = $body();
        } catch (PackageBusyException $e) {
            return $this->text("downloading, retry shortly\n", 503)->header('Retry-After', 5);
        } catch (\Throwable $e) {
            report($e);
            return $this->text("unavailable\n", 500);
        }
        if ($content === null) {
            return $this->text("not available\n", 404);
        }
        return $this->text($content, 200, $type)->header('Content-Length', strlen($content));
    }

    private function text(string $content, int $status, string $type = 'text/plain; charset=utf-8')
    {
        return response($content, $status)
            ->header('Content-Type', $type)
            ->header('X-Content-Type-Options', 'nosniff')
            ->header('Cache-Control', 'no-store');
    }
}
