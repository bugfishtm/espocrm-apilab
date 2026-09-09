<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * Pulls values out of a response and back into the variable pool.
 *
 * This is what makes chained testing work without scripting: a login request
 * extracts $.access_token into the environment, and every request after it can
 * write {{access_token}}. The monitor and the collection runner rely on the same
 * mechanism, so a chain that works by hand also works unattended.
 */
class Extractors
{
    public const SOURCE_LIST = ['jsonPath', 'header', 'cookie', 'regex', 'xpath', 'status', 'body'];

    /**
     * @param array<int, array<string, mixed>> $extractorList
     * @param array<string, mixed> $response
     * @return array<int, array{
     *     name: string, value: string, target: string, ok: bool, message: string
     * }>
     */
    public function run(array $extractorList, array $response): array
    {
        $result = [];

        $decodedBody = null;
        $bodyDecoded = false;

        foreach ($extractorList as $extractor) {
            if (!is_array($extractor)) {
                continue;
            }

            if (array_key_exists('enabled', $extractor) && !$extractor['enabled']) {
                continue;
            }

            $name = trim((string) ($extractor['name'] ?? ''));

            if ($name === '') {
                continue;
            }

            $source = (string) ($extractor['source'] ?? 'jsonPath');
            $expression = (string) ($extractor['expression'] ?? '');
            $target = (string) ($extractor['target'] ?? 'runtime');

            if ($source === 'jsonPath' && !$bodyDecoded) {
                $decodedBody = json_decode((string) ($response['body'] ?? ''), true);
                $bodyDecoded = true;
            }

            [$value, $ok, $message] = $this->extract($source, $expression, $response, $decodedBody);

            $result[] = [
                'name' => $name,
                'value' => $ok ? $value : '',
                'target' => $target === 'environment' ? 'environment' : 'runtime',
                'ok' => $ok,
                'message' => $message,
            ];
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $response
     * @param mixed $decodedBody
     * @return array{0: string, 1: bool, 2: string}
     */
    private function extract(string $source, string $expression, array $response, $decodedBody): array
    {
        switch ($source) {
            case 'status':
                return [(string) ($response['statusCode'] ?? 0), true, ''];

            case 'body':
                return [(string) ($response['body'] ?? ''), true, ''];

            case 'header':
                foreach ((array) ($response['headers'] ?? []) as $header) {
                    if (strtolower((string) ($header['key'] ?? '')) === strtolower($expression)) {
                        return [(string) ($header['value'] ?? ''), true, ''];
                    }
                }

                return ['', false, 'Header "' . $expression . '" not in the response.'];

            case 'cookie':
                foreach ((array) ($response['cookies'] ?? []) as $cookie) {
                    if ((string) ($cookie['name'] ?? '') === $expression) {
                        return [(string) ($cookie['value'] ?? ''), true, ''];
                    }
                }

                return ['', false, 'Cookie "' . $expression . '" not in the response.'];

            case 'regex':
                $pattern = '~' . str_replace('~', '\~', $expression) . '~';
                $matched = @preg_match($pattern, (string) ($response['body'] ?? ''), $match);

                if ($matched !== 1) {
                    return ['', false, 'The pattern did not match the body.'];
                }

                return [(string) ($match[1] ?? $match[0]), true, ''];

            case 'xpath':
                return $this->extractXpath($expression, (string) ($response['body'] ?? ''));

            case 'jsonPath':
            default:
                if ($decodedBody === null) {
                    return ['', false, 'The response body is not JSON.'];
                }

                $matches = JsonPath::query($decodedBody, $expression);

                if (!$matches) {
                    return ['', false, 'No match for "' . $expression . '".'];
                }

                return [$this->stringify($matches[0]), true, ''];
        }
    }

    /**
     * @return array{0: string, 1: bool, 2: string}
     */
    private function extractXpath(string $expression, string $body): array
    {
        if (trim($body) === '' || !class_exists(\DOMDocument::class)) {
            return ['', false, 'XPath needs a non-empty XML body and the DOM extension.'];
        }

        $previous = libxml_use_internal_errors(true);

        $document = new \DOMDocument();
        $loaded = $document->loadXML($body, LIBXML_NONET | LIBXML_NOENT);

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (!$loaded) {
            return ['', false, 'The response body is not well-formed XML.'];
        }

        $xpath = new \DOMXPath($document);

        // Register the document namespaces so that "//ns:Tag" works without
        // the user having to declare anything.
        foreach ($xpath->query('//namespace::*') ?: [] as $node) {
            $prefix = $node->localName;

            if ($prefix && $prefix !== 'xml' && $node->nodeValue) {
                @$xpath->registerNamespace($prefix, $node->nodeValue);
            }
        }

        $nodes = @$xpath->query($expression);

        if ($nodes === false) {
            return ['', false, 'The XPath expression is not valid.'];
        }

        if ($nodes->length === 0) {
            return ['', false, 'No node matched the XPath expression.'];
        }

        return [(string) $nodes->item(0)->nodeValue, true, ''];
    }

    /**
     * @param mixed $value
     */
    private function stringify($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
}
