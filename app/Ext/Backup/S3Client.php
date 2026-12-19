<?php

namespace App\Ext\Backup;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;

/**
 * Minimal S3 client (PUT / ListObjectsV2 / DELETE) over Laravel's Http
 * facade, so it works with AWS S3, Cloudflare R2, MinIO, etc. and can be
 * faked in tests with Http::fake().
 */
class S3Client
{
    const TIMEOUT = 300;

    private $endpoint;
    private $bucket;
    private $pathStyle;
    private $signer;

    /**
     * @param string $endpoint e.g. https://s3.us-east-1.amazonaws.com or https://<account>.r2.cloudflarestorage.com
     */
    public function __construct(string $endpoint, string $bucket, string $region, string $accessKey, string $secretKey, bool $pathStyle = true)
    {
        $endpoint = rtrim(trim($endpoint), '/');
        if (!preg_match('#^https?://[^/]+$#i', $endpoint)) {
            throw new \InvalidArgumentException('S3 endpoint must be a base URL like https://s3.example.com');
        }
        if (!preg_match('/^[a-z0-9][a-z0-9.\-]{1,61}[a-z0-9]$/', $bucket)) {
            throw new \InvalidArgumentException('invalid S3 bucket name');
        }
        $this->endpoint = $endpoint;
        $this->bucket = $bucket;
        $this->pathStyle = $pathStyle;
        $this->signer = new SigV4($accessKey, $secretKey, $region ?: 'us-east-1', 's3');
    }

    public static function fromConfig(): self
    {
        return new self(
            (string)config('v2board.backup_s3_endpoint', ''),
            (string)config('v2board.backup_s3_bucket', ''),
            (string)(config('v2board.backup_s3_region') ?: 'auto'),
            (string)config('v2board.backup_s3_access_key', ''),
            (string)config('v2board.backup_s3_secret_key', ''),
            (bool)(int)config('v2board.backup_s3_path_style', 1)
        );
    }

    /** URL of an object (key null = the bucket itself). Each key segment is encoded once. */
    public function url(?string $key = null, array $query = []): string
    {
        $path = '';
        if ($key !== null && $key !== '') {
            $path = '/' . implode('/', array_map('rawurlencode', explode('/', ltrim($key, '/'))));
        }
        if ($this->pathStyle) {
            $url = $this->endpoint . '/' . $this->bucket . $path;
        } else {
            $url = preg_replace('#^(https?://)#i', '$1' . $this->bucket . '.', $this->endpoint) . ($path === '' ? '/' : $path);
        }
        if ($query) {
            $url .= '?' . http_build_query($query, '', '&', PHP_QUERY_RFC3986);
        }
        return $url;
    }

    /** Uploads a local file. */
    public function putFile(string $key, string $file, string $contentType = 'application/octet-stream'): void
    {
        $url = $this->url($key);
        $headers = $this->signer->sign('PUT', $url, [
            'Content-Type' => $contentType,
            'Content-Length' => (string)filesize($file),
        ], hash_file('sha256', $file));
        // the body is streamed from disk through Guzzle's own "body" option: Laravel's withBody()
        // only takes strings and would parse_str() the whole archive for its request recorder
        $response = Http::withHeaders($this->sendHeaders($headers))
            ->timeout(self::TIMEOUT)
            ->withOptions(['body' => Utils::streamFor(fopen($file, 'rb'))])
            ->send('PUT', $url);
        $this->ensureOk($response, 'upload');
    }

    /** Lists object keys (with size and modification time) under a prefix, following pagination. */
    public function listObjects(string $prefix = ''): array
    {
        $objects = [];
        $token = null;
        for ($page = 0; $page < 100; $page++) {
            $query = ['list-type' => '2', 'prefix' => $prefix];
            if ($token !== null) $query['continuation-token'] = $token;
            ksort($query);
            $url = $this->url(null, $query);
            $response = Http::withHeaders($this->sendHeaders($this->signer->sign('GET', $url)))
                ->timeout(60)
                ->get($url);
            $this->ensureOk($response, 'list');
            $xml = @simplexml_load_string($response->body());
            if ($xml === false) {
                throw new \RuntimeException('S3 list: unreadable response');
            }
            foreach ($xml->Contents as $item) {
                $objects[] = [
                    'key' => (string)$item->Key,
                    'size' => (int)$item->Size,
                    'last_modified' => strtotime((string)$item->LastModified) ?: null,
                ];
            }
            if ((string)$xml->IsTruncated !== 'true' || (string)$xml->NextContinuationToken === '') {
                break;
            }
            $token = (string)$xml->NextContinuationToken;
        }
        return $objects;
    }

    public function delete(string $key): void
    {
        $url = $this->url($key);
        $response = Http::withHeaders($this->sendHeaders($this->signer->sign('DELETE', $url)))
            ->timeout(60)
            ->delete($url);
        $this->ensureOk($response, 'delete');
    }

    /** Guzzle sets Host itself; everything else is sent as signed. */
    private function sendHeaders(array $signed): array
    {
        unset($signed['host']);
        return $signed;
    }

    private function ensureOk($response, string $what): void
    {
        if ($response->successful()) return;
        $message = '';
        $xml = @simplexml_load_string((string)$response->body());
        if ($xml !== false && isset($xml->Code)) {
            $message = (string)$xml->Code . (isset($xml->Message) ? ': ' . (string)$xml->Message : '');
        }
        throw new \RuntimeException("S3 {$what} failed: HTTP {$response->status()}" . ($message !== '' ? " ({$message})" : ''));
    }
}
