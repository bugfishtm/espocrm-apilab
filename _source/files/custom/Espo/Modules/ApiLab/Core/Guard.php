<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Utils\Config;

/**
 * The policy layer in front of the PHP engine.
 *
 * A server-side HTTP client inside a CRM is, by construction, able to reach
 * whatever the CRM host can reach. The guard makes that reach explicit and
 * configurable instead of implicit: schemes, host allow/deny lists and an
 * optional block on private address space. Every redirect hop is checked again,
 * because a policy that only inspects the first URL is not a policy.
 *
 * Defaults are permissive for the host itself (testing an internal API is a
 * main use case) and the feature is admin-only unless an admin opens it up.
 * Config keys live in data/config.php:
 *
 *   apiLabAllowedSchemes          string[]  default ["http", "https"]
 *   apiLabHostAllowList           string[]  glob patterns; empty means "any"
 *   apiLabHostDenyList            string[]  glob patterns
 *   apiLabBlockPrivateNetworks    bool      default false
 *   apiLabMaxTimeout              int       seconds, default 120
 *   apiLabMaxResponseSize         int       bytes, default 8388608
 *   apiLabMaxStoredBodySize       int       bytes, default 262144
 *   apiLabAllowNonAdminExecution  bool      default false
 *   apiLabExchangeRetentionDays   int       default 0 (keep everything)
 */
class Guard
{
    public function __construct(private Config $config)
    {}

    /** @return string[] */
    public function getAllowedSchemeList(): array
    {
        $list = $this->config->get('apiLabAllowedSchemes');

        if (!is_array($list) || !$list) {
            return ['http', 'https'];
        }

        return array_map(fn ($item) => strtolower((string) $item), $list);
    }

    public function getMaxTimeout(): int
    {
        return max(1, (int) ($this->config->get('apiLabMaxTimeout') ?: 120));
    }

    public function getMaxResponseSize(): int
    {
        return max(1024, (int) ($this->config->get('apiLabMaxResponseSize') ?: 8388608));
    }

    public function getMaxStoredBodySize(): int
    {
        return max(0, (int) ($this->config->get('apiLabMaxStoredBodySize') ?: 262144));
    }

    public function isNonAdminExecutionAllowed(): bool
    {
        return (bool) $this->config->get('apiLabAllowNonAdminExecution');
    }

    public function getExchangeRetentionDays(): int
    {
        return max(0, (int) ($this->config->get('apiLabExchangeRetentionDays') ?: 0));
    }

    /**
     * Describes the active policy for the workbench settings panel.
     *
     * @return array<string, mixed>
     */
    public function describe(): array
    {
        return [
            'allowedSchemes' => $this->getAllowedSchemeList(),
            'hostAllowList' => $this->getPatternList('apiLabHostAllowList'),
            'hostDenyList' => $this->getPatternList('apiLabHostDenyList'),
            'blockPrivateNetworks' => (bool) $this->config->get('apiLabBlockPrivateNetworks'),
            'maxTimeout' => $this->getMaxTimeout(),
            'maxResponseSize' => $this->getMaxResponseSize(),
            'maxStoredBodySize' => $this->getMaxStoredBodySize(),
            'allowNonAdminExecution' => $this->isNonAdminExecutionAllowed(),
            'exchangeRetentionDays' => $this->getExchangeRetentionDays(),
        ];
    }

    /**
     * @throws Forbidden when the URL is outside the configured policy.
     */
    public function assertUrlAllowed(string $url): void
    {
        $parts = parse_url($url);

        if ($parts === false || empty($parts['host'])) {
            throw new Forbidden('API Lab: the URL could not be parsed - "' . $this->shorten($url) . '".');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if ($scheme === '') {
            throw new Forbidden('API Lab: the URL needs a scheme, for example https://.');
        }

        if (!in_array($scheme, $this->getAllowedSchemeList(), true)) {
            throw new Forbidden('API Lab: the scheme "' . $scheme . '" is not allowed by the current policy.');
        }

        $host = strtolower((string) $parts['host']);
        $host = trim($host, '[]');

        $denyList = $this->getPatternList('apiLabHostDenyList');

        if ($denyList && $this->matchesAny($host, $denyList)) {
            throw new Forbidden('API Lab: the host "' . $host . '" is on the deny list.');
        }

        $allowList = $this->getPatternList('apiLabHostAllowList');

        if ($allowList && !$this->matchesAny($host, $allowList)) {
            throw new Forbidden('API Lab: the host "' . $host . '" is not on the allow list.');
        }

        if ($this->config->get('apiLabBlockPrivateNetworks')) {
            $this->assertPublicHost($host);
        }
    }

    /**
     * @return string[]
     */
    private function getPatternList(string $key): array
    {
        $list = $this->config->get($key);

        if (is_string($list)) {
            $list = preg_split('/[\s,;]+/', $list) ?: [];
        }

        if (!is_array($list)) {
            return [];
        }

        $result = [];

        foreach ($list as $item) {
            $item = strtolower(trim((string) $item));

            if ($item !== '') {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param string[] $patternList
     */
    private function matchesAny(string $host, array $patternList): bool
    {
        foreach ($patternList as $pattern) {
            if ($pattern === $host) {
                return true;
            }

            if (fnmatch($pattern, $host, FNM_CASEFOLD)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @throws Forbidden
     */
    private function assertPublicHost(string $host): void
    {
        foreach ($this->resolveHost($host) as $ip) {
            if ($this->isPrivateIp($ip)) {
                throw new Forbidden(
                    'API Lab: "' . $host . '" resolves to the private address ' . $ip .
                    ' and private networks are blocked by the current policy.'
                );
            }
        }
    }

    /**
     * @return string[]
     */
    private function resolveHost(string $host): array
    {
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return [$host];
        }

        $list = [];

        $ipv4 = gethostbynamel($host);

        if (is_array($ipv4)) {
            $list = $ipv4;
        }

        $records = @dns_get_record($host, DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                if (!empty($record['ipv6'])) {
                    $list[] = $record['ipv6'];
                }
            }
        }

        if (!$list) {
            // A host that does not resolve cannot be reached either; let cURL
            // report the failure rather than turning it into a policy error.
            return [];
        }

        return $list;
    }

    private function isPrivateIp(string $ip): bool
    {
        $isPublic = filter_var(
            $ip,
            FILTER_VALIDATE_IP,
            FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
        );

        if ($isPublic === false) {
            return true;
        }

        // Ranges that the PHP filter does not treat as reserved but that are
        // still not "somewhere on the internet".
        $extraRangeList = [
            '100.64.0.0/10',
            '192.0.0.0/24',
            '198.18.0.0/15',
            '224.0.0.0/4',
            '::ffff:0:0/96',
        ];

        foreach ($extraRangeList as $range) {
            if ($this->ipInRange($ip, $range)) {
                return true;
            }
        }

        return false;
    }

    private function ipInRange(string $ip, string $range): bool
    {
        [$subnet, $bits] = array_pad(explode('/', $range, 2), 2, null);

        $ipBinary = @inet_pton($ip);
        $subnetBinary = @inet_pton((string) $subnet);

        if ($ipBinary === false || $subnetBinary === false ||
            $ipBinary === null || $subnetBinary === null) {
            return false;
        }

        if (strlen($ipBinary) !== strlen($subnetBinary)) {
            return false;
        }

        $bits = (int) $bits;
        $wholeBytes = intdiv($bits, 8);
        $remainingBits = $bits % 8;

        if ($wholeBytes > 0 &&
            strncmp($ipBinary, $subnetBinary, $wholeBytes) !== 0) {
            return false;
        }

        if ($remainingBits === 0) {
            return true;
        }

        $mask = ~((1 << (8 - $remainingBits)) - 1) & 0xff;

        return (ord($ipBinary[$wholeBytes]) & $mask) === (ord($subnetBinary[$wholeBytes]) & $mask);
    }

    private function shorten(string $value): string
    {
        return strlen($value) > 120 ? substr($value, 0, 117) . '...' : $value;
    }
}
