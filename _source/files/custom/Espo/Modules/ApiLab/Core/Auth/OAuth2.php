<?php

namespace Espo\Modules\ApiLab\Core\Auth;

use Espo\Core\Exceptions\Error;
use Espo\Modules\ApiLab\Core\Guard;
use Espo\Modules\ApiLab\Core\HttpClient;
use Espo\Modules\ApiLab\Core\Json;
use Espo\ORM\EntityManager;

/**
 * OAuth 2.0 token acquisition, kept on the server.
 *
 * Tokens are fetched here rather than in the browser for two reasons: the
 * client secret never has to leave the server, and the resulting token can be
 * cached on the environment so that every request using that environment picks
 * it up - including the scheduled monitor, which has no browser at all.
 *
 * Supported grants: client_credentials, password, refresh_token and
 * authorization_code (with PKCE). The interactive redirect step happens in the
 * user's own browser; only the code exchange comes back here.
 */
class OAuth2
{
    public function __construct(
        private HttpClient $httpClient,
        private EntityManager $entityManager,
        private Guard $guard
    ) {}

    /**
     * @param array<string, mixed> $auth
     * @return array<string, mixed>
     */
    public function fetchToken(array $auth, ?string $environmentId = null): array
    {
        $tokenUrl = trim((string) ($auth['tokenUrl'] ?? ''));

        if ($tokenUrl === '') {
            throw new Error('API Lab: the OAuth 2.0 token URL is empty.');
        }

        $this->guard->assertUrlAllowed($tokenUrl);

        $grantType = (string) ($auth['grantType'] ?? 'client_credentials');

        $fields = ['grant_type' => $grantType];

        $clientId = (string) ($auth['clientId'] ?? '');
        $clientSecret = (string) ($auth['clientSecret'] ?? '');

        switch ($grantType) {
            case 'password':
                $fields['username'] = (string) ($auth['username'] ?? '');
                $fields['password'] = (string) ($auth['password'] ?? '');

                break;

            case 'refresh_token':
                $fields['refresh_token'] = (string) ($auth['refreshToken'] ?? '');

                break;

            case 'authorization_code':
                $fields['code'] = (string) ($auth['code'] ?? '');
                $fields['redirect_uri'] = (string) ($auth['redirectUri'] ?? '');

                if (!empty($auth['codeVerifier'])) {
                    $fields['code_verifier'] = (string) $auth['codeVerifier'];
                }

                break;

            case 'client_credentials':
                break;

            default:
                throw new Error('API Lab: unsupported OAuth 2.0 grant "' . $grantType . '".');
        }

        $scope = trim((string) ($auth['scope'] ?? ''));

        if ($scope !== '') {
            $fields['scope'] = $scope;
        }

        $audience = trim((string) ($auth['audience'] ?? ''));

        if ($audience !== '') {
            $fields['audience'] = $audience;
        }

        foreach (Json::toPairList($auth['extraParams'] ?? []) as $pair) {
            $fields[$pair['key']] = $pair['value'];
        }

        $headers = [
            ['key' => 'Content-Type', 'value' => 'application/x-www-form-urlencoded'],
            ['key' => 'Accept', 'value' => 'application/json'],
        ];

        if (($auth['clientAuth'] ?? 'body') === 'basic') {
            $headers[] = [
                'key' => 'Authorization',
                'value' => 'Basic ' . base64_encode($clientId . ':' . $clientSecret),
            ];
        }
        else {
            if ($clientId !== '') {
                $fields['client_id'] = $clientId;
            }

            if ($clientSecret !== '') {
                $fields['client_secret'] = $clientSecret;
            }
        }

        $body = http_build_query($fields, '', '&', PHP_QUERY_RFC3986);

        $settings = [
            'timeout' => min(60, $this->guard->getMaxTimeout()),
            'connectTimeout' => 15,
            'followRedirects' => true,
            'maxRedirects' => 3,
            'verifySsl' => (bool) ($auth['verifySsl'] ?? true),
            'verifyHost' => (bool) ($auth['verifySsl'] ?? true),
            'acceptEncoding' => 'gzip, deflate',
            'userAgent' => 'EspoCRM-API-Lab/1.0',
            'maxResponseSize' => 262144,
        ];

        $response = $this->httpClient->send([
            'method' => 'POST',
            'url' => $tokenUrl,
            'headers' => $headers,
            'body' => $body,
            'settings' => $settings,
            'curlOptions' => [],
        ]);

        $payload = Json::decode((string) ($response['body'] ?? ''));

        $result = [
            'ok' => (bool) $response['ok'],
            'statusCode' => (int) $response['statusCode'],
            'error' => $response['error'],
            'raw' => (string) ($response['body'] ?? ''),
            'accessToken' => '',
            'refreshToken' => '',
            'tokenType' => '',
            'expiresIn' => 0,
            'expiresAt' => null,
            'scope' => '',
        ];

        if (is_array($payload)) {
            $result['accessToken'] = (string) ($payload['access_token'] ?? '');
            $result['refreshToken'] = (string) ($payload['refresh_token'] ?? '');
            $result['tokenType'] = (string) ($payload['token_type'] ?? 'Bearer');
            $result['expiresIn'] = (int) ($payload['expires_in'] ?? 0);
            $result['scope'] = (string) ($payload['scope'] ?? '');

            if ($result['expiresIn'] > 0) {
                $result['expiresAt'] = gmdate('Y-m-d H:i:s', time() + $result['expiresIn']);
            }

            if (!empty($payload['error'])) {
                $result['ok'] = false;
                $result['error'] = trim(
                    (string) $payload['error'] . ' ' . (string) ($payload['error_description'] ?? '')
                );
            }
        }
        elseif ($result['ok']) {
            $result['ok'] = false;
            $result['error'] = 'The token endpoint did not return JSON.';
        }

        if ($result['ok'] && $result['accessToken'] === '') {
            $result['ok'] = false;
            $result['error'] = $result['error'] ?: 'The token endpoint returned no access_token.';
        }

        if ($result['ok'] && $environmentId) {
            $this->cacheToken($environmentId, $auth, $result);
        }

        return $result;
    }

    /**
     * Builds the URL the user opens to approve an authorization-code grant.
     * PKCE is generated here and the verifier travels back with the result, so
     * the browser never has to implement S256 itself.
     *
     * @param array<string, mixed> $auth
     * @return array<string, mixed>
     */
    public function buildAuthorizeUrl(array $auth): array
    {
        $authUrl = trim((string) ($auth['authUrl'] ?? ''));

        if ($authUrl === '') {
            throw new Error('API Lab: the OAuth 2.0 authorization URL is empty.');
        }

        $this->guard->assertUrlAllowed($authUrl);

        $state = bin2hex(random_bytes(12));
        $verifier = null;
        $challenge = null;

        if (!empty($auth['usePkce'])) {
            $verifier = rtrim(strtr(base64_encode(random_bytes(48)), '+/', '-_'), '=');
            $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        }

        $query = [
            'response_type' => 'code',
            'client_id' => (string) ($auth['clientId'] ?? ''),
            'redirect_uri' => (string) ($auth['redirectUri'] ?? ''),
            'state' => $state,
        ];

        $scope = trim((string) ($auth['scope'] ?? ''));

        if ($scope !== '') {
            $query['scope'] = $scope;
        }

        $audience = trim((string) ($auth['audience'] ?? ''));

        if ($audience !== '') {
            $query['audience'] = $audience;
        }

        if ($challenge !== null) {
            $query['code_challenge'] = $challenge;
            $query['code_challenge_method'] = 'S256';
        }

        foreach (Json::toPairList($auth['extraAuthParams'] ?? []) as $pair) {
            $query[$pair['key']] = $pair['value'];
        }

        $separator = str_contains($authUrl, '?') ? '&' : '?';

        return [
            'url' => $authUrl . $separator . http_build_query($query, '', '&', PHP_QUERY_RFC3986),
            'state' => $state,
            'codeVerifier' => $verifier,
        ];
    }

    /**
     * @param array<string, mixed> $auth
     * @param array<string, mixed> $result
     */
    private function cacheToken(string $environmentId, array $auth, array $result): void
    {
        $environment = $this->entityManager->getEntityById('ApiLabEnvironment', $environmentId);

        if (!$environment) {
            return;
        }

        $cache = Json::toMap($environment->get('tokenCache'));

        $key = $this->cacheKey($auth);

        $cache[$key] = [
            'accessToken' => $result['accessToken'],
            'refreshToken' => $result['refreshToken'],
            'tokenType' => $result['tokenType'],
            'expiresAt' => $result['expiresAt'],
            'scope' => $result['scope'],
            'obtainedAt' => gmdate('Y-m-d H:i:s'),
            'tokenUrl' => (string) ($auth['tokenUrl'] ?? ''),
        ];

        $environment->set('tokenCache', Json::pretty($cache));

        $this->entityManager->saveEntity($environment, ['skipAll' => true]);
    }

    /**
     * @param array<string, mixed> $auth
     */
    public function cacheKey(array $auth): string
    {
        return substr(md5(implode('|', [
            (string) ($auth['tokenUrl'] ?? ''),
            (string) ($auth['clientId'] ?? ''),
            (string) ($auth['scope'] ?? ''),
            (string) ($auth['grantType'] ?? ''),
            (string) ($auth['username'] ?? ''),
        ])), 0, 16);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function readCachedToken(?string $environmentId, array $auth): ?array
    {
        if (!$environmentId) {
            return null;
        }

        $environment = $this->entityManager->getEntityById('ApiLabEnvironment', $environmentId);

        if (!$environment) {
            return null;
        }

        $cache = Json::toMap($environment->get('tokenCache'));
        $entry = $cache[$this->cacheKey($auth)] ?? null;

        if (!is_array($entry) || empty($entry['accessToken'])) {
            return null;
        }

        return $entry;
    }
}
