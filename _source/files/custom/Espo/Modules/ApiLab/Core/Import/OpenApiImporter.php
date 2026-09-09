<?php

namespace Espo\Modules\ApiLab\Core\Import;

use Espo\Core\Exceptions\Error;

/**
 * Turns an OpenAPI 3.x or Swagger 2.0 document into a ready-to-send collection.
 *
 * The interesting part is not the path list - it is the bodies. A spec that
 * only yields empty POST requests saves nobody any time, so schemas are walked
 * and a realistic example body is generated from them, following $ref, merging
 * allOf and honouring example, default and enum where the author supplied them.
 *
 * Path templates become lab variables ({petId} -> {{petId}}), so a path
 * parameter is filled in once per environment instead of per request.
 */
class OpenApiImporter
{
    private const METHOD_LIST = [
        'get', 'post', 'put', 'patch', 'delete', 'head', 'options', 'trace',
    ];

    private const MAX_DEPTH = 8;

    /** @var array<string, mixed> */
    private array $document = [];

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function parse(array $data): array
    {
        if (!isset($data['paths']) || !is_array($data['paths'])) {
            throw new Error('API Lab: this does not look like an OpenAPI document (no "paths" object).');
        }

        $this->document = $data;

        $info = (array) ($data['info'] ?? []);

        $collection = [
            'name' => (string) ($info['title'] ?? 'Imported API'),
            'description' => trim(
                (string) ($info['description'] ?? '') .
                (isset($info['version']) ? "\n\nVersion: " . $info['version'] : '')
            ),
            'baseUrl' => $this->resolveBaseUrl($data),
            'headers' => [],
            'params' => [],
            'variables' => [],
            'authType' => 'none',
            'auth' => [],
        ];

        [$collection['authType'], $collection['auth'], $securityNote] = $this->resolveSecurity($data);

        if ($securityNote !== '') {
            $collection['description'] = trim($collection['description'] . "\n\n" . $securityNote);
        }

        $requests = [];
        $pathVariables = [];

        foreach ((array) $data['paths'] as $path => $operations) {
            if (!is_array($operations)) {
                continue;
            }

            $sharedParameters = (array) ($operations['parameters'] ?? []);

            foreach ($operations as $method => $operation) {
                if (!in_array(strtolower((string) $method), self::METHOD_LIST, true) || !is_array($operation)) {
                    continue;
                }

                $requests[] = $this->buildRequest(
                    (string) $path,
                    strtoupper((string) $method),
                    $operation,
                    $sharedParameters,
                    $pathVariables
                );
            }
        }

        foreach ($pathVariables as $name => $example) {
            $collection['variables'][] = [
                'key' => $name,
                'value' => (string) $example,
                'enabled' => true,
                'secret' => false,
                'description' => 'Path parameter from the OpenAPI document.',
            ];
        }

        return ['collection' => $collection, 'requests' => $requests];
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<int, mixed> $sharedParameters
     * @param array<string, string> $pathVariables
     * @return array<string, mixed>
     */
    private function buildRequest(
        string $path,
        string $method,
        array $operation,
        array $sharedParameters,
        array &$pathVariables
    ): array {

        $request = [
            'name' => '',
            'method' => $method,
            'url' => '',
            'headers' => [],
            'params' => [],
            'bodyType' => 'none',
            'body' => '',
            'formFields' => [],
            'authType' => 'inherit',
            'auth' => [],
            'settings' => [],
            'assertions' => [
                ['source' => 'status', 'operator' => 'lessThan', 'value' => '400', 'enabled' => true,
                    'name' => 'Status is not an error'],
            ],
            'description' => trim(
                (string) ($operation['summary'] ?? '') . "\n\n" . (string) ($operation['description'] ?? '')
            ),
            'tags' => array_values(array_filter(array_map('strval', (array) ($operation['tags'] ?? [])))),
        ];

        $parameters = array_merge($sharedParameters, (array) ($operation['parameters'] ?? []));

        foreach ($parameters as $parameter) {
            $parameter = $this->resolveRef($parameter);

            if (!is_array($parameter) || !isset($parameter['name'])) {
                continue;
            }

            $name = (string) $parameter['name'];
            $in = (string) ($parameter['in'] ?? 'query');
            $example = $this->exampleFor($parameter);

            $row = [
                'key' => $name,
                'value' => is_scalar($example) ? (string) $example : '',
                'enabled' => (bool) ($parameter['required'] ?? false),
                'description' => (string) ($parameter['description'] ?? ''),
            ];

            if ($in === 'query') {
                $request['params'][] = $row;
            }
            elseif ($in === 'header') {
                $request['headers'][] = $row;
            }
            elseif ($in === 'path') {
                $pathVariables[$name] = is_scalar($example) ? (string) $example : '';
            }
        }

        $this->applyRequestBody($operation, $request);

        // {petId} is an OpenAPI path template; {{petId}} is a lab variable.
        $request['url'] = preg_replace('/\{([^{}\/]+)\}/', '{{$1}}', $path) ?? $path;

        $request['name'] = trim((string) ($operation['summary'] ?? ''))
            ?: (string) ($operation['operationId'] ?? '')
            ?: $method . ' ' . $path;

        return $request;
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, mixed> $request
     */
    private function applyRequestBody(array $operation, array &$request): void
    {
        $body = $this->resolveRef($operation['requestBody'] ?? null);

        // Swagger 2.0 keeps the body in the parameter list.
        if (!is_array($body)) {
            foreach ((array) ($operation['parameters'] ?? []) as $parameter) {
                $parameter = $this->resolveRef($parameter);

                if (is_array($parameter) && ($parameter['in'] ?? '') === 'body') {
                    $sample = $this->sample($parameter['schema'] ?? null, 0, []);

                    $request['bodyType'] = 'json';
                    $request['body'] = $this->pretty($sample);

                    return;
                }
            }

            return;
        }

        $content = (array) ($body['content'] ?? []);

        foreach ($content as $mediaType => $definition) {
            $definition = is_array($definition) ? $definition : [];
            $mediaType = strtolower((string) $mediaType);

            if (str_contains($mediaType, 'json')) {
                $sample = array_key_exists('example', $definition)
                    ? $definition['example']
                    : $this->sample($definition['schema'] ?? null, 0, []);

                $request['bodyType'] = 'json';
                $request['body'] = $this->pretty($sample);

                return;
            }

            if (str_contains($mediaType, 'x-www-form-urlencoded') ||
                str_contains($mediaType, 'multipart/form-data')) {

                $schema = $this->resolveRef($definition['schema'] ?? null);
                $properties = is_array($schema) ? (array) ($schema['properties'] ?? []) : [];

                $request['bodyType'] = str_contains($mediaType, 'multipart')
                    ? 'multipartFormData'
                    : 'formUrlEncoded';

                foreach ($properties as $name => $property) {
                    $value = $this->sample($property, 0, []);
                    $isFile = is_array($property) && ($property['format'] ?? '') === 'binary';

                    $request['formFields'][] = [
                        'key' => (string) $name,
                        'value' => $isFile ? '' : (is_scalar($value) ? (string) $value : $this->pretty($value)),
                        'type' => $isFile ? 'file' : 'text',
                        'enabled' => true,
                    ];
                }

                return;
            }

            if (str_contains($mediaType, 'xml')) {
                $request['bodyType'] = 'xml';
                $request['body'] = "<!-- Fill in the XML body described by the specification. -->";

                return;
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function resolveBaseUrl(array $data): string
    {
        $servers = (array) ($data['servers'] ?? []);

        if ($servers && is_array($servers[0] ?? null)) {
            $url = (string) ($servers[0]['url'] ?? '');

            // Server variables get default values substituted in.
            foreach ((array) ($servers[0]['variables'] ?? []) as $name => $variable) {
                if (is_array($variable) && isset($variable['default'])) {
                    $url = str_replace('{' . $name . '}', (string) $variable['default'], $url);
                }
            }

            return $url;
        }

        // Swagger 2.0
        $host = (string) ($data['host'] ?? '');

        if ($host !== '') {
            $schemes = (array) ($data['schemes'] ?? ['https']);
            $scheme = (string) ($schemes[0] ?? 'https');

            return $scheme . '://' . $host . (string) ($data['basePath'] ?? '');
        }

        return '';
    }

    /**
     * @param array<string, mixed> $data
     * @return array{0: string, 1: array<string, mixed>, 2: string}
     */
    private function resolveSecurity(array $data): array
    {
        $schemes = (array) (
            $data['components']['securitySchemes'] ?? $data['securityDefinitions'] ?? []
        );

        if (!$schemes) {
            return ['none', [], ''];
        }

        $names = [];

        foreach ($schemes as $name => $scheme) {
            $names[] = (string) $name;

            if (!is_array($scheme)) {
                continue;
            }

            $type = strtolower((string) ($scheme['type'] ?? ''));
            $schemeName = strtolower((string) ($scheme['scheme'] ?? ''));

            if ($type === 'http' && $schemeName === 'basic') {
                return ['basic', ['username' => '{{username}}', 'password' => '{{password}}'], ''];
            }

            if ($type === 'http' && $schemeName === 'bearer') {
                return ['bearer', ['token' => '{{token}}', 'prefix' => 'Bearer'], ''];
            }

            if ($type === 'apikey' || $type === 'apiKey') {
                return ['apiKey', [
                    'key' => (string) ($scheme['name'] ?? 'X-Api-Key'),
                    'value' => '{{apiKey}}',
                    'in' => (string) ($scheme['in'] ?? 'header'),
                ], ''];
            }

            if ($type === 'oauth2') {
                $flows = (array) ($scheme['flows'] ?? []);
                $flow = $flows['clientCredentials'] ?? $flows['authorizationCode'] ?? $flows['password'] ?? [];

                return ['oauth2', [
                    'grantType' => isset($flows['clientCredentials']) ? 'client_credentials' : 'authorization_code',
                    'tokenUrl' => (string) ($flow['tokenUrl'] ?? $scheme['tokenUrl'] ?? ''),
                    'authUrl' => (string) ($flow['authorizationUrl'] ?? $scheme['authorizationUrl'] ?? ''),
                    'clientId' => '{{clientId}}',
                    'clientSecret' => '{{clientSecret}}',
                    'scope' => implode(' ', array_keys((array) ($flow['scopes'] ?? []))),
                    'clientAuth' => 'basic',
                    'usePkce' => isset($flows['authorizationCode']),
                ], ''];
            }
        }

        return ['none', [], 'Security schemes in the document: ' . implode(', ', $names) . '.'];
    }

    /**
     * @param mixed $node
     * @return mixed
     */
    private function resolveRef($node, int $depth = 0)
    {
        if (!is_array($node) || !isset($node['$ref']) || $depth > self::MAX_DEPTH) {
            return $node;
        }

        $ref = (string) $node['$ref'];

        if (!str_starts_with($ref, '#/')) {
            return $node;
        }

        $current = $this->document;

        foreach (explode('/', substr($ref, 2)) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);

            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return $node;
            }

            $current = $current[$segment];
        }

        return $this->resolveRef($current, $depth + 1);
    }

    /**
     * @param mixed $parameter
     * @return mixed
     */
    private function exampleFor($parameter)
    {
        if (!is_array($parameter)) {
            return '';
        }

        if (array_key_exists('example', $parameter)) {
            return $parameter['example'];
        }

        if (isset($parameter['examples']) && is_array($parameter['examples'])) {
            $first = reset($parameter['examples']);

            if (is_array($first) && array_key_exists('value', $first)) {
                return $first['value'];
            }
        }

        return $this->sample($parameter['schema'] ?? $parameter, 0, []);
    }

    /**
     * Builds a plausible value for a schema.
     *
     * @param mixed $schema
     * @param string[] $seen $ref names already expanded on this branch
     * @return mixed
     */
    private function sample($schema, int $depth, array $seen)
    {
        if ($depth > self::MAX_DEPTH) {
            return null;
        }

        if (is_array($schema) && isset($schema['$ref'])) {
            $ref = (string) $schema['$ref'];

            if (in_array($ref, $seen, true)) {
                return null;
            }

            $seen[] = $ref;
            $schema = $this->resolveRef($schema);
        }

        if (!is_array($schema)) {
            return null;
        }

        if (array_key_exists('example', $schema)) {
            return $schema['example'];
        }

        if (array_key_exists('default', $schema)) {
            return $schema['default'];
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && $schema['enum']) {
            return $schema['enum'][0];
        }

        if (isset($schema['allOf']) && is_array($schema['allOf'])) {
            $merged = [];

            foreach ($schema['allOf'] as $part) {
                $value = $this->sample($part, $depth + 1, $seen);

                if (is_array($value)) {
                    $merged = array_merge($merged, $value);
                }
            }

            return $merged;
        }

        foreach (['oneOf', 'anyOf'] as $key) {
            if (isset($schema[$key]) && is_array($schema[$key]) && $schema[$key]) {
                return $this->sample($schema[$key][0], $depth + 1, $seen);
            }
        }

        $type = $schema['type'] ?? (isset($schema['properties']) ? 'object' : 'string');

        if (is_array($type)) {
            $type = (string) ($type[0] ?? 'string');
        }

        switch ($type) {
            case 'object':
                $result = [];

                foreach ((array) ($schema['properties'] ?? []) as $name => $property) {
                    $result[(string) $name] = $this->sample($property, $depth + 1, $seen);
                }

                return $result;

            case 'array':
                return [$this->sample($schema['items'] ?? null, $depth + 1, $seen)];

            case 'integer':
                return (int) ($schema['minimum'] ?? 0);

            case 'number':
                return (float) ($schema['minimum'] ?? 0);

            case 'boolean':
                return true;

            case 'null':
                return null;
        }

        return $this->sampleString($schema);
    }

    /**
     * @param array<string, mixed> $schema
     */
    private function sampleString(array $schema): string
    {
        return match ((string) ($schema['format'] ?? '')) {
            'date' => date('Y-m-d'),
            'date-time' => gmdate('Y-m-d\TH:i:s\Z'),
            'email' => 'user@example.com',
            'uuid' => '00000000-0000-4000-8000-000000000000',
            'uri', 'url' => 'https://example.com',
            'binary', 'byte' => '',
            'password' => '{{password}}',
            'ipv4' => '192.0.2.1',
            'hostname' => 'example.com',
            default => (string) ($schema['title'] ?? 'string'),
        };
    }

    /**
     * @param mixed $value
     */
    private function pretty($value): string
    {
        if ($value === null) {
            return '{}';
        }

        return (string) json_encode(
            $value,
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
        );
    }
}
