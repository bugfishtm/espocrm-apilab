<?php

namespace Espo\Modules\ApiLab\Core\Import;

use Espo\Core\Exceptions\Error;

/**
 * Reads a HAR file - the "Save all as HAR" export of any browser's network
 * panel - into a collection.
 *
 * This is the bulk counterpart to the curl importer: instead of one request
 * copied by hand, a whole captured session arrives at once. Static assets are
 * skipped by default, because a page load is mostly images and fonts and none
 * of that is an API worth keeping.
 */
class HarImporter
{
    private const SKIP_EXTENSION_LIST = [
        'png', 'jpg', 'jpeg', 'gif', 'svg', 'webp', 'ico', 'bmp', 'avif',
        'css', 'woff', 'woff2', 'ttf', 'eot', 'otf', 'map', 'mp4', 'webm',
    ];

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function parse(array $data, array $options = []): array
    {
        $entries = $data['log']['entries'] ?? null;

        if (!is_array($entries)) {
            throw new Error('API Lab: this does not look like a HAR file (no log.entries).');
        }

        $skipStatic = (bool) ($options['skipStatic'] ?? true);
        $onlyXhr = (bool) ($options['onlyXhr'] ?? false);

        $requests = [];
        $seen = [];

        foreach ($entries as $entry) {
            if (!is_array($entry) || !isset($entry['request']) || !is_array($entry['request'])) {
                continue;
            }

            $source = $entry['request'];
            $url = (string) ($source['url'] ?? '');

            if ($url === '') {
                continue;
            }

            if ($skipStatic && $this->isStatic($url)) {
                continue;
            }

            if ($onlyXhr && !$this->isXhr($entry)) {
                continue;
            }

            $method = strtoupper((string) ($source['method'] ?? 'GET'));

            // A page usually fires the same call many times; one copy is enough.
            $fingerprint = $method . ' ' . strtok($url, '?');

            if (isset($seen[$fingerprint])) {
                continue;
            }

            $seen[$fingerprint] = true;

            $requests[] = $this->buildRequest($source, $method, $url, $entry);
        }

        if (!$requests) {
            throw new Error('API Lab: no requests were left after filtering this HAR file.');
        }

        $pageTitle = (string) ($data['log']['pages'][0]['title'] ?? '');

        return [
            'collection' => [
                'name' => 'HAR import' . ($pageTitle !== '' ? ' - ' . $pageTitle : ''),
                'description' => 'Imported from a HAR capture on ' . gmdate('Y-m-d H:i') . ' UTC.',
                'baseUrl' => '',
                'headers' => [],
                'params' => [],
                'variables' => [],
                'authType' => 'none',
                'auth' => [],
            ],
            'requests' => $requests,
        ];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<string, mixed> $entry
     * @return array<string, mixed>
     */
    private function buildRequest(array $source, string $method, string $url, array $entry): array
    {
        $request = [
            'name' => $method . ' ' . (string) (parse_url($url, PHP_URL_PATH) ?: '/'),
            'method' => $method,
            'url' => strtok($url, '?') ?: $url,
            'headers' => [],
            'params' => [],
            'bodyType' => 'none',
            'body' => '',
            'formFields' => [],
            'authType' => 'none',
            'auth' => [],
            'settings' => [],
            'description' => 'Captured ' . (string) ($entry['startedDateTime'] ?? '') .
                ', responded ' . (string) ($entry['response']['status'] ?? '?') . '.',
        ];

        foreach ((array) ($source['headers'] ?? []) as $header) {
            if (!is_array($header)) {
                continue;
            }

            $name = (string) ($header['name'] ?? '');

            // Pseudo-headers and hop-by-hop noise are not worth carrying over.
            if ($name === '' || str_starts_with($name, ':') ||
                in_array(strtolower($name), ['content-length', 'host', 'connection'], true)) {
                continue;
            }

            $request['headers'][] = [
                'key' => $name,
                'value' => (string) ($header['value'] ?? ''),
                'enabled' => true,
            ];
        }

        foreach ((array) ($source['queryString'] ?? []) as $query) {
            if (!is_array($query)) {
                continue;
            }

            $request['params'][] = [
                'key' => (string) ($query['name'] ?? ''),
                'value' => (string) ($query['value'] ?? ''),
                'enabled' => true,
            ];
        }

        $postData = (array) ($source['postData'] ?? []);

        if ($postData) {
            $mimeType = strtolower((string) ($postData['mimeType'] ?? ''));
            $text = (string) ($postData['text'] ?? '');

            if (str_contains($mimeType, 'json')) {
                $request['bodyType'] = 'json';
                $request['body'] = $text;
            }
            elseif (str_contains($mimeType, 'x-www-form-urlencoded')) {
                $request['bodyType'] = 'formUrlEncoded';

                foreach ((array) ($postData['params'] ?? []) as $param) {
                    if (!is_array($param)) {
                        continue;
                    }

                    $request['formFields'][] = [
                        'key' => (string) ($param['name'] ?? ''),
                        'value' => rawurldecode((string) ($param['value'] ?? '')),
                        'type' => 'text',
                        'enabled' => true,
                    ];
                }
            }
            elseif (str_contains($mimeType, 'multipart/form-data')) {
                $request['bodyType'] = 'multipartFormData';

                foreach ((array) ($postData['params'] ?? []) as $param) {
                    if (!is_array($param)) {
                        continue;
                    }

                    $request['formFields'][] = [
                        'key' => (string) ($param['name'] ?? ''),
                        'value' => (string) ($param['value'] ?? ''),
                        'type' => isset($param['fileName']) ? 'file' : 'text',
                        'fileName' => (string) ($param['fileName'] ?? ''),
                        'enabled' => true,
                    ];
                }
            }
            elseif ($text !== '') {
                $request['bodyType'] = str_contains($mimeType, 'xml') ? 'xml' : 'text';
                $request['body'] = $text;
            }
        }

        return $request;
    }

    private function isStatic(string $url): bool
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '');
        $extension = strtolower((string) pathinfo($path, PATHINFO_EXTENSION));

        return $extension !== '' && in_array($extension, self::SKIP_EXTENSION_LIST, true);
    }

    /**
     * @param array<string, mixed> $entry
     */
    private function isXhr(array $entry): bool
    {
        $type = strtolower((string) ($entry['_resourceType'] ?? ''));

        if ($type !== '') {
            return in_array($type, ['xhr', 'fetch'], true);
        }

        $mimeType = strtolower((string) ($entry['response']['content']['mimeType'] ?? ''));

        return str_contains($mimeType, 'json') || str_contains($mimeType, 'xml');
    }
}
