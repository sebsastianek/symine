<?php

declare(strict_types=1);

namespace App\Webhook;

/**
 * Port of Redmine's WebhookEndpointValidator (lib/webhook_endpoint_validator.rb): only http(s) URLs on "safe"
 * ports whose host resolves to public addresses are allowed, to prevent SSRF. Redmine refuses 0.0.0.0/::,
 * loopback, link-local and 224.0.0.0/24 and leaves the private networks to the webhook_blocklist of
 * configuration.yml; Symine refuses every range of RESERVED_RANGES by default. IPv4-mapped (::ffff:a.b.c.d),
 * IPv4-compatible (::a.b.c.d) and NAT64 (64:ff9b::a.b.c.d) addresses are checked as the IPv4 address they
 * carry (IPAddr#native). Read from the environment:
 *
 *   SYMINE_WEBHOOK_BLOCKLIST  webhook_blocklist: comma separated IPs/CIDRs, hosts or *.domains refused as well
 *   SYMINE_WEBHOOK_ALLOWLIST  comma separated IPs/CIDRs of internal targets allowed on purpose despite
 *                             RESERVED_RANGES (the blocklist and the unspecified address still win)
 */
final class WebhookEndpointValidator
{
    public const array BAD_PORTS = [1, 7, 9, 11, 13, 15, 17, 19, 20, 21, 22, 23, 25, 37, 42, 43, 53, 69, 77, 79, 87, 95, 101, 102, 103, 104, 109, 110, 111, 113, 115, 117, 119, 123, 135, 137, 139, 143, 161, 179, 389, 427, 465, 512, 513, 514, 515, 526, 530, 531, 532, 540, 548, 554, 556, 563, 587, 601, 636, 989, 990, 993, 995, 1719, 1720, 1723, 2049, 3659, 4045, 4190, 5060, 5061, 6000, 6566, 6665, 6666, 6667, 6668, 6669, 6679, 6697, 10080];

    /** Addresses that are not public: refused unless SYMINE_WEBHOOK_ALLOWLIST allows them */
    public const array RESERVED_RANGES = [
        '0.0.0.0/8',      // "this" network, 0.0.0.0 (RFC 791)
        '10.0.0.0/8',     // private (RFC 1918)
        '100.64.0.0/10',  // shared address space, carrier-grade NAT (RFC 6598)
        '127.0.0.0/8',    // loopback
        '169.254.0.0/16', // link-local, cloud metadata services
        '172.16.0.0/12',  // private (RFC 1918)
        '192.0.0.0/24',   // IETF protocol assignments (RFC 6890)
        '192.168.0.0/16', // private (RFC 1918)
        '198.18.0.0/15',  // benchmarking (RFC 2544)
        '224.0.0.0/4',    // multicast
        '240.0.0.0/4',    // reserved, limited broadcast 255.255.255.255
        '::/128',         // unspecified
        '::1/128',        // loopback
        'fc00::/7',       // unique local (RFC 4193)
        'fe80::/10',      // link-local
        'fec0::/10',      // site-local (deprecated, RFC 3879)
        'ff00::/8',       // multicast
    ];

    /** @var (\Closure(string): list<string>)|null DNS resolver (tests) */
    private ?\Closure $resolver = null;

    /**
     * @param list<string>|null $blocklist null: SYMINE_WEBHOOK_BLOCKLIST
     * @param list<string>|null $allowlist null: SYMINE_WEBHOOK_ALLOWLIST
     */
    public function __construct(private ?array $blocklist = null, private ?array $allowlist = null)
    {
    }

    /** @param \Closure(string): list<string> $resolver */
    public function setResolver(\Closure $resolver): void
    {
        $this->resolver = $resolver;
    }

    public function isSafe(string $url): bool
    {
        $parts = parse_url($url);
        if (false === $parts || !isset($parts['scheme'], $parts['host']) || !\in_array(strtolower($parts['scheme']), ['http', 'https'], true)) {
            return false;
        }
        $port = $parts['port'] ?? ('https' === strtolower($parts['scheme']) ? 443 : 80);
        if ($port < 1 || $port > 65535 || \in_array($port, self::BAD_PORTS, true)) {
            return false;
        }

        return null !== $this->validIps($parts['host']);
    }

    /** @return list<string> IPs to connect to (empty when the URL is not safe) */
    public function ipsForUrl(string $url): array
    {
        $host = parse_url($url, \PHP_URL_HOST);

        return \is_string($host) ? ($this->validIps($host) ?? []) : [];
    }

    /** @return list<string>|null null when the host is not allowed */
    public function validIps(string $host): ?array
    {
        $host = trim($host, '[]');
        if ('' === $host) {
            return null;
        }
        [$blockedIps, $hostRegex] = $this->blocked();
        if (null !== $hostRegex && preg_match($hostRegex, $host)) {
            return null;
        }
        $ips = $this->resolve($host);
        if ([] === $ips) {
            return null;
        }
        $allowed = $this->allowed();
        foreach ($ips as $ip) {
            if (false === @inet_pton($ip)) {
                return null;
            }
            $native = self::native($ip);
            if ('' === trim((string) inet_pton($native), "\0")) {
                return null; // 0.0.0.0 / ::, whatever the allowlist
            }
            foreach ($blockedIps as $cidr) {
                if (self::inCidr($ip, $cidr) || self::inCidr($native, $cidr)) {
                    return null;
                }
            }
            if (!self::isPublic($ip) && [] === array_filter($allowed, static fn (string $cidr) => self::inCidr($ip, $cidr) || self::inCidr($native, $cidr))) {
                return null;
            }
        }

        return $ips;
    }

    /** @return list<string> */
    private function resolve(string $host): array
    {
        if (filter_var($host, \FILTER_VALIDATE_IP)) {
            return [$host];
        }
        if (null !== $this->resolver) {
            return ($this->resolver)($host);
        }
        $ips = [];
        foreach (@dns_get_record($host, \DNS_A | \DNS_AAAA) ?: [] as $r) {
            $ips[] = $r['ip'] ?? $r['ipv6'] ?? null;
        }
        $ips = array_values(array_filter($ips));
        if ([] === $ips) {
            $v4 = gethostbynamel($host);
            $ips = false === $v4 ? [] : $v4;
        }

        return array_values(array_unique($ips));
    }

    /** Whether the address is outside RESERVED_RANGES (an embedded IPv4 address is checked as such) */
    public static function isPublic(string $ip): bool
    {
        if (false === @inet_pton($ip)) {
            return false;
        }
        $native = self::native($ip);
        foreach (self::RESERVED_RANGES as $cidr) {
            if (self::inCidr($native, $cidr)) {
                return false;
            }
        }

        return true;
    }

    /**
     * IPAddr#native: the IPv4 address carried by an IPv4-mapped (::ffff:a.b.c.d), IPv4-compatible (::a.b.c.d,
     * so :: is 0.0.0.0 and ::1 is 0.0.0.1) or NAT64 (64:ff9b::a.b.c.d) IPv6 address, else the address itself.
     */
    public static function native(string $ip): string
    {
        $bin = @inet_pton($ip);
        if (false === $bin || 16 !== \strlen($bin)) {
            return $ip;
        }
        $prefix = substr($bin, 0, 12);
        if (\in_array($prefix, [str_repeat("\0", 10)."\xff\xff", str_repeat("\0", 12), "\0\x64\xff\x9b".str_repeat("\0", 8)], true)) {
            return (string) inet_ntop(substr($bin, 12));
        }

        return $ip;
    }

    public static function inCidr(string $ip, string $cidr): bool
    {
        [$net, $bits] = str_contains($cidr, '/') ? explode('/', $cidr, 2) : [$cidr, null];
        $ipBin = @inet_pton($ip);
        $netBin = @inet_pton($net);
        if (false === $ipBin || false === $netBin || \strlen($ipBin) !== \strlen($netBin)) {
            return false;
        }
        // a malformed prefix length matches nothing (it must not turn into /0 and match every address)
        if (null !== $bits && (!ctype_digit($bits) || (int) $bits > \strlen($ipBin) * 8)) {
            return false;
        }
        $bits = null === $bits ? \strlen($ipBin) * 8 : (int) $bits;
        $bytes = intdiv($bits, 8);
        if (substr($ipBin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
            return false;
        }
        $rem = $bits % 8;
        if (0 === $rem) {
            return true;
        }
        $mask = (0xFF << (8 - $rem)) & 0xFF;

        return (\ord($ipBin[$bytes]) & $mask) === (\ord($netBin[$bytes]) & $mask);
    }

    /** @return array{0: list<string>, 1: string|null} */
    private function blocked(): array
    {
        $list = $this->blocklist ?? self::envList('SYMINE_WEBHOOK_BLOCKLIST');
        $ips = $hosts = $wildcards = [];
        foreach ($list as $block) {
            $net = explode('/', $block, 2)[0];
            if (false !== @inet_pton($net)) {
                $ips[] = $block;
            } elseif (str_starts_with($block, '*.')) {
                $wildcards[] = preg_quote(substr($block, 2), '/');
            } else {
                $hosts[] = preg_quote($block, '/');
            }
        }
        $parts = [];
        if ($hosts) {
            $parts[] = '(?:'.implode('|', $hosts).')';
        }
        if ($wildcards) {
            $parts[] = '(?:.*\.)?(?:'.implode('|', $wildcards).')';
        }

        return [$ips, $parts ? '/\A(?:'.implode('|', $parts).')\z/i' : null];
    }

    /** @return list<string> IPs/CIDRs of the allowlist (other entries are ignored) */
    private function allowed(): array
    {
        $list = $this->allowlist ?? self::envList('SYMINE_WEBHOOK_ALLOWLIST');

        return array_values(array_filter($list, static fn (string $cidr) => false !== @inet_pton(explode('/', $cidr, 2)[0])));
    }

    /** @return list<string> comma separated entries of an environment variable */
    private static function envList(string $name): array
    {
        $value = $_SERVER[$name] ?? $_ENV[$name] ?? getenv($name);

        return \is_string($value) ? array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v) => '' !== $v)) : [];
    }
}
