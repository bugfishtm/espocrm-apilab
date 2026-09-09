<?php

namespace Espo\Modules\ApiLab\Core\Import;

/**
 * Parses a curl command line into a request.
 *
 * This is the fastest way into the lab: every browser's network panel offers
 * "Copy as cURL", and most API documentation is written in curl. The parser
 * understands the flags those two sources actually emit, including the
 * line continuations and the mixed quoting they come wrapped in.
 */
class CurlImporter
{
    /**
     * @return array<string, mixed>
     */
    public function parse(string $command): array
    {
        $tokenList = $this->tokenize($command);

        $request = [
            'name' => '',
            'method' => '',
            'url' => '',
            'headers' => [],
            'params' => [],
            'bodyType' => 'none',
            'body' => '',
            'formFields' => [],
            'authType' => 'none',
            'auth' => [],
            'settings' => [],
            'description' => 'Imported from a curl command.',
        ];

        $dataPieces = [];
        $isGetWithData = false;
        $index = 0;
        $count = count($tokenList);

        while ($index < $count) {
            $token = $tokenList[$index];
            $index++;

            if ($token === 'curl') {
                continue;
            }

            $value = null;

            // --header=value is as common as --header value.
            if (str_starts_with($token, '--') && str_contains($token, '=')) {
                [$token, $value] = explode('=', $token, 2);
            }

            $next = function () use (&$index, $tokenList, $count, &$value) {
                if ($value !== null) {
                    $result = $value;
                    $value = null;

                    return $result;
                }

                return $index < $count ? $tokenList[$index++] : '';
            };

            switch ($token) {
                case '-X':
                case '--request':
                    $request['method'] = strtoupper($next());

                    break;

                case '-H':
                case '--header':
                    $header = $next();

                    if (str_contains($header, ':')) {
                        [$key, $headerValue] = explode(':', $header, 2);

                        $request['headers'][] = [
                            'key' => trim($key),
                            'value' => trim($headerValue),
                            'enabled' => true,
                        ];
                    }

                    break;

                case '-d':
                case '--data':
                case '--data-raw':
                case '--data-binary':
                case '--data-ascii':
                    $dataPieces[] = $next();

                    break;

                case '--data-urlencode':
                    $piece = $next();

                    if (str_contains($piece, '=')) {
                        [$key, $pieceValue] = explode('=', $piece, 2);
                        $dataPieces[] = rawurlencode($key) . '=' . rawurlencode($pieceValue);
                    }
                    else {
                        $dataPieces[] = rawurlencode($piece);
                    }

                    break;

                case '--json':
                    $dataPieces[] = $next();
                    $request['bodyType'] = 'json';

                    $request['headers'][] = ['key' => 'Content-Type', 'value' => 'application/json', 'enabled' => true];
                    $request['headers'][] = ['key' => 'Accept', 'value' => 'application/json', 'enabled' => true];

                    break;

                case '-F':
                case '--form':
                case '--form-string':
                    $piece = $next();
                    $request['bodyType'] = 'multipartFormData';

                    if (str_contains($piece, '=')) {
                        [$key, $pieceValue] = explode('=', $piece, 2);

                        $isFile = str_starts_with($pieceValue, '@') || str_starts_with($pieceValue, '<');

                        $request['formFields'][] = [
                            'key' => $key,
                            'value' => $isFile ? '' : $pieceValue,
                            'type' => $isFile ? 'file' : 'text',
                            'fileName' => $isFile ? ltrim($pieceValue, '@<') : '',
                            'enabled' => true,
                        ];
                    }

                    break;

                case '-u':
                case '--user':
                    $credentials = $next();
                    [$username, $password] = array_pad(explode(':', $credentials, 2), 2, '');

                    $request['authType'] = 'basic';
                    $request['auth'] = ['username' => $username, 'password' => $password];

                    break;

                case '-b':
                case '--cookie':
                    $request['headers'][] = ['key' => 'Cookie', 'value' => $next(), 'enabled' => true];

                    break;

                case '-A':
                case '--user-agent':
                    $request['settings']['userAgent'] = $next();

                    break;

                case '-e':
                case '--referer':
                    $request['settings']['referer'] = $next();

                    break;

                case '-x':
                case '--proxy':
                    $request['settings']['proxyUrl'] = $next();

                    break;

                case '--max-time':
                    $request['settings']['timeout'] = (float) $next();

                    break;

                case '--connect-timeout':
                    $request['settings']['connectTimeout'] = (float) $next();

                    break;

                case '--max-redirs':
                    $request['settings']['maxRedirects'] = (int) $next();

                    break;

                case '--resolve':
                    $request['settings']['dnsResolve'][] = $next();

                    break;

                case '-k':
                case '--insecure':
                    $request['settings']['verifySsl'] = false;
                    $request['settings']['verifyHost'] = false;

                    break;

                case '-L':
                case '--location':
                    $request['settings']['followRedirects'] = true;

                    break;

                case '--compressed':
                    $request['settings']['acceptEncoding'] = 'gzip, deflate';

                    break;

                case '-G':
                case '--get':
                    $isGetWithData = true;

                    break;

                case '-I':
                case '--head':
                    $request['method'] = 'HEAD';

                    break;

                case '--url':
                    $request['url'] = $next();

                    break;

                case '--http1.0':
                    $request['settings']['httpVersion'] = '1.0';

                    break;

                case '--http1.1':
                    $request['settings']['httpVersion'] = '1.1';

                    break;

                case '--http2':
                    $request['settings']['httpVersion'] = '2';

                    break;

                case '--http3':
                    $request['settings']['httpVersion'] = '3';

                    break;

                default:
                    if ($token === '' || str_starts_with($token, '-')) {
                        break;
                    }

                    if ($request['url'] === '') {
                        $request['url'] = $token;
                    }

                    break;
            }
        }

        $data = implode('&', $dataPieces);

        if ($isGetWithData && $data !== '') {
            $request['url'] = $this->appendQuery($request['url'], $data);
            $data = '';
        }

        if ($data !== '' && $request['bodyType'] !== 'multipartFormData') {
            $request['body'] = $data;

            if ($request['bodyType'] === 'none') {
                $request['bodyType'] = $this->guessBodyType($data, $request['headers']);
            }
        }

        if ($request['method'] === '') {
            $request['method'] = ($data !== '' || $request['formFields']) ? 'POST' : 'GET';
        }

        $request['url'] = $this->splitQuery($request['url'], $request['params']);
        $request['name'] = $this->buildName($request['method'], $request['url']);

        return $request;
    }

    /**
     * Splits a command line the way a POSIX shell would: single quotes are
     * literal, double quotes allow escapes, and a backslash before a newline
     * joins the lines. Windows-style ^ and PowerShell backtick continuations
     * are handled too, because that is what people paste.
     *
     * @return string[]
     */
    private function tokenize(string $command): array
    {
        $command = str_replace(["\r\n", "\r"], "\n", $command);
        $command = preg_replace('/\\\\\n|\^\n|`\n/', ' ', $command) ?? $command;
        $command = trim($command);

        $tokens = [];
        $current = '';
        $quote = null;
        $started = false;
        $length = strlen($command);

        for ($i = 0; $i < $length; $i++) {
            $character = $command[$i];

            if ($quote === "'") {
                if ($character === "'") {
                    $quote = null;

                    continue;
                }

                $current .= $character;

                continue;
            }

            if ($quote === '"') {
                if ($character === '\\' && $i + 1 < $length &&
                    in_array($command[$i + 1], ['"', '\\', '$', '`'], true)) {
                    $current .= $command[++$i];

                    continue;
                }

                if ($character === '"') {
                    $quote = null;

                    continue;
                }

                $current .= $character;

                continue;
            }

            if ($character === "'" || $character === '"') {
                $quote = $character;
                $started = true;

                continue;
            }

            if ($character === '\\' && $i + 1 < $length) {
                $current .= $command[++$i];
                $started = true;

                continue;
            }

            if (preg_match('/\s/', $character)) {
                if ($current !== '' || $started) {
                    $tokens[] = $current;
                    $current = '';
                    $started = false;
                }

                continue;
            }

            $current .= $character;
            $started = true;
        }

        if ($current !== '' || $started) {
            $tokens[] = $current;
        }

        return $tokens;
    }

    /**
     * @param array<int, array<string, mixed>> $headers
     */
    private function guessBodyType(string $data, array $headers): string
    {
        foreach ($headers as $header) {
            if (strtolower((string) $header['key']) !== 'content-type') {
                continue;
            }

            $value = strtolower((string) $header['value']);

            if (str_contains($value, 'json')) {
                return 'json';
            }

            if (str_contains($value, 'xml')) {
                return 'xml';
            }

            if (str_contains($value, 'x-www-form-urlencoded')) {
                return 'formUrlEncoded';
            }

            if (str_contains($value, 'text/')) {
                return 'text';
            }
        }

        $trimmed = ltrim($data);

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            return 'json';
        }

        if (str_starts_with($trimmed, '<')) {
            return 'xml';
        }

        if (preg_match('/^[^=&\s]+=[^&]*(&[^=&\s]+=[^&]*)*$/', $trimmed)) {
            return 'formUrlEncoded';
        }

        return 'raw';
    }

    /**
     * Moves the query string into the params editor, which is where it can
     * actually be worked with.
     *
     * @param array<int, array<string, mixed>> $params
     */
    private function splitQuery(string $url, array &$params): string
    {
        $position = strpos($url, '?');

        if ($position === false) {
            return $url;
        }

        $query = substr($url, $position + 1);
        $base = substr($url, 0, $position);

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            $params[] = [
                'key' => rawurldecode($key),
                'value' => rawurldecode($value),
                'enabled' => true,
            ];
        }

        return $base;
    }

    private function appendQuery(string $url, string $query): string
    {
        return $url . (str_contains($url, '?') ? '&' : '?') . $query;
    }

    private function buildName(string $method, string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: 'request');

        return trim($method . ' ' . $host . $path);
    }
}
