<?php

namespace Espo\Modules\ApiLab\Core\Import;

use Espo\Core\Exceptions\Error;

/**
 * Reads a Postman collection (schema v2.0 and v2.1) into collections,
 * requests, variables and auth.
 *
 * Folders are flattened into the request name ("Folder / Sub / Name") rather
 * than modelled as a tree, because the workbench groups by collection and a
 * name that carries its path stays searchable.
 */
class PostmanImporter
{
    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function parse(array $data): array
    {
        if (!isset($data['item']) || !is_array($data['item'])) {
            throw new Error('API Lab: this does not look like a Postman collection (no "item" list).');
        }

        $info = (array) ($data['info'] ?? []);

        $collection = [
            'name' => (string) ($info['name'] ?? 'Imported collection'),
            'description' => $this->describe($info['description'] ?? ''),
            'baseUrl' => '',
            'headers' => [],
            'params' => [],
            'variables' => $this->parseVariables((array) ($data['variable'] ?? [])),
            'authType' => 'none',
            'auth' => [],
        ];

        if (isset($data['auth']) && is_array($data['auth'])) {
            [$collection['authType'], $collection['auth']] = $this->parseAuth($data['auth']);
        }

        $requests = [];

        $this->walk((array) $data['item'], '', $requests);

        return ['collection' => $collection, 'requests' => $requests];
    }

    /**
     * @param array<int, mixed> $items
     * @param array<int, array<string, mixed>> $requests
     */
    private function walk(array $items, string $prefix, array &$requests): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $name = (string) ($item['name'] ?? 'Untitled');

            if (isset($item['item']) && is_array($item['item'])) {
                $this->walk($item['item'], $prefix === '' ? $name : $prefix . ' / ' . $name, $requests);

                continue;
            }

            if (!isset($item['request'])) {
                continue;
            }

            $request = $this->parseRequest(
                is_array($item['request']) ? $item['request'] : ['url' => (string) $item['request']]
            );

            $request['name'] = $prefix === '' ? $name : $prefix . ' / ' . $name;
            $request['description'] = $request['description'] ?: $this->describe($item['description'] ?? '');

            $requests[] = $request;
        }
    }

    /**
     * @param array<string, mixed> $source
     * @return array<string, mixed>
     */
    private function parseRequest(array $source): array
    {
        $request = [
            'name' => '',
            'method' => strtoupper((string) ($source['method'] ?? 'GET')),
            'url' => '',
            'headers' => [],
            'params' => [],
            'bodyType' => 'none',
            'body' => '',
            'formFields' => [],
            'graphqlQuery' => '',
            'graphqlVariables' => '',
            'authType' => 'inherit',
            'auth' => [],
            'settings' => [],
            'description' => $this->describe($source['description'] ?? ''),
        ];

        [$request['url'], $request['params']] = $this->parseUrl($source['url'] ?? '');

        foreach ((array) ($source['header'] ?? []) as $header) {
            if (!is_array($header)) {
                continue;
            }

            $request['headers'][] = [
                'key' => (string) ($header['key'] ?? ''),
                'value' => (string) ($header['value'] ?? ''),
                'enabled' => empty($header['disabled']),
                'description' => $this->describe($header['description'] ?? ''),
            ];
        }

        if (isset($source['auth']) && is_array($source['auth'])) {
            [$request['authType'], $request['auth']] = $this->parseAuth($source['auth']);
        }

        $this->parseBody((array) ($source['body'] ?? []), $request);

        return $request;
    }

    /**
     * @param mixed $url
     * @return array{0: string, 1: array<int, array<string, mixed>>}
     */
    private function parseUrl($url): array
    {
        $params = [];

        if (is_string($url)) {
            return [$this->stripQuery($url, $params), $params];
        }

        if (!is_array($url)) {
            return ['', $params];
        }

        foreach ((array) ($url['query'] ?? []) as $query) {
            if (!is_array($query)) {
                continue;
            }

            $params[] = [
                'key' => (string) ($query['key'] ?? ''),
                'value' => (string) ($query['value'] ?? ''),
                'enabled' => empty($query['disabled']),
                'description' => $this->describe($query['description'] ?? ''),
            ];
        }

        $raw = (string) ($url['raw'] ?? '');

        if ($raw !== '') {
            $ignored = [];

            return [$this->stripQuery($raw, $ignored), $params];
        }

        $host = $url['host'] ?? [];
        $path = $url['path'] ?? [];

        $hostText = is_array($host) ? implode('.', array_map('strval', $host)) : (string) $host;
        $pathText = is_array($path) ? implode('/', array_map('strval', $path)) : (string) $path;

        $protocol = (string) ($url['protocol'] ?? 'https');
        $port = isset($url['port']) ? ':' . $url['port'] : '';

        return [$protocol . '://' . $hostText . $port . '/' . ltrim($pathText, '/'), $params];
    }

    /**
     * @param array<int, array<string, mixed>> $params
     */
    private function stripQuery(string $url, array &$params): string
    {
        $position = strpos($url, '?');

        if ($position === false) {
            return $url;
        }

        foreach (explode('&', substr($url, $position + 1)) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');

            $params[] = ['key' => $key, 'value' => $value, 'enabled' => true];
        }

        return substr($url, 0, $position);
    }

    /**
     * @param array<string, mixed> $body
     * @param array<string, mixed> $request
     */
    private function parseBody(array $body, array &$request): void
    {
        $mode = (string) ($body['mode'] ?? '');

        switch ($mode) {
            case 'raw':
                $request['body'] = (string) ($body['raw'] ?? '');

                $language = (string) (
                    $body['options']['raw']['language'] ?? ''
                );

                $request['bodyType'] = match ($language) {
                    'json' => 'json',
                    'xml' => 'xml',
                    'html' => 'html',
                    'javascript' => 'javascript',
                    'text' => 'text',
                    default => $this->guessRawType($request['body']),
                };

                break;

            case 'urlencoded':
                $request['bodyType'] = 'formUrlEncoded';

                foreach ((array) ($body['urlencoded'] ?? []) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    $request['formFields'][] = [
                        'key' => (string) ($row['key'] ?? ''),
                        'value' => (string) ($row['value'] ?? ''),
                        'type' => 'text',
                        'enabled' => empty($row['disabled']),
                    ];
                }

                break;

            case 'formdata':
                $request['bodyType'] = 'multipartFormData';

                foreach ((array) ($body['formdata'] ?? []) as $row) {
                    if (!is_array($row)) {
                        continue;
                    }

                    $isFile = (string) ($row['type'] ?? 'text') === 'file';

                    $request['formFields'][] = [
                        'key' => (string) ($row['key'] ?? ''),
                        'value' => $isFile ? '' : (string) ($row['value'] ?? ''),
                        'type' => $isFile ? 'file' : 'text',
                        'fileName' => $isFile ? (string) ($row['src'] ?? '') : '',
                        'contentType' => (string) ($row['contentType'] ?? ''),
                        'enabled' => empty($row['disabled']),
                    ];
                }

                break;

            case 'graphql':
                $request['bodyType'] = 'graphql';
                $request['graphqlQuery'] = (string) ($body['graphql']['query'] ?? '');

                $variables = $body['graphql']['variables'] ?? '';

                $request['graphqlVariables'] = is_string($variables)
                    ? $variables
                    : (string) json_encode($variables, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

                break;

            case 'file':
                $request['bodyType'] = 'binary';

                break;
        }
    }

    private function guessRawType(string $body): string
    {
        $trimmed = ltrim($body);

        if ($trimmed !== '' && ($trimmed[0] === '{' || $trimmed[0] === '[')) {
            return 'json';
        }

        if (str_starts_with($trimmed, '<')) {
            return 'xml';
        }

        return 'text';
    }

    /**
     * @param array<string, mixed> $auth
     * @return array{0: string, 1: array<string, mixed>}
     */
    private function parseAuth(array $auth): array
    {
        $type = (string) ($auth['type'] ?? 'noauth');

        $values = $this->authValues($auth[$type] ?? []);

        return match ($type) {
            'basic' => ['basic', [
                'username' => (string) ($values['username'] ?? ''),
                'password' => (string) ($values['password'] ?? ''),
            ]],
            'bearer' => ['bearer', ['token' => (string) ($values['token'] ?? ''), 'prefix' => 'Bearer']],
            'apikey' => ['apiKey', [
                'key' => (string) ($values['key'] ?? 'X-Api-Key'),
                'value' => (string) ($values['value'] ?? ''),
                'in' => (string) ($values['in'] ?? 'header'),
            ]],
            'oauth2' => ['oauth2', [
                'accessToken' => (string) ($values['accessToken'] ?? ''),
                'prefix' => (string) ($values['headerPrefix'] ?? 'Bearer'),
                'grantType' => 'client_credentials',
                'tokenUrl' => (string) ($values['accessTokenUrl'] ?? ''),
                'authUrl' => (string) ($values['authUrl'] ?? ''),
                'clientId' => (string) ($values['clientId'] ?? ''),
                'clientSecret' => (string) ($values['clientSecret'] ?? ''),
                'scope' => (string) ($values['scope'] ?? ''),
                'redirectUri' => (string) ($values['redirect_uri'] ?? ''),
            ]],
            'oauth1' => ['oauth1', [
                'consumerKey' => (string) ($values['consumerKey'] ?? ''),
                'consumerSecret' => (string) ($values['consumerSecret'] ?? ''),
                'token' => (string) ($values['token'] ?? ''),
                'tokenSecret' => (string) ($values['tokenSecret'] ?? ''),
                'signatureMethod' => (string) ($values['signatureMethod'] ?? 'HMAC-SHA1'),
                'realm' => (string) ($values['realm'] ?? ''),
                'addTo' => ($values['addParamsToHeader'] ?? true) ? 'header' : 'query',
            ]],
            'awsv4' => ['awsSigV4', [
                'accessKey' => (string) ($values['accessKey'] ?? ''),
                'secretKey' => (string) ($values['secretKey'] ?? ''),
                'sessionToken' => (string) ($values['sessionToken'] ?? ''),
                'region' => (string) ($values['region'] ?? 'us-east-1'),
                'service' => (string) ($values['service'] ?? 'execute-api'),
            ]],
            'digest' => ['digest', [
                'username' => (string) ($values['username'] ?? ''),
                'password' => (string) ($values['password'] ?? ''),
            ]],
            'ntlm' => ['ntlm', [
                'username' => (string) ($values['username'] ?? ''),
                'password' => (string) ($values['password'] ?? ''),
                'domain' => (string) ($values['domain'] ?? ''),
            ]],
            'noauth' => ['none', []],
            default => ['none', []],
        };
    }

    /**
     * Postman writes auth parameters as a list of {key, value} rows in v2.1 and
     * as a plain object in v2.0.
     *
     * @param mixed $source
     * @return array<string, mixed>
     */
    private function authValues($source): array
    {
        if (!is_array($source)) {
            return [];
        }

        if ($source && array_is_list($source)) {
            $result = [];

            foreach ($source as $row) {
                if (is_array($row) && isset($row['key'])) {
                    $result[(string) $row['key']] = $row['value'] ?? '';
                }
            }

            return $result;
        }

        return $source;
    }

    /**
     * @param array<int, mixed> $variables
     * @return array<int, array<string, mixed>>
     */
    private function parseVariables(array $variables): array
    {
        $result = [];

        foreach ($variables as $variable) {
            if (!is_array($variable) || !isset($variable['key'])) {
                continue;
            }

            $result[] = [
                'key' => (string) $variable['key'],
                'value' => is_scalar($variable['value'] ?? '') ? (string) ($variable['value'] ?? '') : '',
                'enabled' => empty($variable['disabled']),
                'secret' => (string) ($variable['type'] ?? '') === 'secret',
                'description' => $this->describe($variable['description'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * A description is either a string or {content, type}.
     *
     * @param mixed $value
     */
    private function describe($value): string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_array($value)) {
            return (string) ($value['content'] ?? '');
        }

        return '';
    }
}
