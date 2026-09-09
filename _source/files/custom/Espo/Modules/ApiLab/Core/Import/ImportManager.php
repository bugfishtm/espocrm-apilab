<?php

namespace Espo\Modules\ApiLab\Core\Import;

use Espo\Core\Exceptions\Error;
use Espo\Entities\User;
use Espo\Modules\ApiLab\Core\Json;
use Espo\ORM\EntityManager;

/**
 * Dispatches an import to the right parser and writes the result into records.
 *
 * Every parser produces the same intermediate shape, so persistence is written
 * once. Import can also run in preview mode: the workbench uses that for the
 * "paste a curl command into the URL bar" path, where the parsed request should
 * land in the builder rather than in the database.
 */
class ImportManager
{
    public const TYPE_LIST = ['curl', 'postman', 'openapi', 'har', 'apiLab'];

    /** Mirrors the method enum in entityDefs/ApiLabRequest.json. */
    private const METHOD_LIST = [
        'GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD', 'OPTIONS', 'TRACE',
        'PURGE', 'LINK', 'UNLINK', 'COPY', 'MOVE', 'LOCK', 'UNLOCK', 'MKCOL',
        'PROPFIND', 'PROPPATCH', 'REPORT', 'SEARCH',
    ];

    public function __construct(
        private EntityManager $entityManager,
        private CurlImporter $curlImporter,
        private PostmanImporter $postmanImporter,
        private OpenApiImporter $openApiImporter,
        private HarImporter $harImporter,
        private User $user
    ) {}

    /**
     * @param mixed $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function import(string $type, $payload, array $options = []): array
    {
        $parsed = $this->parse($type, $payload, $options);

        if (!empty($options['preview'])) {
            return $parsed + ['preview' => true];
        }

        return $this->persist($parsed, $options);
    }

    /**
     * @param mixed $payload
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function parse(string $type, $payload, array $options = []): array
    {
        switch ($type) {
            case 'curl':
                $request = $this->curlImporter->parse((string) $payload);

                return [
                    'collection' => [
                        'name' => 'Imported requests',
                        'description' => '',
                        'baseUrl' => '',
                        'headers' => [],
                        'params' => [],
                        'variables' => [],
                        'authType' => 'none',
                        'auth' => [],
                    ],
                    'requests' => [$request],
                ];

            case 'postman':
                return $this->postmanImporter->parse($this->toArray($payload));

            case 'openapi':
                return $this->openApiImporter->parse($this->toArray($payload));

            case 'har':
                return $this->harImporter->parse($this->toArray($payload), $options);

            case 'apiLab':
                return $this->parseNative($this->toArray($payload));
        }

        throw new Error('API Lab: unknown import type "' . $type . '".');
    }

    /**
     * Round-trips the lab's own export format.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function parseNative(array $data): array
    {
        if (!isset($data['requests']) || !is_array($data['requests'])) {
            throw new Error('API Lab: this export contains no "requests" list.');
        }

        return [
            'collection' => (array) ($data['collection'] ?? ['name' => 'Imported collection']),
            'requests' => array_values(array_filter($data['requests'], 'is_array')),
        ];
    }

    /**
     * Accepts a decoded structure, a JSON string or a YAML string.
     *
     * @param mixed $payload
     * @return array<string, mixed>
     */
    private function toArray($payload): array
    {
        if (is_array($payload)) {
            return $payload;
        }

        if (is_object($payload)) {
            return (array) Json::decode($payload);
        }

        $text = trim((string) $payload);

        if ($text === '') {
            throw new Error('API Lab: nothing to import.');
        }

        $decoded = Json::decode($text);

        if (is_array($decoded)) {
            return $decoded;
        }

        $yaml = $this->parseYaml($text);

        if (is_array($yaml)) {
            return $yaml;
        }

        throw new Error(
            'API Lab: the document could not be parsed. JSON always works; YAML needs either ' .
            'the PHP yaml extension or the Symfony YAML component.'
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseYaml(string $text): ?array
    {
        if (class_exists('\Symfony\Component\Yaml\Yaml')) {
            try {
                $result = \Symfony\Component\Yaml\Yaml::parse($text);

                return is_array($result) ? $result : null;
            }
            catch (\Throwable $e) {
                return null;
            }
        }

        if (function_exists('yaml_parse')) {
            $result = @yaml_parse($text);

            return is_array($result) ? $result : null;
        }

        return null;
    }

    /**
     * @param array<string, mixed> $parsed
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    private function persist(array $parsed, array $options): array
    {
        $collectionData = (array) ($parsed['collection'] ?? []);
        $collectionId = $options['collectionId'] ?? null;

        if ($collectionId) {
            $collection = $this->entityManager->getEntityById('ApiLabCollection', (string) $collectionId);

            if (!$collection) {
                throw new Error('API Lab: the target collection no longer exists.');
            }
        }
        else {
            $collection = $this->entityManager->getRDBRepository('ApiLabCollection')->getNew();

            $collection->set([
                'name' => $this->clip((string) ($options['collectionName'] ?? '') ?:
                    (string) ($collectionData['name'] ?? 'Imported collection'), 200),
                'description' => (string) ($collectionData['description'] ?? ''),
                'baseUrl' => $this->clip((string) ($collectionData['baseUrl'] ?? ''), 500),
                'headers' => Json::pretty($collectionData['headers'] ?? []),
                'params' => Json::pretty($collectionData['params'] ?? []),
                'variables' => Json::pretty($collectionData['variables'] ?? []),
                'authType' => (string) ($collectionData['authType'] ?? 'none'),
                'auth' => Json::pretty($collectionData['auth'] ?? []),
                'settings' => Json::pretty($collectionData['settings'] ?? []),
                'createdById' => $this->user->getId(),
            ]);

            $this->entityManager->saveEntity($collection, ['skipAll' => true]);
        }

        $order = 0;
        $created = [];

        foreach ((array) ($parsed['requests'] ?? []) as $requestData) {
            if (!is_array($requestData)) {
                continue;
            }

            $request = $this->entityManager->getRDBRepository('ApiLabRequest')->getNew();

            $method = strtoupper((string) ($requestData['method'] ?? 'GET'));

            // Anything outside the enum is kept verbatim in customMethod, so an
            // exotic verb survives the import instead of being flattened to GET.
            $isKnown = in_array($method, self::METHOD_LIST, true);

            $request->set([
                'name' => $this->clip((string) ($requestData['name'] ?? 'Imported request'), 200),
                'description' => (string) ($requestData['description'] ?? ''),
                'apiCollectionId' => $collection->getId(),
                'order' => $order++,
                'protocol' => (string) ($requestData['protocol'] ?? 'http'),
                'method' => $isKnown ? $method : 'CUSTOM',
                'customMethod' => $isKnown ? '' : $this->clip($method, 32),
                'url' => $this->clip((string) ($requestData['url'] ?? ''), 1000),
                'engine' => (string) ($options['engine'] ?? 'php'),
                'params' => Json::pretty($requestData['params'] ?? []),
                'headers' => Json::pretty($requestData['headers'] ?? []),
                'bodyType' => (string) ($requestData['bodyType'] ?? 'none'),
                'body' => (string) ($requestData['body'] ?? ''),
                'formFields' => Json::pretty($requestData['formFields'] ?? []),
                'websocket' => Json::pretty($requestData['websocket'] ?? []),
                'graphqlQuery' => (string) ($requestData['graphqlQuery'] ?? ''),
                'graphqlVariables' => (string) ($requestData['graphqlVariables'] ?? ''),
                'graphqlOperationName' => (string) ($requestData['graphqlOperationName'] ?? ''),
                'authType' => (string) ($requestData['authType'] ?? 'inherit'),
                'auth' => Json::pretty($requestData['auth'] ?? []),
                'settings' => Json::pretty($requestData['settings'] ?? []),
                'assertions' => Json::pretty($requestData['assertions'] ?? []),
                'extractors' => Json::pretty($requestData['extractors'] ?? []),
                'variables' => Json::pretty($requestData['variables'] ?? []),
                'tags' => array_values(array_filter(array_map('strval', (array) ($requestData['tags'] ?? [])))),
                'createdById' => $this->user->getId(),
            ]);

            $this->entityManager->saveEntity($request, ['skipAll' => true]);

            $created[] = [
                'id' => $request->getId(),
                'name' => $request->get('name'),
                'method' => $request->get('method'),
                'url' => $request->get('url'),
            ];
        }

        return [
            'collectionId' => $collection->getId(),
            'collectionName' => $collection->get('name'),
            'created' => $created,
            'count' => count($created),
        ];
    }

    private function clip(string $value, int $limit): string
    {
        return mb_strlen($value) > $limit ? mb_substr($value, 0, $limit - 1) . '…' : $value;
    }
}
