<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Core\Exceptions\Error;
use Espo\ORM\EntityManager;

/**
 * The one place a send is orchestrated, whichever engine ran it.
 *
 * PHP engine:      prepare -> send -> verify -> extract -> record.
 * Browser engine:  prepare (here) -> send (in the browser) -> verify -> extract
 *                  -> record (here).
 *
 * Verification deliberately stays on the server in both cases. If assertions
 * were evaluated in the browser for one engine and in PHP for the other, the
 * same test could pass in one and fail in the other, and the engine switch
 * would stop being a like-for-like comparison.
 */
class Executor
{
    public function __construct(
        private Preparer $preparer,
        private HttpClient $httpClient,
        private Assertions $assertions,
        private Extractors $extractors,
        private Recorder $recorder,
        private AttachmentReader $attachmentReader,
        private EntityManager $entityManager
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function prepare(array $input): array
    {
        try {
            return $this->preparer->prepare($input);
        }
        finally {
            // Certificates and multipart files are staged on disk only for the
            // duration of one call.
            if (empty($input['keepTempFiles'])) {
                $this->attachmentReader->cleanUp();
            }
        }
    }

    /**
     * Runs the request with the PHP engine.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function execute(array $input): array
    {
        $input['keepTempFiles'] = true;

        try {
            $prepared = $this->preparer->prepare($input);

            $protocol = (string) ($prepared['meta']['protocol'] ?? 'http');

            if ($protocol !== 'http') {
                throw new Error(
                    'API Lab: ' . strtoupper($protocol) . ' is a browser protocol - ' .
                    'switch the engine to JavaScript for this request.'
                );
            }

            $response = $this->httpClient->send($prepared['request']);

            return $this->finish($prepared, $response, $input, 'php');
        }
        finally {
            $this->attachmentReader->cleanUp();
        }
    }

    /**
     * Takes the result the browser engine produced and puts it through the same
     * verification and recording path.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function recordBrowserResult(array $input): array
    {
        $prepared = $this->prepare($input);

        $response = $this->normaliseBrowserResponse((array) ($input['response'] ?? []));

        // What the browser actually put on the wire wins for the record, but the
        // secret list and the assertions come from the server-side preparation.
        $sentRequest = (array) ($input['sentRequest'] ?? []);

        if ($sentRequest) {
            foreach (['method', 'url', 'headers', 'body'] as $key) {
                if (array_key_exists($key, $sentRequest)) {
                    $prepared['request'][$key] = $sentRequest[$key];
                }
            }
        }

        return $this->finish($prepared, $response, $input, 'javascript');
    }

    /**
     * @param array<string, mixed> $prepared
     * @param array<string, mixed> $response
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function finish(array $prepared, array $response, array $input, string $engine): array
    {
        $meta = (array) $prepared['meta'];

        $verification = $this->assertions->run((array) ($meta['assertions'] ?? []), $response);

        $extracted = $this->extractors->run((array) ($meta['extractors'] ?? []), $response);

        $verification['extracted'] = $extracted;

        $persisted = $this->persistExtracted($extracted, $meta['environmentId'] ?? null);

        $exchange = null;

        if (($input['saveExchange'] ?? true)) {
            $exchange = $this->recorder->record($prepared, $response, $verification, [
                'conversationId' => $input['conversationId'] ?? null,
                'conversationName' => $input['conversationName'] ?? null,
                'engine' => $engine,
                'isMonitorRun' => (bool) ($input['isMonitorRun'] ?? false),
            ]);
        }

        return [
            'response' => $response,
            'meta' => $this->publicMeta($meta),
            'request' => $this->publicRequest($prepared['request']),
            'assertions' => [
                'passed' => $verification['passed'],
                'failed' => $verification['failed'],
                'list' => $verification['list'],
            ],
            'extracted' => $extracted,
            'persistedVariables' => $persisted,
            'exchangeId' => $exchange?->getId(),
            'conversationId' => $exchange ? $exchange->get('apiConversationId') : ($input['conversationId'] ?? null),
            'sequence' => $exchange ? (int) $exchange->get('sequence') : null,
        ];
    }

    /**
     * The browser sends a slightly different shape (fetch has no timing
     * breakdown, headers arrive as a map); normalise it before anything else
     * touches it.
     *
     * @param array<string, mixed> $response
     * @return array<string, mixed>
     */
    private function normaliseBrowserResponse(array $response): array
    {
        $headers = [];

        $rawHeaders = $response['headers'] ?? [];

        if (is_array($rawHeaders)) {
            if ($rawHeaders && array_is_list($rawHeaders)) {
                foreach ($rawHeaders as $header) {
                    if (is_array($header)) {
                        $headers[] = [
                            'key' => (string) ($header['key'] ?? ''),
                            'value' => (string) ($header['value'] ?? ''),
                        ];
                    }
                }
            }
            else {
                foreach ($rawHeaders as $key => $value) {
                    $headers[] = ['key' => (string) $key, 'value' => (string) $value];
                }
            }
        }

        $body = (string) ($response['body'] ?? '');
        $statusCode = (int) ($response['statusCode'] ?? 0);

        return [
            'ok' => (bool) ($response['ok'] ?? ($statusCode >= 200 && $statusCode < 400)),
            'statusCode' => $statusCode,
            'statusText' => (string) ($response['statusText'] ?? HttpClient::reasonPhrase($statusCode)),
            'headers' => $headers,
            'body' => $body,
            'bodyEncoding' => (string) ($response['bodyEncoding'] ?? 'text'),
            'truncated' => (bool) ($response['truncated'] ?? false),
            'size' => (int) ($response['size'] ?? strlen($body)),
            'contentType' => (string) ($response['contentType'] ?? ''),
            'durationMs' => (int) ($response['durationMs'] ?? 0),
            'timings' => (array) ($response['timings'] ?? []),
            'redirects' => (array) ($response['redirects'] ?? []),
            'cookies' => (array) ($response['cookies'] ?? []),
            'verbose' => (string) ($response['verbose'] ?? ''),
            'error' => ($response['error'] ?? null) ? (string) $response['error'] : null,
            'effectiveUrl' => (string) ($response['effectiveUrl'] ?? ''),
            'httpVersion' => (string) ($response['httpVersion'] ?? ''),
        ];
    }

    /**
     * Writes extractor results back into the selected environment.
     *
     * @param array<int, array<string, mixed>> $extracted
     * @return array<int, string> the names that were stored
     */
    private function persistExtracted(array $extracted, $environmentId): array
    {
        $toPersist = array_filter(
            $extracted,
            fn (array $item) => ($item['target'] ?? '') === 'environment' && ($item['ok'] ?? false)
        );

        if (!$toPersist || !$environmentId) {
            return [];
        }

        $environment = $this->entityManager->getEntityById('ApiLabEnvironment', (string) $environmentId);

        if (!$environment) {
            return [];
        }

        $variables = Json::toList($environment->get('variables'));
        $names = [];

        foreach ($toPersist as $item) {
            $name = (string) $item['name'];
            $value = (string) $item['value'];
            $found = false;

            foreach ($variables as $index => $row) {
                if ((string) ($row['key'] ?? '') === $name) {
                    $variables[$index]['value'] = $value;
                    $found = true;

                    break;
                }
            }

            if (!$found) {
                $variables[] = [
                    'key' => $name,
                    'value' => $value,
                    'enabled' => true,
                    'secret' => false,
                    'description' => 'Set by an API Lab extractor.',
                ];
            }

            $names[] = $name;
        }

        $environment->set('variables', Json::pretty($variables));

        $this->entityManager->saveEntity($environment, ['skipAll' => true]);

        return $names;
    }

    /**
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function publicMeta(array $meta): array
    {
        unset($meta['secretValues']);

        return $meta;
    }

    /**
     * The request as it went out, for the "Request" tab of the viewer. Secrets
     * are left intact here: this goes back to the person who pressed Send, in
     * the same response, and seeing the real Authorization header is the point.
     *
     * @param array<string, mixed> $request
     * @return array<string, mixed>
     */
    private function publicRequest(array $request): array
    {
        $body = $request['body'] ?? null;

        if (is_array($body)) {
            $description = [];

            foreach ($body as $name => $value) {
                $description[] = $value instanceof \CURLFile
                    ? ['name' => $name, 'kind' => 'file', 'value' => $value->getPostFilename()]
                    : ['name' => $name, 'kind' => 'text', 'value' => (string) $value];
            }

            $body = $description;
        }

        return [
            'method' => $request['method'] ?? '',
            'url' => $request['url'] ?? '',
            'headers' => $request['headers'] ?? [],
            'body' => $body,
            'settings' => $this->publicSettings((array) ($request['settings'] ?? [])),
        ];
    }

    /**
     * @param array<string, mixed> $settings
     * @return array<string, mixed>
     */
    private function publicSettings(array $settings): array
    {
        foreach (['caCertPath', 'clientCertPath', 'clientKeyPath', 'clientKeyPassword', 'proxyAuth'] as $key) {
            unset($settings[$key]);
        }

        return $settings;
    }
}
