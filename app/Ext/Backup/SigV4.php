<?php

namespace App\Ext\Backup;

/**
 * AWS Signature Version 4 request signing (header based), enough for S3 and
 * S3-compatible stores such as Cloudflare R2. No AWS SDK needed.
 *
 * https://docs.aws.amazon.com/general/latest/gr/sigv4-create-canonical-request.html
 */
class SigV4
{
    const ALGORITHM = 'AWS4-HMAC-SHA256';
    const EMPTY_PAYLOAD_HASH = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    private $accessKey;
    private $secretKey;
    private $region;
    private $service;

    public function __construct(string $accessKey, string $secretKey, string $region, string $service = 's3')
    {
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->region = $region;
        $this->service = $service;
    }

    /**
     * Returns the headers to send: the given ones plus Host, X-Amz-Date,
     * X-Amz-Content-Sha256 (S3 only) and Authorization.
     *
     * @param string $url full URL; path and query must already be URI-encoded the way they are sent
     * @param array $headers name => value
     * @param string|null $payloadHash hex sha256 of the body (null = empty body)
     * @param int|null $time unix time (for tests)
     */
    public function sign(string $method, string $url, array $headers = [], ?string $payloadHash = null, ?int $time = null): array
    {
        $parts = parse_url($url);
        $host = $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '');
        $time = $time ?? time();
        $amzDate = gmdate('Ymd\THis\Z', $time);
        $date = substr($amzDate, 0, 8);
        $payloadHash = $payloadHash ?? self::EMPTY_PAYLOAD_HASH;

        $headers = array_change_key_case($headers, CASE_LOWER);
        $headers['host'] = $host;
        $headers['x-amz-date'] = $amzDate;
        if ($this->service === 's3') {
            $headers['x-amz-content-sha256'] = $payloadHash;
        }
        unset($headers['authorization']);

        [$canonicalHeaders, $signedHeaders] = self::canonicalHeaders($headers);
        $canonicalRequest = implode("\n", [
            strtoupper($method),
            self::canonicalUri($parts['path'] ?? '/'),
            self::canonicalQuery($parts['query'] ?? ''),
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = "{$date}/{$this->region}/{$this->service}/aws4_request";
        $stringToSign = implode("\n", [self::ALGORITHM, $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $signature = hash_hmac('sha256', $stringToSign, $this->signingKey($date));

        $headers['authorization'] = self::ALGORITHM
            . " Credential={$this->accessKey}/{$scope}, SignedHeaders={$signedHeaders}, Signature={$signature}";
        return $headers;
    }

    public function signingKey(string $date): string
    {
        $key = hash_hmac('sha256', $date, 'AWS4' . $this->secretKey, true);
        $key = hash_hmac('sha256', $this->region, $key, true);
        $key = hash_hmac('sha256', $this->service, $key, true);
        return hash_hmac('sha256', 'aws4_request', $key, true);
    }

    /** S3 keys are encoded once; the path is used as sent (no re-encoding, no dot-segment removal). */
    public static function canonicalUri(string $path): string
    {
        if ($path === '') return '/';
        // normalise encoding: decode then encode every segment with RFC 3986 rules
        return implode('/', array_map(function ($segment) {
            return rawurlencode(rawurldecode($segment));
        }, explode('/', $path)));
    }

    public static function canonicalQuery(string $query): string
    {
        if ($query === '') return '';
        $pairs = [];
        foreach (explode('&', $query) as $pair) {
            if ($pair === '') continue;
            $kv = explode('=', $pair, 2);
            $key = rawurlencode(rawurldecode(str_replace('+', ' ', $kv[0])));
            $value = isset($kv[1]) ? rawurlencode(rawurldecode(str_replace('+', ' ', $kv[1]))) : '';
            $pairs[] = [$key, $value];
        }
        usort($pairs, function ($a, $b) {
            return strcmp($a[0], $b[0]) ?: strcmp($a[1], $b[1]);
        });
        return implode('&', array_map(function ($p) {
            return $p[0] . '=' . $p[1];
        }, $pairs));
    }

    private static function canonicalHeaders(array $headers): array
    {
        $clean = [];
        foreach ($headers as $name => $value) {
            $value = is_array($value) ? implode(',', $value) : (string)$value;
            $clean[strtolower(trim($name))] = preg_replace('/\s+/', ' ', trim($value));
        }
        ksort($clean, SORT_STRING);
        $lines = '';
        foreach ($clean as $name => $value) {
            $lines .= $name . ':' . $value . "\n";
        }
        return [$lines, implode(';', array_keys($clean))];
    }
}
