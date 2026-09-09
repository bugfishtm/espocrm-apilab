<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\NotFound;
use Espo\Modules\ApiLab\Core\Auth\Signer;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Turns "what the user configured" into "the exact bytes that go on the wire".
 *
 * Both engines go through here. The PHP engine hands the result straight to
 * cURL; the browser engine receives the same structure over the API and
 * reproduces it with fetch(). That is what makes the JavaScript/PHP switch a
 * genuine comparison rather than two independent implementations that drift.
 *
 * The order matters and is fixed: merge -> interpolate -> build URL -> build
 * body -> sign -> check policy. Signing has to see the final URL and the final
 * body, because OAuth 1.0a and AWS SigV4 cover both.
 */
class Preparer
{
    /** Files larger than this are not mirrored to the browser engine. */
    private const MAX_BROWSER_FILE_SIZE = 4194304;

    public const DEFAULT_SETTINGS = [
        'timeout' => 30,
        'connectTimeout' => 10,
        'followRedirects' => true,
        'maxRedirects' => 5,
        'verifySsl' => true,
        'verifyHost' => true,
        'acceptEncoding' => 'gzip, deflate',
        'httpVersion' => 'auto',
        'ipVersion' => 'auto',
        'sendCookies' => true,
        'cookieJar' => '',
        'retryCount' => 0,
        'retryDelayMs' => 500,
        'retryOnStatus' => [],
        'retryOnError' => false,
        'verbose' => false,
        'keepAlive' => true,
        'userAgent' => '',
        'referer' => '',
        'proxyUrl' => '',
        'proxyAuth' => '',
        'proxyType' => 'http',
        'noProxy' => '',
        'dnsResolve' => [],
        'urlEncodeParams' => true,
        'redactStoredCredentials' => true,
        'caCertAttachmentId' => null,
        'clientCertAttachmentId' => null,
        'clientKeyAttachmentId' => null,
        'clientKeyPassword' => '',
        'maxResponseSize' => 0,
    ];

    private const CONTENT_TYPE_MAP = [
        'json' => 'application/json',
        'text' => 'text/plain',
        'xml' => 'application/xml',
        'html' => 'text/html',
        'javascript' => 'application/javascript',
        'yaml' => 'application/yaml',
        'formUrlEncoded' => 'application/x-www-form-urlencoded',
        'graphql' => 'application/json',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private Signer $signer,
        private AttachmentReader $attachmentReader,
        private Guard $guard
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function prepare(array $input): array
    {
        $notes = [];

        $requestEntity = null;
        $requestId = $input['requestId'] ?? null;

        if ($requestId) {
            $requestEntity = $this->entityManager->getEntityById('ApiLabRequest', (string) $requestId);

            if (!$requestEntity) {
                throw new NotFound('API Lab: the request record no longer exists.');
            }
        }

        $spec = $this->mergeSpec($requestEntity, (array) ($input['spec'] ?? []));

        $collection = $this->loadCollection($spec['apiCollectionId'] ?? null);
        $environment = $this->loadEnvironment($input['environmentId'] ?? null);

        $interpolator = Interpolator::fromLists(
            $collection ? Json::toList($collection->get('variables')) : [],
            $environment ? Json::toList($environment->get('variables')) : [],
            Json::toList($spec['variables'] ?? []),
            $this->runtimeToList((array) ($input['runtimeVariables'] ?? []))
        );

        $settings = $this->mergeSettings($collection, $spec, (array) ($input['settingsOverride'] ?? []));
        $settings = $interpolator->renderDeep($settings);

        $method = $this->resolveMethod($spec);
        $url = $this->buildUrl($spec, $collection, $interpolator, $settings);

        $headers = $this->buildHeaders($spec, $collection, $interpolator);

        [$authType, $auth] = $this->resolveAuth($spec, $collection, $interpolator);

        $bodyResult = $this->buildBody($spec, $interpolator, $headers, $notes);
        $headers = $bodyResult['headers'];

        $userAgent = (string) ($settings['userAgent'] ?? '');

        if ($userAgent === '') {
            $settings['userAgent'] = 'EspoCRM-API-Lab/1.0';
        }

        $curlOptions = [];

        if ($authType !== 'none' && $authType !== '') {
            $signed = $this->signer->sign($authType, $auth, [
                'method' => $method,
                'url' => $url,
                'body' => is_string($bodyResult['body']) ? $bodyResult['body'] : null,
            ]);

            foreach ($signed['headers'] as $header) {
                $headers = $this->setHeader($headers, $header['key'], $header['value']);
            }

            if ($signed['query']) {
                $url = $this->appendQuery($url, $signed['query'], (bool) ($settings['urlEncodeParams'] ?? true));
            }

            $curlOptions = $signed['curlOptions'];

            if ($signed['note']) {
                $notes[] = $signed['note'];
            }
        }

        $settings = $this->resolveCertificatePaths($settings, $notes);

        $protocol = (string) ($spec['protocol'] ?? 'http');

        if ($protocol === 'http') {
            $this->guard->assertUrlAllowed($url);
        }

        $request = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $bodyResult['body'],
            'settings' => $settings,
            'curlOptions' => $curlOptions,
        ];

        return [
            'request' => $request,
            'meta' => [
                'requestId' => $requestEntity?->getId(),
                'requestName' => (string) ($spec['name'] ?? ''),
                'collectionId' => $collection?->getId(),
                'collectionName' => $collection ? (string) $collection->get('name') : null,
                'environmentId' => $environment?->getId(),
                'environmentName' => $environment ? (string) $environment->get('name') : null,
                'protocol' => $protocol,
                'engine' => (string) ($spec['engine'] ?? 'php'),
                'bodyType' => (string) ($spec['bodyType'] ?? 'none'),
                'authType' => $authType,
                'assertions' => Json::toList($spec['assertions'] ?? []),
                'extractors' => Json::toList($spec['extractors'] ?? []),
                'secretValues' => array_values($interpolator->getSecretValues()),
                'variables' => $this->publicVariables($interpolator),
                'notes' => $notes,
                'curl' => CurlCommand::build($request),
                'browserBody' => $bodyResult['browserBody'],
                'websocket' => $this->buildWebsocketMeta($spec, $interpolator),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $clientSpec
     * @return array<string, mixed>
     */
    private function mergeSpec(?Entity $entity, array $clientSpec): array
    {
        $base = [
            'name' => 'Untitled request',
            'protocol' => 'http',
            'method' => 'GET',
            'customMethod' => '',
            'url' => '',
            'engine' => 'php',
            'apiCollectionId' => null,
            'params' => [],
            'headers' => [],
            'bodyType' => 'none',
            'body' => '',
            'formFields' => [],
            'bodyAttachmentId' => null,
            'graphqlQuery' => '',
            'graphqlVariables' => '',
            'graphqlOperationName' => '',
            'authType' => 'inherit',
            'auth' => [],
            'settings' => [],
            'assertions' => [],
            'extractors' => [],
            'variables' => [],
            'websocket' => [],
        ];

        if ($entity) {
            // The binary-body attachment travels inside the settings blob rather
            // than in a column of its own: it is an internal reference, never a
            // field anyone edits by hand.
            $storedSettings = Json::toMap($entity->get('settings'));

            $base = array_merge($base, [
                'name' => (string) $entity->get('name'),
                'protocol' => (string) ($entity->get('protocol') ?: 'http'),
                'method' => (string) ($entity->get('method') ?: 'GET'),
                'customMethod' => (string) ($entity->get('customMethod') ?: ''),
                'url' => (string) ($entity->get('url') ?: ''),
                'engine' => (string) ($entity->get('engine') ?: 'php'),
                'apiCollectionId' => $entity->get('apiCollectionId'),
                'params' => Json::toList($entity->get('params')),
                'headers' => Json::toList($entity->get('headers')),
                'bodyType' => (string) ($entity->get('bodyType') ?: 'none'),
                'body' => (string) ($entity->get('body') ?: ''),
                'formFields' => Json::toList($entity->get('formFields')),
                'bodyAttachmentId' => $storedSettings['bodyAttachmentId'] ?? null,
                'websocket' => Json::toMap($entity->get('websocket')),
                'graphqlQuery' => (string) ($entity->get('graphqlQuery') ?: ''),
                'graphqlVariables' => (string) ($entity->get('graphqlVariables') ?: ''),
                'graphqlOperationName' => (string) ($entity->get('graphqlOperationName') ?: ''),
                'authType' => (string) ($entity->get('authType') ?: 'inherit'),
                'auth' => Json::toMap($entity->get('auth')),
                'settings' => $storedSettings,
                'assertions' => Json::toList($entity->get('assertions')),
                'extractors' => Json::toList($entity->get('extractors')),
                'variables' => Json::toList($entity->get('variables')),
            ]);
        }

        foreach ($base as $key => $value) {
            if (array_key_exists($key, $clientSpec)) {
                $base[$key] = $clientSpec[$key];
            }
        }

        return $base;
    }

    private function loadCollection($id): ?Entity
    {
        if (!$id) {
            return null;
        }

        return $this->entityManager->getEntityById('ApiLabCollection', (string) $id);
    }

    private function loadEnvironment($id): ?Entity
    {
        if (!$id) {
            return null;
        }

        return $this->entityManager->getEntityById('ApiLabEnvironment', (string) $id);
    }

    /**
     * @param array<string, string> $map
     * @return array<int, array<string, mixed>>
     */
    private function runtimeToList(array $map): array
    {
        $list = [];

        foreach ($map as $key => $value) {
            $list[] = [
                'key' => (string) $key,
                'value' => is_scalar($value) ? (string) $value : Json::encode($value),
            ];
        }

        return $list;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $override
     * @return array<string, mixed>
     */
    private function mergeSettings(?Entity $collection, array $spec, array $override): array
    {
        $settings = self::DEFAULT_SETTINGS;
        $settings['maxResponseSize'] = $this->guard->getMaxResponseSize();

        if ($collection) {
            $settings = array_merge($settings, Json::toMap($collection->get('settings')));
        }

        $settings = array_merge($settings, Json::toMap($spec['settings'] ?? []));
        $settings = array_merge($settings, $override);

        $settings['timeout'] = min((float) $settings['timeout'], (float) $this->guard->getMaxTimeout());
        $settings['maxResponseSize'] = min(
            (int) $settings['maxResponseSize'] ?: $this->guard->getMaxResponseSize(),
            $this->guard->getMaxResponseSize()
        );

        return $settings;
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function resolveMethod(array $spec): string
    {
        $method = strtoupper(trim((string) ($spec['method'] ?? 'GET')));

        if ($method === 'CUSTOM') {
            $custom = strtoupper(trim((string) ($spec['customMethod'] ?? '')));

            if ($custom === '') {
                throw new Error('API Lab: the custom method name is empty.');
            }

            $method = $custom;
        }

        if (!preg_match('/^[A-Z][A-Z0-9_-]{0,31}$/', $method)) {
            throw new Error('API Lab: "' . $method . '" is not a usable HTTP method.');
        }

        return $method;
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<string, mixed> $settings
     */
    private function buildUrl(array $spec, ?Entity $collection, Interpolator $interpolator, array $settings): string
    {
        $url = trim($interpolator->render((string) ($spec['url'] ?? '')));

        if ($url === '') {
            throw new Error('API Lab: the URL is empty.');
        }

        if (!preg_match('~^[a-z][a-z0-9+.-]*://~i', $url)) {
            $baseUrl = $collection ? trim($interpolator->render((string) $collection->get('baseUrl'))) : '';

            if ($baseUrl !== '') {
                $url = rtrim($baseUrl, '/') . '/' . ltrim($url, '/');
            }
        }

        $params = [];

        if ($collection) {
            foreach (Json::toPairList($collection->get('params')) as $pair) {
                $params[] = $pair;
            }
        }

        foreach (Json::toPairList($spec['params'] ?? []) as $pair) {
            $params[] = $pair;
        }

        $params = array_map(
            fn (array $pair) => [
                'key' => $interpolator->render($pair['key']),
                'value' => $interpolator->render($pair['value']),
            ],
            $params
        );

        if ($params) {
            $url = $this->appendQuery($url, $params, (bool) ($settings['urlEncodeParams'] ?? true));
        }

        return $url;
    }

    /**
     * @param array<int, array{key: string, value: string}> $params
     */
    private function appendQuery(string $url, array $params, bool $encode): string
    {
        $pieces = [];

        foreach ($params as $param) {
            $key = (string) $param['key'];
            $value = (string) $param['value'];

            $pieces[] = $encode
                ? rawurlencode($key) . '=' . rawurlencode($value)
                : $key . '=' . $value;
        }

        if (!$pieces) {
            return $url;
        }

        $fragment = '';
        $hashPosition = strpos($url, '#');

        if ($hashPosition !== false) {
            $fragment = substr($url, $hashPosition);
            $url = substr($url, 0, $hashPosition);
        }

        $separator = str_contains($url, '?') ? '&' : '?';

        return $url . $separator . implode('&', $pieces) . $fragment;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<int, array{key: string, value: string}>
     */
    private function buildHeaders(array $spec, ?Entity $collection, Interpolator $interpolator): array
    {
        $headers = [];

        if ($collection) {
            foreach (Json::toPairList($collection->get('headers')) as $pair) {
                $headers = $this->setHeader(
                    $headers,
                    $interpolator->render($pair['key']),
                    $interpolator->render($pair['value'])
                );
            }
        }

        foreach (Json::toPairList($spec['headers'] ?? []) as $pair) {
            $headers = $this->setHeader(
                $headers,
                $interpolator->render($pair['key']),
                $interpolator->render($pair['value'])
            );
        }

        return $headers;
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     * @return array<int, array{key: string, value: string}>
     */
    private function setHeader(array $headers, string $key, string $value): array
    {
        $key = trim($key);

        if ($key === '') {
            return $headers;
        }

        $lower = strtolower($key);

        foreach ($headers as $index => $header) {
            if (strtolower((string) $header['key']) === $lower) {
                $headers[$index] = ['key' => $key, 'value' => $value];

                return $headers;
            }
        }

        $headers[] = ['key' => $key, 'value' => $value];

        return $headers;
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     */
    private function hasHeader(array $headers, string $key): bool
    {
        foreach ($headers as $header) {
            if (strtolower((string) $header['key']) === strtolower($key)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function resolveAuth(array $spec, ?Entity $collection, Interpolator $interpolator): array
    {
        $authType = (string) ($spec['authType'] ?? 'inherit');
        $auth = Json::toMap($spec['auth'] ?? []);

        if ($authType === 'inherit') {
            if (!$collection) {
                return ['none', []];
            }

            $authType = (string) ($collection->get('authType') ?: 'none');
            $auth = Json::toMap($collection->get('auth'));
        }

        /** @var array<string, mixed> $rendered */
        $rendered = $interpolator->renderDeep($auth);

        return [$authType, $rendered];
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<int, array{key: string, value: string}> $headers
     * @param string[] $notes
     * @return array{
     *     body: string|array|null,
     *     headers: array<int, array{key: string, value: string}>,
     *     browserBody: array<string, mixed>|null
     * }
     */
    private function buildBody(array $spec, Interpolator $interpolator, array $headers, array &$notes): array
    {
        $bodyType = (string) ($spec['bodyType'] ?? 'none');

        $withContentType = function (array $headers) use ($bodyType): array {
            $contentType = self::CONTENT_TYPE_MAP[$bodyType] ?? null;

            if ($contentType !== null && !$this->hasHeader($headers, 'content-type')) {
                $headers = $this->setHeader($headers, 'Content-Type', $contentType);
            }

            return $headers;
        };

        switch ($bodyType) {
            case 'none':
                return ['body' => null, 'headers' => $headers, 'browserBody' => null];

            case 'graphql':
                $variables = Json::decode($interpolator->render((string) ($spec['graphqlVariables'] ?? '')));

                if ($variables === null && trim((string) ($spec['graphqlVariables'] ?? '')) !== '') {
                    $notes[] = 'The GraphQL variables are not valid JSON and were sent as an empty object.';
                }

                $payload = ['query' => $interpolator->render((string) ($spec['graphqlQuery'] ?? ''))];

                if (is_array($variables)) {
                    $payload['variables'] = $variables;
                }

                $operationName = trim($interpolator->render((string) ($spec['graphqlOperationName'] ?? '')));

                if ($operationName !== '') {
                    $payload['operationName'] = $operationName;
                }

                $body = Json::encode($payload);

                return [
                    'body' => $body,
                    'headers' => $withContentType($headers),
                    'browserBody' => ['kind' => 'text', 'value' => $body],
                ];

            case 'formUrlEncoded':
                $pieces = [];
                $preview = [];

                foreach (Json::toPairList($spec['formFields'] ?? []) as $pair) {
                    $key = $interpolator->render($pair['key']);
                    $value = $interpolator->render($pair['value']);

                    $pieces[] = rawurlencode($key) . '=' . rawurlencode($value);
                    $preview[] = ['name' => $key, 'kind' => 'text', 'value' => $value];
                }

                $body = implode('&', $pieces);

                return [
                    'body' => $body,
                    'headers' => $withContentType($headers),
                    'browserBody' => ['kind' => 'form', 'parts' => $preview],
                ];

            case 'multipartFormData':
                return $this->buildMultipart($spec, $interpolator, $headers, $notes);

            case 'binary':
                $attachmentId = (string) ($spec['bodyAttachmentId'] ?? '');
                $file = $this->attachmentReader->read($attachmentId ?: null);

                if ($file === null) {
                    $notes[] = 'No file is attached to the binary body; an empty body was sent.';

                    return ['body' => '', 'headers' => $headers, 'browserBody' => null];
                }

                if (!$this->hasHeader($headers, 'content-type')) {
                    $headers = $this->setHeader($headers, 'Content-Type', $file['type']);
                }

                $browserBody = strlen($file['contents']) <= self::MAX_BROWSER_FILE_SIZE
                    ? [
                        'kind' => 'binary',
                        'fileName' => $file['fileName'],
                        'contentType' => $file['type'],
                        'dataBase64' => base64_encode($file['contents']),
                    ]
                    : null;

                if ($browserBody === null) {
                    $notes[] = 'The binary body is too large to mirror to the browser engine; use the PHP engine.';
                }

                return ['body' => $file['contents'], 'headers' => $headers, 'browserBody' => $browserBody];

            default:
                $body = $interpolator->render((string) ($spec['body'] ?? ''));

                return [
                    'body' => $body === '' ? null : $body,
                    'headers' => $body === '' ? $headers : $withContentType($headers),
                    'browserBody' => $body === '' ? null : ['kind' => 'text', 'value' => $body],
                ];
        }
    }

    /**
     * @param array<string, mixed> $spec
     * @param array<int, array{key: string, value: string}> $headers
     * @param string[] $notes
     * @return array{body: array<string, mixed>, headers: array<int, array{key: string, value: string}>, browserBody: array<string, mixed>}
     */
    private function buildMultipart(array $spec, Interpolator $interpolator, array $headers, array &$notes): array
    {
        $body = [];
        $parts = [];

        foreach (Json::toList($spec['formFields'] ?? []) as $row) {
            if (array_key_exists('enabled', $row) && !$row['enabled']) {
                continue;
            }

            $name = $interpolator->render((string) ($row['key'] ?? ''));

            if ($name === '') {
                continue;
            }

            if ((string) ($row['type'] ?? 'text') !== 'file') {
                $value = $interpolator->render((string) ($row['value'] ?? ''));

                $body[$name] = $value;
                $parts[] = ['name' => $name, 'kind' => 'text', 'value' => $value];

                continue;
            }

            $attachmentId = (string) ($row['attachmentId'] ?? '');
            $file = $this->attachmentReader->read($attachmentId ?: null);

            if ($file === null) {
                $notes[] = 'The file for the part "' . $name . '" could not be read and was skipped.';

                continue;
            }

            $path = $this->attachmentReader->toTempFile($attachmentId);

            if ($path === null) {
                $notes[] = 'The file for the part "' . $name . '" could not be staged and was skipped.';

                continue;
            }

            $contentType = (string) ($row['contentType'] ?? '') ?: $file['type'];
            $fileName = (string) ($row['fileName'] ?? '') ?: $file['fileName'];

            $body[$name] = new \CURLFile($path, $contentType, $fileName);

            $parts[] = [
                'name' => $name,
                'kind' => 'file',
                'fileName' => $fileName,
                'contentType' => $contentType,
                'dataBase64' => strlen($file['contents']) <= self::MAX_BROWSER_FILE_SIZE
                    ? base64_encode($file['contents'])
                    : null,
            ];
        }

        // libcurl writes the multipart boundary itself, so a hand-set
        // Content-Type would produce a body the server cannot parse.
        $headers = array_values(array_filter(
            $headers,
            fn (array $header) => strtolower((string) $header['key']) !== 'content-type'
        ));

        return [
            'body' => $body,
            'headers' => $headers,
            'browserBody' => ['kind' => 'multipart', 'parts' => $parts],
        ];
    }

    /**
     * Client and CA certificates live as attachments; cURL needs paths.
     *
     * @param array<string, mixed> $settings
     * @param string[] $notes
     * @return array<string, mixed>
     */
    private function resolveCertificatePaths(array $settings, array &$notes): array
    {
        $map = [
            'caCertAttachmentId' => 'caCertPath',
            'clientCertAttachmentId' => 'clientCertPath',
            'clientKeyAttachmentId' => 'clientKeyPath',
        ];

        foreach ($map as $source => $target) {
            $attachmentId = $settings[$source] ?? null;

            if (!$attachmentId) {
                continue;
            }

            $path = $this->attachmentReader->toTempFile((string) $attachmentId, $target);

            if ($path === null) {
                $notes[] = 'The certificate file for "' . $target . '" could not be read.';

                continue;
            }

            $settings[$target] = $path;
        }

        return $settings;
    }

    /**
     * @return array<string, string>
     */
    private function publicVariables(Interpolator $interpolator): array
    {
        $secretValues = $interpolator->getSecretValues();
        $result = [];

        foreach ($interpolator->getValues() as $key => $value) {
            $result[$key] = array_key_exists($key, $secretValues) ? Redactor::MASK : $value;
        }

        return $result;
    }

    /**
     * WebSocket and SSE are browser-only protocols here. The prepared metadata
     * still goes through the same interpolation, so {{host}} works there too.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function buildWebsocketMeta(array $spec, Interpolator $interpolator): array
    {
        $websocket = Json::toMap($spec['websocket'] ?? []);

        return [
            'subprotocols' => array_values(array_filter(array_map(
                fn ($item) => trim($interpolator->render((string) $item)),
                (array) ($websocket['subprotocols'] ?? [])
            ))),
            'messages' => array_map(
                fn ($item) => [
                    'label' => (string) ($item['label'] ?? ''),
                    'payload' => $interpolator->render((string) ($item['payload'] ?? '')),
                    'format' => (string) ($item['format'] ?? 'text'),
                ],
                Json::toList($websocket['messages'] ?? [])
            ),
            'autoSendOnOpen' => (bool) ($websocket['autoSendOnOpen'] ?? false),
            'closeAfterMs' => (int) ($websocket['closeAfterMs'] ?? 0),
        ];
    }
}
