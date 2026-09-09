<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Core\Exceptions\Error;

/**
 * The PHP send engine: libcurl with every knob the workbench exposes.
 *
 * Redirects are followed by hand rather than with CURLOPT_FOLLOWLOCATION. That
 * costs a little code and buys three things the automatic mode cannot give:
 * every hop is re-checked against the guard, the hop chain becomes visible in
 * the response viewer, and the Authorization header can be dropped when a
 * redirect crosses to another origin.
 */
class HttpClient
{
    private const TEXTUAL_TYPE_PATTERN =
        '~^(text/|application/(json|xml|javascript|x-www-form-urlencoded|graphql|yaml|x-yaml|ld\+json|problem\+json|xhtml\+xml|soap\+xml)|application/vnd\.[^;]*\+(json|xml))~i';

    public function __construct(private Guard $guard)
    {}

    /**
     * @param array{
     *     method: string,
     *     url: string,
     *     headers: array<int, array{key: string, value: string}>,
     *     body: string|array|null,
     *     settings: array<string, mixed>,
     *     curlOptions: array<int, mixed>
     * } $request
     * @return array<string, mixed>
     */
    public function send(array $request): array
    {
        if (!function_exists('curl_init')) {
            throw new Error('API Lab: the PHP cURL extension is not available on this server.');
        }

        $settings = $request['settings'] ?? [];

        $retryCount = max(0, min(10, (int) ($settings['retryCount'] ?? 0)));
        $retryDelayMs = max(0, min(60000, (int) ($settings['retryDelayMs'] ?? 500)));
        $retryOnStatus = array_map('intval', (array) ($settings['retryOnStatus'] ?? []));

        $attempt = 0;
        $result = null;

        while (true) {
            $result = $this->sendOnce($request, $attempt);
            $attempt++;

            $shouldRetry = $attempt <= $retryCount && (
                ($result['error'] !== null && !empty($settings['retryOnError'])) ||
                in_array((int) $result['statusCode'], $retryOnStatus, true)
            );

            if (!$shouldRetry) {
                break;
            }

            if ($retryDelayMs > 0) {
                usleep($retryDelayMs * 1000);
            }
        }

        $result['attempts'] = $attempt;

        return $result;
    }

    /**
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function sendOnce(array $request, int $attempt): array
    {
        $settings = $request['settings'] ?? [];

        $followRedirects = (bool) ($settings['followRedirects'] ?? true);
        $maxRedirects = max(0, min(20, (int) ($settings['maxRedirects'] ?? 5)));

        $method = strtoupper((string) $request['method']);
        $url = (string) $request['url'];
        $headers = $request['headers'] ?? [];
        $body = $request['body'] ?? null;

        $redirectChain = [];
        $cookieStore = $this->parseCookieJar((string) ($settings['cookieJar'] ?? ''));
        $verbose = '';
        $hop = 0;
        $totalMs = 0.0;

        while (true) {
            $hopResult = $this->performHop($method, $url, $headers, $body, $settings, $request, $cookieStore);

            $totalMs += (float) $hopResult['durationMs'];
            $verbose .= $hopResult['verbose'];

            $this->collectCookies($cookieStore, $hopResult['headers'], $url);

            $isRedirect = in_array((int) $hopResult['statusCode'], [301, 302, 303, 307, 308], true);
            $location = $this->findHeader($hopResult['headers'], 'location');

            if (!$followRedirects || !$isRedirect || $location === null || $hop >= $maxRedirects) {
                $hopResult['redirects'] = $redirectChain;
                $hopResult['durationMs'] = (int) round($totalMs);
                $hopResult['verbose'] = $verbose;
                $hopResult['cookies'] = $this->describeCookies($cookieStore);
                $hopResult['attempt'] = $attempt;

                if ($isRedirect && $location !== null && $followRedirects && $hop >= $maxRedirects) {
                    $hopResult['error'] = $hopResult['error']
                        ?? 'Stopped after ' . $maxRedirects . ' redirects (limit reached).';
                }

                return $hopResult;
            }

            $nextUrl = $this->resolveUrl($url, $location);

            $redirectChain[] = [
                'statusCode' => (int) $hopResult['statusCode'],
                'from' => $url,
                'to' => $nextUrl,
                'method' => $method,
                'durationMs' => (int) $hopResult['durationMs'],
            ];

            $this->guard->assertUrlAllowed($nextUrl);

            // 303 always becomes GET; 301 and 302 do in practice for POST.
            // 307 and 308 keep the method and the body, which is the point of them.
            $statusCode = (int) $hopResult['statusCode'];

            if (in_array($statusCode, [301, 302, 303], true) && $method !== 'HEAD' && $method !== 'GET') {
                $method = 'GET';
                $body = null;
                $headers = $this->removeHeaders($headers, ['content-type', 'content-length', 'transfer-encoding']);
            }

            if (!$this->isSameOrigin($url, $nextUrl)) {
                $headers = $this->removeHeaders($headers, ['authorization', 'cookie', 'x-hmac-authorization', 'x-api-key']);
            }

            $url = $nextUrl;
            $hop++;
        }
    }

    /**
     * One request/response round trip, with no redirect logic of its own.
     *
     * @param array<int, array{key: string, value: string}> $headers
     * @param string|array|null $body
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $request
     * @param array<string, array<string, string>> $cookieStore
     * @return array<string, mixed>
     */
    private function performHop(
        string $method,
        string $url,
        array $headers,
        $body,
        array $settings,
        array $request,
        array $cookieStore
    ): array {

        $maxSize = min(
            $this->guard->getMaxResponseSize(),
            max(1024, (int) ($settings['maxResponseSize'] ?? $this->guard->getMaxResponseSize()))
        );

        $bodyBuffer = '';
        $truncated = false;
        $rawHeaderList = [];

        $handle = curl_init();

        $sendHeaders = $headers;
        $cookieHeader = $this->buildCookieHeader($cookieStore, $url);

        if ($cookieHeader !== '' && !empty($settings['sendCookies'])) {
            $sendHeaders = $this->removeHeaders($sendHeaders, ['cookie']);
            $sendHeaders[] = ['key' => 'Cookie', 'value' => $cookieHeader];
        }

        $options = [
            CURLOPT_URL => $url,
            CURLOPT_RETURNTRANSFER => false,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADER => false,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $this->formatHeaderLines($sendHeaders),
            CURLOPT_CONNECTTIMEOUT_MS => max(
                100,
                (int) (((float) ($settings['connectTimeout'] ?? 10)) * 1000)
            ),
            CURLOPT_TIMEOUT_MS => max(
                100,
                (int) (min(
                    (float) ($settings['timeout'] ?? 30),
                    (float) $this->guard->getMaxTimeout()
                ) * 1000)
            ),
            CURLOPT_SSL_VERIFYPEER => (bool) ($settings['verifySsl'] ?? true),
            CURLOPT_SSL_VERIFYHOST => ($settings['verifyHost'] ?? true) ? 2 : 0,
            CURLOPT_ENCODING => (string) ($settings['acceptEncoding'] ?? ''),
            CURLOPT_WRITEFUNCTION => function ($handle, string $chunk) use (
                &$bodyBuffer, &$truncated, $maxSize
            ): int {
                $length = strlen($chunk);

                if (strlen($bodyBuffer) + $length > $maxSize) {
                    $bodyBuffer .= substr($chunk, 0, max(0, $maxSize - strlen($bodyBuffer)));
                    $truncated = true;

                    return 0;
                }

                $bodyBuffer .= $chunk;

                return $length;
            },
            CURLOPT_HEADERFUNCTION => function ($handle, string $line) use (&$rawHeaderList): int {
                $trimmed = trim($line);

                if ($trimmed !== '' && preg_match('~^HTTP/~i', $trimmed)) {
                    // A new status line means a new block: 100 Continue and
                    // proxy CONNECT responses must not pollute the real one.
                    $rawHeaderList = [];
                }

                $rawHeaderList[] = $line;

                return strlen($line);
            },
        ];

        if ($method === 'HEAD') {
            $options[CURLOPT_NOBODY] = true;
        }

        if ($body !== null && $body !== '' && $method !== 'HEAD') {
            $options[CURLOPT_POSTFIELDS] = $body;
        }

        $this->applyTransportSettings($options, $settings);

        foreach (($request['curlOptions'] ?? []) as $optionKey => $optionValue) {
            $options[$optionKey] = $optionValue;
        }

        $verboseStream = null;

        if (!empty($settings['verbose'])) {
            $verboseStream = fopen('php://temp', 'w+');

            if ($verboseStream !== false) {
                $options[CURLOPT_VERBOSE] = true;
                $options[CURLOPT_STDERR] = $verboseStream;
            }
        }

        curl_setopt_array($handle, $options);

        $startedAt = microtime(true);
        $ok = curl_exec($handle);
        $durationMs = (microtime(true) - $startedAt) * 1000;

        $errorNumber = curl_errno($handle);
        $errorMessage = $errorNumber ? curl_error($handle) : null;
        $info = curl_getinfo($handle);

        curl_close($handle);

        // Aborting the write callback is how the size cap is enforced; that is
        // a deliberate stop, not a transport failure.
        if ($truncated && $errorNumber === CURLE_WRITE_ERROR) {
            $errorNumber = 0;
            $errorMessage = null;
        }

        $verboseText = '';

        if (is_resource($verboseStream)) {
            rewind($verboseStream);
            $verboseText = (string) stream_get_contents($verboseStream);
            fclose($verboseStream);

            $verboseText = $this->trimText($verboseText, 64000);
        }

        $responseHeaders = $this->parseHeaderLines($rawHeaderList);
        $statusCode = (int) ($info['http_code'] ?? 0);
        $contentType = (string) ($this->findHeader($responseHeaders, 'content-type') ?? '');

        $encoding = 'text';

        if ($bodyBuffer !== '' && !$this->looksTextual($contentType, $bodyBuffer)) {
            $bodyBuffer = base64_encode($bodyBuffer);
            $encoding = 'base64';
        }

        return [
            'ok' => $errorNumber === 0 && $statusCode >= 200 && $statusCode < 400,
            'statusCode' => $statusCode,
            'statusText' => $this->statusTextFrom($rawHeaderList, $statusCode),
            'headers' => $responseHeaders,
            'body' => $bodyBuffer,
            'bodyEncoding' => $encoding,
            'truncated' => $truncated,
            'size' => (int) ($info['size_download'] ?? strlen($bodyBuffer)),
            'contentType' => $contentType,
            'durationMs' => (int) round($durationMs),
            'timings' => $this->buildTimings($info),
            'error' => $errorMessage,
            'errorCode' => $errorNumber,
            'effectiveUrl' => (string) ($info['url'] ?? $url),
            'remoteAddress' => (string) ($info['primary_ip'] ?? ''),
            'remotePort' => (int) ($info['primary_port'] ?? 0),
            'httpVersion' => $this->describeHttpVersion($info),
            'requestHeaders' => $sendHeaders,
            'verbose' => $verboseText,
            'redirects' => [],
            'cookies' => [],
        ];
    }

    /**
     * @param array<int, mixed> $options
     * @param array<string, mixed> $settings
     */
    private function applyTransportSettings(array &$options, array $settings): void
    {
        $userAgent = (string) ($settings['userAgent'] ?? '');

        if ($userAgent !== '') {
            $options[CURLOPT_USERAGENT] = $userAgent;
        }

        $referer = (string) ($settings['referer'] ?? '');

        if ($referer !== '') {
            $options[CURLOPT_REFERER] = $referer;
        }

        $proxyUrl = (string) ($settings['proxyUrl'] ?? '');

        if ($proxyUrl !== '') {
            $options[CURLOPT_PROXY] = $proxyUrl;

            $proxyAuth = (string) ($settings['proxyAuth'] ?? '');

            if ($proxyAuth !== '') {
                $options[CURLOPT_PROXYUSERPWD] = $proxyAuth;
            }

            $proxyType = (string) ($settings['proxyType'] ?? 'http');

            $typeMap = [
                'http' => CURLPROXY_HTTP,
                'socks4' => CURLPROXY_SOCKS4,
                'socks5' => CURLPROXY_SOCKS5,
                'socks5h' => defined('CURLPROXY_SOCKS5_HOSTNAME')
                    ? CURLPROXY_SOCKS5_HOSTNAME
                    : CURLPROXY_SOCKS5,
            ];

            if (isset($typeMap[$proxyType])) {
                $options[CURLOPT_PROXYTYPE] = $typeMap[$proxyType];
            }
        }

        $noProxy = (string) ($settings['noProxy'] ?? '');

        if ($noProxy !== '' && defined('CURLOPT_NOPROXY')) {
            $options[CURLOPT_NOPROXY] = $noProxy;
        }

        $httpVersion = (string) ($settings['httpVersion'] ?? 'auto');

        $versionMap = array_filter([
            '1.0' => CURL_HTTP_VERSION_1_0,
            '1.1' => CURL_HTTP_VERSION_1_1,
            '2' => defined('CURL_HTTP_VERSION_2_0') ? CURL_HTTP_VERSION_2_0 : null,
            '3' => defined('CURL_HTTP_VERSION_V3') ? CURL_HTTP_VERSION_V3 : null,
        ], fn ($value) => $value !== null);

        if (isset($versionMap[$httpVersion])) {
            $options[CURLOPT_HTTP_VERSION] = $versionMap[$httpVersion];
        }

        $ipVersion = (string) ($settings['ipVersion'] ?? 'auto');

        if ($ipVersion === 'v4') {
            $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
        }
        elseif ($ipVersion === 'v6') {
            $options[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V6;
        }

        $resolveList = (array) ($settings['dnsResolve'] ?? []);
        $resolveList = array_values(array_filter(array_map('strval', $resolveList)));

        if ($resolveList) {
            $options[CURLOPT_RESOLVE] = $resolveList;
        }

        foreach ([
            'caCertPath' => CURLOPT_CAINFO,
            'clientCertPath' => CURLOPT_SSLCERT,
            'clientKeyPath' => CURLOPT_SSLKEY,
        ] as $key => $option) {
            $path = (string) ($settings[$key] ?? '');

            if ($path !== '' && is_readable($path)) {
                $options[$option] = $path;
            }
        }

        $keyPassword = (string) ($settings['clientKeyPassword'] ?? '');

        if ($keyPassword !== '') {
            $options[CURLOPT_SSLKEYPASSWD] = $keyPassword;
        }

        if (isset($settings['keepAlive']) && !$settings['keepAlive']) {
            $options[CURLOPT_FORBID_REUSE] = true;
            $options[CURLOPT_FRESH_CONNECT] = true;
        }
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     * @return string[]
     */
    private function formatHeaderLines(array $headers): array
    {
        $lines = [];
        $seenExpect = false;

        foreach ($headers as $header) {
            $key = trim((string) ($header['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            if (array_key_exists('enabled', $header) && !$header['enabled']) {
                continue;
            }

            $value = (string) ($header['value'] ?? '');

            if (strtolower($key) === 'expect') {
                $seenExpect = true;
            }

            // An empty value removes a header libcurl would otherwise add;
            // the ";" form is how libcurl sends a genuinely empty header.
            $lines[] = $value === '' ? $key . ';' : $key . ': ' . $value;
        }

        if (!$seenExpect) {
            // Without this, libcurl stalls for a second on larger POST bodies.
            $lines[] = 'Expect:';
        }

        return $lines;
    }

    /**
     * @param string[] $rawHeaderList
     * @return array<int, array{key: string, value: string}>
     */
    private function parseHeaderLines(array $rawHeaderList): array
    {
        $result = [];

        foreach ($rawHeaderList as $line) {
            $line = rtrim($line, "\r\n");

            if ($line === '' || !str_contains($line, ':')) {
                continue;
            }

            [$key, $value] = explode(':', $line, 2);

            $result[] = [
                'key' => trim($key),
                'value' => trim($value),
            ];
        }

        return $result;
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     */
    private function findHeader(array $headers, string $name): ?string
    {
        foreach ($headers as $header) {
            if (strtolower((string) $header['key']) === strtolower($name)) {
                return (string) $header['value'];
            }
        }

        return null;
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     * @param string[] $nameList
     * @return array<int, array{key: string, value: string}>
     */
    private function removeHeaders(array $headers, array $nameList): array
    {
        $nameList = array_map('strtolower', $nameList);

        return array_values(array_filter(
            $headers,
            fn (array $header) => !in_array(strtolower((string) $header['key']), $nameList, true)
        ));
    }

    /**
     * @param string[] $rawHeaderList
     */
    private function statusTextFrom(array $rawHeaderList, int $statusCode): string
    {
        foreach (array_reverse($rawHeaderList) as $line) {
            if (preg_match('~^HTTP/[\d.]+\s+(\d{3})\s*(.*)$~i', trim($line), $match)) {
                $text = trim($match[2]);

                return $text !== '' ? $text : self::reasonPhrase($statusCode);
            }
        }

        return self::reasonPhrase($statusCode);
    }

    /**
     * @param array<string, mixed> $info
     * @return array<string, float>
     */
    private function buildTimings(array $info): array
    {
        $get = fn (string $key): float => (float) ($info[$key] ?? 0);

        $dns = $get('namelookup_time');
        $connect = $get('connect_time');
        $appConnect = $get('appconnect_time');
        $preTransfer = $get('pretransfer_time');
        $startTransfer = $get('starttransfer_time');
        $total = $get('total_time');

        $ms = fn (float $seconds): float => round(max(0, $seconds) * 1000, 2);

        return [
            'dns' => $ms($dns),
            'tcp' => $ms($connect - $dns),
            'tls' => $ms($appConnect > 0 ? $appConnect - $connect : 0),
            'request' => $ms($preTransfer - ($appConnect > 0 ? $appConnect : $connect)),
            'ttfb' => $ms($startTransfer - $preTransfer),
            'download' => $ms($total - $startTransfer),
            'total' => $ms($total),
        ];
    }

    /**
     * @param array<string, mixed> $info
     */
    private function describeHttpVersion(array $info): string
    {
        $version = (int) ($info['http_version'] ?? 0);

        return match ($version) {
            1 => 'HTTP/1.0',
            2 => 'HTTP/1.1',
            3 => 'HTTP/2',
            4, 30, 31 => 'HTTP/3',
            default => '',
        };
    }

    private function looksTextual(string $contentType, string $body): bool
    {
        if ($contentType !== '' && preg_match(self::TEXTUAL_TYPE_PATTERN, $contentType)) {
            return true;
        }

        if ($contentType !== '') {
            return false;
        }

        $sample = substr($body, 0, 4096);

        return $sample === '' || (mb_check_encoding($sample, 'UTF-8') && !str_contains($sample, "\0"));
    }

    /**
     * Resolves a Location value against the URL it came from.
     */
    public function resolveUrl(string $base, string $relative): string
    {
        $relative = trim($relative);

        if ($relative === '') {
            return $base;
        }

        if (preg_match('~^[a-z][a-z0-9+.-]*://~i', $relative)) {
            return $relative;
        }

        $parts = parse_url($base);

        if ($parts === false || empty($parts['host'])) {
            return $relative;
        }

        $origin = ($parts['scheme'] ?? 'http') . '://' . $parts['host'] .
            (isset($parts['port']) ? ':' . $parts['port'] : '');

        if (str_starts_with($relative, '//')) {
            return ($parts['scheme'] ?? 'http') . ':' . $relative;
        }

        if (str_starts_with($relative, '/')) {
            return $origin . $relative;
        }

        if (str_starts_with($relative, '?')) {
            return $origin . ($parts['path'] ?? '/') . $relative;
        }

        $path = (string) ($parts['path'] ?? '/');
        $directory = substr($path, 0, (int) strrpos($path, '/') + 1);

        if ($directory === '') {
            $directory = '/';
        }

        $merged = $directory . $relative;

        // Collapse . and .. the way a browser would.
        $segments = [];

        foreach (explode('/', $merged) as $segment) {
            if ($segment === '.' || $segment === '') {
                continue;
            }

            if ($segment === '..') {
                array_pop($segments);

                continue;
            }

            $segments[] = $segment;
        }

        return $origin . '/' . implode('/', $segments);
    }

    private function isSameOrigin(string $a, string $b): bool
    {
        $partsA = parse_url($a);
        $partsB = parse_url($b);

        if (!is_array($partsA) || !is_array($partsB)) {
            return false;
        }

        return strtolower((string) ($partsA['scheme'] ?? '')) === strtolower((string) ($partsB['scheme'] ?? '')) &&
            strtolower((string) ($partsA['host'] ?? '')) === strtolower((string) ($partsB['host'] ?? '')) &&
            (int) ($partsA['port'] ?? 0) === (int) ($partsB['port'] ?? 0);
    }

    /**
     * @return array<string, array<string, string>> host => name => value
     */
    private function parseCookieJar(string $jar): array
    {
        $store = [];

        foreach (preg_split('/[;\n]+/', $jar) ?: [] as $pair) {
            $pair = trim($pair);

            if ($pair === '' || !str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);

            $store['*'][trim($name)] = trim($value);
        }

        return $store;
    }

    /**
     * @param array<string, array<string, string>> $store
     * @param array<int, array{key: string, value: string}> $headers
     */
    private function collectCookies(array &$store, array $headers, string $url): void
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? '*'));

        foreach ($headers as $header) {
            if (strtolower((string) $header['key']) !== 'set-cookie') {
                continue;
            }

            $parts = explode(';', (string) $header['value']);
            $pair = trim($parts[0]);

            if (!str_contains($pair, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $pair, 2);

            $store[$host][trim($name)] = trim($value);
        }
    }

    /**
     * @param array<string, array<string, string>> $store
     */
    private function buildCookieHeader(array $store, string $url): string
    {
        $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));

        $cookies = array_merge($store['*'] ?? [], $store[$host] ?? []);

        $pieces = [];

        foreach ($cookies as $name => $value) {
            $pieces[] = $name . '=' . $value;
        }

        return implode('; ', $pieces);
    }

    /**
     * @param array<string, array<string, string>> $store
     * @return array<int, array{domain: string, name: string, value: string}>
     */
    private function describeCookies(array $store): array
    {
        $result = [];

        foreach ($store as $domain => $cookies) {
            foreach ($cookies as $name => $value) {
                $result[] = [
                    'domain' => (string) $domain,
                    'name' => (string) $name,
                    'value' => (string) $value,
                ];
            }
        }

        return $result;
    }

    private function trimText(string $text, int $limit): string
    {
        return strlen($text) > $limit
            ? substr($text, 0, $limit) . "\n... [truncated]"
            : $text;
    }

    public static function reasonPhrase(int $statusCode): string
    {
        static $map = [
            100 => 'Continue', 101 => 'Switching Protocols', 102 => 'Processing', 103 => 'Early Hints',
            200 => 'OK', 201 => 'Created', 202 => 'Accepted', 203 => 'Non-Authoritative Information',
            204 => 'No Content', 205 => 'Reset Content', 206 => 'Partial Content', 207 => 'Multi-Status',
            208 => 'Already Reported', 226 => 'IM Used',
            300 => 'Multiple Choices', 301 => 'Moved Permanently', 302 => 'Found', 303 => 'See Other',
            304 => 'Not Modified', 305 => 'Use Proxy', 307 => 'Temporary Redirect',
            308 => 'Permanent Redirect',
            400 => 'Bad Request', 401 => 'Unauthorized', 402 => 'Payment Required', 403 => 'Forbidden',
            404 => 'Not Found', 405 => 'Method Not Allowed', 406 => 'Not Acceptable',
            407 => 'Proxy Authentication Required', 408 => 'Request Timeout', 409 => 'Conflict',
            410 => 'Gone', 411 => 'Length Required', 412 => 'Precondition Failed',
            413 => 'Content Too Large', 414 => 'URI Too Long', 415 => 'Unsupported Media Type',
            416 => 'Range Not Satisfiable', 417 => 'Expectation Failed', 418 => "I'm a teapot",
            421 => 'Misdirected Request', 422 => 'Unprocessable Content', 423 => 'Locked',
            424 => 'Failed Dependency', 425 => 'Too Early', 426 => 'Upgrade Required',
            428 => 'Precondition Required', 429 => 'Too Many Requests',
            431 => 'Request Header Fields Too Large', 451 => 'Unavailable For Legal Reasons',
            500 => 'Internal Server Error', 501 => 'Not Implemented', 502 => 'Bad Gateway',
            503 => 'Service Unavailable', 504 => 'Gateway Timeout',
            505 => 'HTTP Version Not Supported', 506 => 'Variant Also Negotiates',
            507 => 'Insufficient Storage', 508 => 'Loop Detected', 510 => 'Not Extended',
            511 => 'Network Authentication Required',
        ];

        return $map[$statusCode] ?? '';
    }
}
