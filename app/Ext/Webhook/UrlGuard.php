<?php

namespace App\Ext\Webhook;

/**
 * SSRF guard for webhook URLs: only http(s), and unless explicitly allowed, every address the
 * host resolves to must be public (no private, loopback, link-local, CGNAT, multicast, reserved,
 * IPv4-mapped/NAT64 forms of those). check() returns the address to pin the connection to, so a
 * DNS answer can't change between the check and the request (rebinding).
 */
class UrlGuard
{
    /** @var callable|null fn(string $host): string[]  — overridable in tests (no real DNS) */
    public static $resolver = null;

    const BLOCKED_V4 = [
        '0.0.0.0/8', '10.0.0.0/8', '100.64.0.0/10', '127.0.0.0/8', '169.254.0.0/16', '172.16.0.0/12',
        '192.0.0.0/24', '192.0.2.0/24', '192.88.99.0/24', '192.168.0.0/16', '198.18.0.0/15',
        '198.51.100.0/24', '203.0.113.0/24', '224.0.0.0/4', '240.0.0.0/4',
    ];

    const BLOCKED_V6 = [
        '::/128', '::1/128', '100::/64', '2001:db8::/32', 'fc00::/7', 'fe80::/10', 'fec0::/10', 'ff00::/8',
    ];

    /**
     * @return array{scheme: string, host: string, port: int, ip: string, ip_literal: bool}
     * @throws WebhookException
     */
    public static function check(string $url, bool $allowPrivate = false): array
    {
        if ($url === '' || strlen($url) > 1024 || preg_match('/[\s\x00-\x1f\x7f]/', $url)) {
            throw new WebhookException('URL 无效');
        }
        $parts = parse_url($url);
        if (!$parts || empty($parts['scheme']) || empty($parts['host'])) {
            throw new WebhookException('URL 无效');
        }
        $scheme = strtolower($parts['scheme']);
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new WebhookException('仅支持 http / https 地址');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new WebhookException('URL 中不能包含账号密码');
        }
        $host = strtolower(trim($parts['host'], '[]'));
        $port = (int)($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        $literal = filter_var($host, FILTER_VALIDATE_IP) !== false;
        $ips = $literal ? [$host] : self::resolve($host);
        if (!$ips) {
            throw new WebhookException('无法解析域名 ' . $host);
        }
        if (!$allowPrivate) {
            foreach ($ips as $ip) {
                if (self::isPrivate($ip)) {
                    throw new WebhookException('目标地址 ' . $ip . ' 属于内网/保留地址，已拒绝（可在「Webhook 推送」设置中允许）');
                }
            }
        }
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'ip' => $ips[0], 'ip_literal' => $literal];
    }

    /** @return string[] */
    public static function resolve(string $host): array
    {
        if (self::$resolver) {
            return array_values(array_filter((array)call_user_func(self::$resolver, $host), function ($ip) {
                return filter_var($ip, FILTER_VALIDATE_IP) !== false;
            }));
        }
        $ips = [];
        $v4 = @gethostbynamel($host);
        if (is_array($v4)) $ips = $v4;
        $v6 = @dns_get_record($host, DNS_AAAA);
        if (is_array($v6)) {
            foreach ($v6 as $record) {
                if (!empty($record['ipv6'])) $ips[] = $record['ipv6'];
            }
        }
        return array_values(array_unique($ips));
    }

    public static function isPrivate(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) return true;
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            foreach (self::BLOCKED_V4 as $cidr) {
                if (self::inCidr($ip, $cidr)) return true;
            }
            return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }
        $bin = inet_pton($ip);
        // IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible (::a.b.c.d) and NAT64 (64:ff9b::a.b.c.d): judge the embedded IPv4
        $prefix12 = substr($bin, 0, 12);
        if ($prefix12 === str_repeat("\0", 10) . "\xff\xff" || $prefix12 === str_repeat("\0", 12)
            || $prefix12 === "\x00\x64\xff\x9b" . str_repeat("\0", 8)) {
            $v4 = inet_ntop(substr($bin, 12));
            if ($prefix12 === str_repeat("\0", 12) && in_array($v4, ['0.0.0.0', '0.0.0.1'], true)) return true; // :: and ::1
            return self::isPrivate($v4);
        }
        // 6to4 (2002::/16) embeds an IPv4 address in bits 16..48
        if (substr($bin, 0, 2) === "\x20\x02") {
            return self::isPrivate(inet_ntop(substr($bin, 2, 4)));
        }
        foreach (self::BLOCKED_V6 as $cidr) {
            if (self::inCidr($ip, $cidr)) return true;
        }
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$subnet, $bits] = explode('/', $cidr);
        $ipBin = inet_pton($ip);
        $subnetBin = inet_pton($subnet);
        if ($ipBin === false || $subnetBin === false || strlen($ipBin) !== strlen($subnetBin)) return false;
        $bits = (int)$bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($subnetBin, 0, $bytes)) return false;
        $rest = $bits % 8;
        if ($rest === 0) return true;
        $mask = (0xff << (8 - $rest)) & 0xff;
        return (ord($ipBin[$bytes]) & $mask) === (ord($subnetBin[$bytes]) & $mask);
    }
}
