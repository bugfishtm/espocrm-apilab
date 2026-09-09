<?php

namespace Espo\Modules\ApiLab\Core\Auth;

use Espo\Core\Exceptions\Error;

/**
 * Turns an auth configuration into concrete request material: headers, query
 * parameters and - for the schemes that only libcurl can speak - cURL options.
 *
 * Signing happens after the URL and the body are final, because several schemes
 * (OAuth 1.0a, AWS SigV4) sign exactly those bytes.
 *
 * The browser engine mirrors every scheme it can implement with the Web Crypto
 * API; digest, NTLM and RSA-signed JWTs are server-only and are reported as such
 * rather than silently skipped.
 */
class Signer
{
    /**
     * @param array<string, mixed> $auth
     * @param array{method: string, url: string, body: string|null} $request
     * @return array{
     *     headers: array<int, array{key: string, value: string}>,
     *     query: array<int, array{key: string, value: string}>,
     *     curlOptions: array<int, mixed>,
     *     note: string|null
     * }
     */
    public function sign(string $type, array $auth, array $request): array
    {
        $result = [
            'headers' => [],
            'query' => [],
            'curlOptions' => [],
            'note' => null,
        ];

        $method = strtoupper($request['method'] ?? 'GET');
        $url = (string) ($request['url'] ?? '');
        $body = $request['body'] ?? null;

        switch ($type) {
            case '':
            case 'none':
            case 'inherit':
                return $result;

            case 'basic':
                $result['headers'][] = [
                    'key' => 'Authorization',
                    'value' => 'Basic ' . base64_encode(
                        (string) ($auth['username'] ?? '') . ':' . (string) ($auth['password'] ?? '')
                    ),
                ];

                return $result;

            case 'bearer':
                $prefix = (string) ($auth['prefix'] ?? 'Bearer');
                $token = (string) ($auth['token'] ?? '');

                $result['headers'][] = [
                    'key' => (string) ($auth['headerName'] ?? 'Authorization'),
                    'value' => trim($prefix . ' ' . $token),
                ];

                return $result;

            case 'oauth2':
                $prefix = (string) ($auth['prefix'] ?? 'Bearer');
                $token = (string) ($auth['accessToken'] ?? '');

                if ($token === '') {
                    $result['note'] = 'No OAuth 2.0 access token yet - use "Get token" first.';

                    return $result;
                }

                if (($auth['addTo'] ?? 'header') === 'query') {
                    $result['query'][] = [
                        'key' => (string) ($auth['queryName'] ?? 'access_token'),
                        'value' => $token,
                    ];

                    return $result;
                }

                $result['headers'][] = [
                    'key' => (string) ($auth['headerName'] ?? 'Authorization'),
                    'value' => trim($prefix . ' ' . $token),
                ];

                return $result;

            case 'apiKey':
            case 'customHeader':
                $key = (string) ($auth['key'] ?? ($type === 'apiKey' ? 'X-Api-Key' : 'Authorization'));
                $value = (string) ($auth['value'] ?? '');
                $in = (string) ($auth['in'] ?? 'header');

                if ($in === 'query') {
                    $result['query'][] = ['key' => $key, 'value' => $value];
                }
                elseif ($in === 'cookie') {
                    $result['headers'][] = ['key' => 'Cookie', 'value' => $key . '=' . $value];
                }
                else {
                    $result['headers'][] = ['key' => $key, 'value' => $value];
                }

                return $result;

            case 'espoApiKey':
                $result['headers'][] = [
                    'key' => 'X-Api-Key',
                    'value' => (string) ($auth['apiKey'] ?? ''),
                ];

                return $result;

            case 'espoHmac':
                $result['headers'][] = [
                    'key' => 'X-Hmac-Authorization',
                    'value' => $this->buildEspoHmac($auth, $method, $url),
                ];

                return $result;

            case 'jwtBearer':
                $result['headers'][] = [
                    'key' => (string) ($auth['headerName'] ?? 'Authorization'),
                    'value' => trim(((string) ($auth['prefix'] ?? 'Bearer')) . ' ' . $this->buildJwt($auth)),
                ];

                return $result;

            case 'oauth1':
                return $this->signOauth1($auth, $method, $url, $body, $result);

            case 'awsSigV4':
                return $this->signAwsV4($auth, $method, $url, $body, $result);

            case 'digest':
                $result['curlOptions'][CURLOPT_HTTPAUTH] = CURLAUTH_DIGEST;
                $result['curlOptions'][CURLOPT_USERPWD] =
                    (string) ($auth['username'] ?? '') . ':' . (string) ($auth['password'] ?? '');

                return $result;

            case 'ntlm':
                $result['curlOptions'][CURLOPT_HTTPAUTH] = CURLAUTH_NTLM;
                $domain = (string) ($auth['domain'] ?? '');
                $user = (string) ($auth['username'] ?? '');

                $result['curlOptions'][CURLOPT_USERPWD] =
                    ($domain !== '' ? $domain . '\\' : '') . $user . ':' . (string) ($auth['password'] ?? '');

                return $result;
        }

        throw new Error('API Lab: unknown auth type "' . $type . '".');
    }

    /**
     * EspoCRM's own HMAC scheme, so the lab can test the CRM it lives in.
     * The signed string is "METHOD /path-after-api-v1".
     */
    private function buildEspoHmac(array $auth, string $method, string $url): string
    {
        $apiKey = (string) ($auth['apiKey'] ?? '');
        $secretKey = (string) ($auth['secretKey'] ?? '');

        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $marker = '/api/v1/';
        $position = strpos($path, $marker);

        if ($position !== false) {
            $path = substr($path, $position + strlen($marker));
        }

        $path = ltrim($path, '/');

        $signature = hash_hmac('sha256', $method . ' ' . $path, $secretKey, true);

        return base64_encode($apiKey . ':' . $signature);
    }

    private function buildJwt(array $auth): string
    {
        $algorithm = strtoupper((string) ($auth['algorithm'] ?? 'HS256'));

        $header = ['alg' => $algorithm, 'typ' => 'JWT'];

        if (!empty($auth['keyId'])) {
            $header['kid'] = (string) $auth['keyId'];
        }

        $payload = [];

        if (!empty($auth['payload'])) {
            $decoded = json_decode((string) $auth['payload'], true);

            if (is_array($decoded)) {
                $payload = $decoded;
            }
        }

        $now = time();

        if (!array_key_exists('iat', $payload)) {
            $payload['iat'] = $now;
        }

        $ttl = (int) ($auth['ttl'] ?? 0);

        if ($ttl > 0 && !array_key_exists('exp', $payload)) {
            $payload['exp'] = $now + $ttl;
        }

        $segments = [
            $this->base64Url(json_encode($header, JSON_UNESCAPED_SLASHES)),
            $this->base64Url(json_encode($payload, JSON_UNESCAPED_SLASHES)),
        ];

        $signingInput = implode('.', $segments);
        $secret = (string) ($auth['secret'] ?? '');

        if (!empty($auth['secretIsBase64'])) {
            $decodedSecret = base64_decode($secret, true);

            if ($decodedSecret !== false) {
                $secret = $decodedSecret;
            }
        }

        $signature = match ($algorithm) {
            'HS256' => hash_hmac('sha256', $signingInput, $secret, true),
            'HS384' => hash_hmac('sha384', $signingInput, $secret, true),
            'HS512' => hash_hmac('sha512', $signingInput, $secret, true),
            'RS256', 'RS384', 'RS512' => $this->rsaSign($signingInput, $secret, $algorithm),
            'none' => '',
            default => throw new Error('API Lab: unsupported JWT algorithm "' . $algorithm . '".'),
        };

        return $signingInput . '.' . $this->base64Url($signature);
    }

    private function rsaSign(string $input, string $privateKey, string $algorithm): string
    {
        if (!function_exists('openssl_sign')) {
            throw new Error('API Lab: the OpenSSL extension is required for ' . $algorithm . ' JWTs.');
        }

        $key = @openssl_pkey_get_private($privateKey);

        if ($key === false) {
            throw new Error('API Lab: the JWT private key could not be read.');
        }

        $algorithmId = match ($algorithm) {
            'RS384' => OPENSSL_ALGO_SHA384,
            'RS512' => OPENSSL_ALGO_SHA512,
            default => OPENSSL_ALGO_SHA256,
        };

        $signature = '';

        if (!openssl_sign($input, $signature, $key, $algorithmId)) {
            throw new Error('API Lab: the JWT could not be signed.');
        }

        return $signature;
    }

    /**
     * OAuth 1.0a, one-legged or with a token. The signature base string covers
     * the query parameters and, for a form-encoded body, the body parameters.
     */
    private function signOauth1(array $auth, string $method, string $url, ?string $body, array $result): array
    {
        $signatureMethod = strtoupper((string) ($auth['signatureMethod'] ?? 'HMAC-SHA1'));

        $oauthParams = [
            'oauth_consumer_key' => (string) ($auth['consumerKey'] ?? ''),
            'oauth_nonce' => (string) ($auth['nonce'] ?? bin2hex(random_bytes(16))),
            'oauth_signature_method' => $signatureMethod,
            'oauth_timestamp' => (string) ($auth['timestamp'] ?? time()),
            'oauth_version' => '1.0',
        ];

        if (!empty($auth['token'])) {
            $oauthParams['oauth_token'] = (string) $auth['token'];
        }

        if (!empty($auth['callback'])) {
            $oauthParams['oauth_callback'] = (string) $auth['callback'];
        }

        if (!empty($auth['verifier'])) {
            $oauthParams['oauth_verifier'] = (string) $auth['verifier'];
        }

        $signingParams = $oauthParams;

        $query = (string) (parse_url($url, PHP_URL_QUERY) ?? '');

        if ($query !== '') {
            parse_str($query, $queryParams);
            $signingParams = array_merge($signingParams, $this->flatten($queryParams));
        }

        if (is_string($body) && $body !== '' && !empty($auth['includeBodyInSignature'])) {
            parse_str($body, $bodyParams);
            $signingParams = array_merge($signingParams, $this->flatten($bodyParams));
        }

        $baseUrl = $this->baseUrlForSignature($url);

        ksort($signingParams);

        $parameterString = implode('&', array_map(
            fn ($key, $value) => $this->rfc3986($key) . '=' . $this->rfc3986((string) $value),
            array_keys($signingParams),
            array_values($signingParams)
        ));

        $baseString = strtoupper($method) . '&' . $this->rfc3986($baseUrl) . '&' .
            $this->rfc3986($parameterString);

        $signingKey = $this->rfc3986((string) ($auth['consumerSecret'] ?? '')) . '&' .
            $this->rfc3986((string) ($auth['tokenSecret'] ?? ''));

        $signature = match ($signatureMethod) {
            'HMAC-SHA1' => base64_encode(hash_hmac('sha1', $baseString, $signingKey, true)),
            'HMAC-SHA256' => base64_encode(hash_hmac('sha256', $baseString, $signingKey, true)),
            'PLAINTEXT' => $signingKey,
            default => throw new Error(
                'API Lab: unsupported OAuth 1.0a signature method "' . $signatureMethod . '".'
            ),
        };

        $oauthParams['oauth_signature'] = $signature;

        if (($auth['addTo'] ?? 'header') === 'query') {
            foreach ($oauthParams as $key => $value) {
                $result['query'][] = ['key' => $key, 'value' => (string) $value];
            }

            return $result;
        }

        ksort($oauthParams);

        $pieces = [];

        if (!empty($auth['realm'])) {
            $pieces[] = 'realm="' . $this->rfc3986((string) $auth['realm']) . '"';
        }

        foreach ($oauthParams as $key => $value) {
            $pieces[] = $this->rfc3986($key) . '="' . $this->rfc3986((string) $value) . '"';
        }

        $result['headers'][] = [
            'key' => 'Authorization',
            'value' => 'OAuth ' . implode(', ', $pieces),
        ];

        return $result;
    }

    /**
     * AWS Signature Version 4. Multipart bodies are signed as UNSIGNED-PAYLOAD
     * because libcurl assembles those bytes itself.
     */
    private function signAwsV4(array $auth, string $method, string $url, ?string $body, array $result): array
    {
        $accessKey = (string) ($auth['accessKey'] ?? '');
        $secretKey = (string) ($auth['secretKey'] ?? '');
        $region = (string) ($auth['region'] ?? 'us-east-1');
        $service = (string) ($auth['service'] ?? 'execute-api');
        $sessionToken = (string) ($auth['sessionToken'] ?? '');

        $parts = parse_url($url);

        if ($parts === false || empty($parts['host'])) {
            throw new Error('API Lab: the URL must be absolute to sign it with AWS SigV4.');
        }

        $host = (string) $parts['host'];

        if (!empty($parts['port'])) {
            $defaultPort = ($parts['scheme'] ?? 'https') === 'https' ? 443 : 80;

            if ((int) $parts['port'] !== $defaultPort) {
                $host .= ':' . $parts['port'];
            }
        }

        $amzDate = gmdate('Ymd\THis\Z');
        $shortDate = substr($amzDate, 0, 8);

        $payloadHash = $body === null
            ? hash('sha256', '')
            : hash('sha256', $body);

        if (!empty($auth['unsignedPayload'])) {
            $payloadHash = 'UNSIGNED-PAYLOAD';
        }

        $canonicalUri = $this->canonicalUri((string) ($parts['path'] ?? '/'));
        $canonicalQuery = $this->canonicalQuery((string) ($parts['query'] ?? ''));

        $headerMap = [
            'host' => $host,
            'x-amz-date' => $amzDate,
            'x-amz-content-sha256' => $payloadHash,
        ];

        if ($sessionToken !== '') {
            $headerMap['x-amz-security-token'] = $sessionToken;
        }

        ksort($headerMap);

        $canonicalHeaders = '';

        foreach ($headerMap as $key => $value) {
            $canonicalHeaders .= $key . ':' . preg_replace('/\s+/', ' ', trim($value)) . "\n";
        }

        $signedHeaders = implode(';', array_keys($headerMap));

        $canonicalRequest = implode("\n", [
            strtoupper($method),
            $canonicalUri,
            $canonicalQuery,
            $canonicalHeaders,
            $signedHeaders,
            $payloadHash,
        ]);

        $scope = $shortDate . '/' . $region . '/' . $service . '/aws4_request';

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $amzDate,
            $scope,
            hash('sha256', $canonicalRequest),
        ]);

        $dateKey = hash_hmac('sha256', $shortDate, 'AWS4' . $secretKey, true);
        $regionKey = hash_hmac('sha256', $region, $dateKey, true);
        $serviceKey = hash_hmac('sha256', $service, $regionKey, true);
        $signingKey = hash_hmac('sha256', 'aws4_request', $serviceKey, true);

        $signature = hash_hmac('sha256', $stringToSign, $signingKey);

        $result['headers'][] = ['key' => 'X-Amz-Date', 'value' => $amzDate];
        $result['headers'][] = ['key' => 'X-Amz-Content-Sha256', 'value' => $payloadHash];

        if ($sessionToken !== '') {
            $result['headers'][] = ['key' => 'X-Amz-Security-Token', 'value' => $sessionToken];
        }

        $result['headers'][] = [
            'key' => 'Authorization',
            'value' => 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope .
                ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
        ];

        return $result;
    }

    private function canonicalUri(string $path): string
    {
        if ($path === '') {
            return '/';
        }

        $segments = explode('/', $path);

        $encoded = array_map(
            fn (string $segment) => $this->rfc3986(rawurldecode($segment)),
            $segments
        );

        return implode('/', $encoded);
    }

    private function canonicalQuery(string $query): string
    {
        if ($query === '') {
            return '';
        }

        $pairs = [];

        foreach (explode('&', $query) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            $pairs[] = [
                $this->rfc3986(rawurldecode($key)),
                $this->rfc3986(rawurldecode($value)),
            ];
        }

        usort($pairs, function (array $a, array $b): int {
            return $a[0] === $b[0] ? strcmp($a[1], $b[1]) : strcmp($a[0], $b[0]);
        });

        return implode('&', array_map(fn (array $pair) => $pair[0] . '=' . $pair[1], $pairs));
    }

    private function baseUrlForSignature(string $url): string
    {
        $parts = parse_url($url);

        $scheme = strtolower((string) ($parts['scheme'] ?? 'https'));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $port = isset($parts['port']) ? (int) $parts['port'] : null;

        if ($port !== null &&
            !($scheme === 'http' && $port === 80) &&
            !($scheme === 'https' && $port === 443)) {
            $host .= ':' . $port;
        }

        return $scheme . '://' . $host . ((string) ($parts['path'] ?? ''));
    }

    /**
     * @param array<string, mixed> $params
     * @return array<string, string>
     */
    private function flatten(array $params, string $prefix = ''): array
    {
        $result = [];

        foreach ($params as $key => $value) {
            $name = $prefix === '' ? (string) $key : $prefix . '[' . $key . ']';

            if (is_array($value)) {
                $result = array_merge($result, $this->flatten($value, $name));

                continue;
            }

            $result[$name] = (string) $value;
        }

        return $result;
    }

    private function rfc3986(string $value): string
    {
        return str_replace(['+', '%7E'], ['%20', '~'], rawurlencode($value));
    }

    private function base64Url(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }
}
