<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * Renders the request that was actually sent as a runnable curl command.
 *
 * Every exchange stores one. When a call behaves differently in the lab than it
 * does elsewhere, having the exact command - after interpolation, after signing -
 * is usually the shortest way to find out why.
 */
class CurlCommand
{
    /**
     * @param array{
     *     method: string,
     *     url: string,
     *     headers: array<int, array{key: string, value: string}>,
     *     body: string|array|null,
     *     settings: array<string, mixed>
     * } $request
     */
    public static function build(array $request): string
    {
        $method = strtoupper((string) ($request['method'] ?? 'GET'));
        $settings = (array) ($request['settings'] ?? []);

        $parts = ['curl'];

        if ($method !== 'GET') {
            $parts[] = '-X ' . $method;
        }

        $parts[] = self::quote((string) ($request['url'] ?? ''));

        foreach ((array) ($request['headers'] ?? []) as $header) {
            $key = trim((string) ($header['key'] ?? ''));

            if ($key === '' || (array_key_exists('enabled', $header) && !$header['enabled'])) {
                continue;
            }

            $parts[] = '-H ' . self::quote($key . ': ' . (string) ($header['value'] ?? ''));
        }

        $body = $request['body'] ?? null;

        if (is_array($body)) {
            foreach ($body as $key => $value) {
                if ($value instanceof \CURLFile) {
                    $parts[] = '-F ' . self::quote($key . '=@' . $value->getFilename());

                    continue;
                }

                $parts[] = '-F ' . self::quote($key . '=' . (string) $value);
            }
        }
        elseif (is_string($body) && $body !== '') {
            $parts[] = '--data-raw ' . self::quote($body);
        }

        if (isset($settings['verifySsl']) && !$settings['verifySsl']) {
            $parts[] = '--insecure';
        }

        if (!empty($settings['followRedirects'])) {
            $parts[] = '--location';
            $parts[] = '--max-redirs ' . (int) ($settings['maxRedirects'] ?? 5);
        }

        if (!empty($settings['proxyUrl'])) {
            $parts[] = '--proxy ' . self::quote((string) $settings['proxyUrl']);
        }

        if (!empty($settings['timeout'])) {
            $parts[] = '--max-time ' . (int) $settings['timeout'];
        }

        if (!empty($settings['acceptEncoding'])) {
            $parts[] = '--compressed';
        }

        $httpVersion = (string) ($settings['httpVersion'] ?? 'auto');

        if (in_array($httpVersion, ['1.0', '1.1', '2', '3'], true)) {
            $parts[] = '--http' . $httpVersion;
        }

        foreach ((array) ($settings['dnsResolve'] ?? []) as $entry) {
            $parts[] = '--resolve ' . self::quote((string) $entry);
        }

        return implode(" \\\n  ", $parts);
    }

    /**
     * POSIX single-quote escaping: everything is literal inside single quotes,
     * and an embedded quote is closed, escaped and reopened.
     */
    private static function quote(string $value): string
    {
        return "'" . str_replace("'", "'\\''", $value) . "'";
    }
}
