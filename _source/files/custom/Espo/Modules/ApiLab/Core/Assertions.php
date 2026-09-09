<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * The declarative test layer.
 *
 * Assertions are data, not code. That is what lets the same test run in the
 * browser engine, in the PHP engine and in the scheduled monitor without three
 * different sandboxes - and it keeps a saved request from becoming a way to
 * execute arbitrary code on the server.
 */
class Assertions
{
    public const SOURCE_LIST = [
        'status', 'statusText', 'responseTime', 'responseSize', 'header',
        'contentType', 'body', 'jsonPath', 'cookie', 'redirectCount', 'error',
    ];

    public const OPERATOR_LIST = [
        'equals', 'notEquals', 'contains', 'notContains', 'startsWith', 'endsWith',
        'matches', 'notMatches', 'exists', 'notExists', 'greaterThan', 'lessThan',
        'greaterOrEqual', 'lessOrEqual', 'between', 'inList', 'notInList',
        'isEmpty', 'isNotEmpty', 'isJson', 'isXml', 'isNull', 'isTrue', 'isFalse',
        'hasKeys', 'lengthEquals', 'countEquals', 'isArray', 'isObject', 'isNumber',
    ];

    /**
     * @param array<int, array<string, mixed>> $assertionList
     * @param array<string, mixed> $response
     * @return array{
     *     passed: int,
     *     failed: int,
     *     list: array<int, array{name: string, ok: bool, message: string, actual: string}>
     * }
     */
    public function run(array $assertionList, array $response): array
    {
        $result = ['passed' => 0, 'failed' => 0, 'list' => []];

        $decodedBody = null;
        $bodyDecoded = false;

        foreach ($assertionList as $assertion) {
            if (!is_array($assertion)) {
                continue;
            }

            if (array_key_exists('enabled', $assertion) && !$assertion['enabled']) {
                continue;
            }

            $source = (string) ($assertion['source'] ?? 'status');
            $operator = (string) ($assertion['operator'] ?? 'equals');
            $property = (string) ($assertion['property'] ?? '');
            $expected = $assertion['value'] ?? '';

            if ($source === 'jsonPath' && !$bodyDecoded) {
                $decodedBody = json_decode((string) ($response['body'] ?? ''), true);
                $bodyDecoded = true;
            }

            [$actual, $present] = $this->readValue($source, $property, $response, $decodedBody);

            $ok = $this->compare($actual, $present, $operator, $expected);

            $name = trim((string) ($assertion['name'] ?? ''));

            if ($name === '') {
                $name = $this->describe($source, $property, $operator, $expected);
            }

            $result['list'][] = [
                'name' => $name,
                'ok' => $ok,
                'message' => $ok
                    ? 'Passed'
                    : 'Expected ' . $this->describeOperator($operator, $expected) .
                        ', got ' . $this->stringify($present ? $actual : null, 200),
                'actual' => $this->stringify($present ? $actual : null, 400),
            ];

            $result[$ok ? 'passed' : 'failed']++;
        }

        return $result;
    }

    /**
     * @param array<string, mixed> $response
     * @param mixed $decodedBody
     * @return array{0: mixed, 1: bool} the value and whether it was present
     */
    private function readValue(string $source, string $property, array $response, $decodedBody): array
    {
        switch ($source) {
            case 'status':
                return [(int) ($response['statusCode'] ?? 0), true];

            case 'statusText':
                return [(string) ($response['statusText'] ?? ''), true];

            case 'responseTime':
                return [(int) ($response['durationMs'] ?? 0), true];

            case 'responseSize':
                return [(int) ($response['size'] ?? 0), true];

            case 'contentType':
                return [(string) ($response['contentType'] ?? ''), true];

            case 'redirectCount':
                return [count((array) ($response['redirects'] ?? [])), true];

            case 'error':
                $error = $response['error'] ?? null;

                return [$error, $error !== null && $error !== ''];

            case 'body':
                return [(string) ($response['body'] ?? ''), true];

            case 'header':
                foreach ((array) ($response['headers'] ?? []) as $header) {
                    if (strtolower((string) ($header['key'] ?? '')) === strtolower($property)) {
                        return [(string) ($header['value'] ?? ''), true];
                    }
                }

                return [null, false];

            case 'cookie':
                foreach ((array) ($response['cookies'] ?? []) as $cookie) {
                    if ((string) ($cookie['name'] ?? '') === $property) {
                        return [(string) ($cookie['value'] ?? ''), true];
                    }
                }

                return [null, false];

            case 'jsonPath':
                if ($decodedBody === null) {
                    return [null, false];
                }

                $matches = JsonPath::query($decodedBody, $property);

                if (!$matches) {
                    return [null, false];
                }

                return [$matches[0], true];
        }

        return [null, false];
    }

    /**
     * @param mixed $actual
     * @param mixed $expected
     */
    private function compare($actual, bool $present, string $operator, $expected): bool
    {
        switch ($operator) {
            case 'exists':
                return $present;

            case 'notExists':
                return !$present;

            case 'isNull':
                return $present && $actual === null;

            case 'isEmpty':
                return !$present || $actual === '' || $actual === [] || $actual === null;

            case 'isNotEmpty':
                return $present && $actual !== '' && $actual !== [] && $actual !== null;

            case 'isTrue':
                return $actual === true || $actual === 'true' || $actual === 1 || $actual === '1';

            case 'isFalse':
                return $actual === false || $actual === 'false' || $actual === 0 || $actual === '0';

            case 'isArray':
                return is_array($actual) && (!$actual || array_is_list($actual));

            case 'isObject':
                return is_array($actual) && $actual && !array_is_list($actual);

            case 'isNumber':
                return is_int($actual) || is_float($actual) ||
                    (is_string($actual) && is_numeric($actual));

            case 'isJson':
                return is_array($actual) ||
                    (is_string($actual) && json_decode($actual) !== null && json_last_error() === JSON_ERROR_NONE);

            case 'isXml':
                if (!is_string($actual) || trim($actual) === '') {
                    return false;
                }

                $previous = libxml_use_internal_errors(true);
                $parsed = simplexml_load_string($actual);
                libxml_clear_errors();
                libxml_use_internal_errors($previous);

                return $parsed !== false;
        }

        if (!$present) {
            return false;
        }

        $expectedString = is_scalar($expected) ? (string) $expected : json_encode($expected);
        $actualString = $this->stringify($actual, 0);

        switch ($operator) {
            case 'equals':
                if (is_numeric($actualString) && is_numeric($expectedString)) {
                    return (float) $actualString === (float) $expectedString;
                }

                return $actualString === $expectedString;

            case 'notEquals':
                if (is_numeric($actualString) && is_numeric($expectedString)) {
                    return (float) $actualString !== (float) $expectedString;
                }

                return $actualString !== $expectedString;

            case 'contains':
                return $expectedString !== '' && str_contains($actualString, $expectedString);

            case 'notContains':
                return $expectedString === '' || !str_contains($actualString, $expectedString);

            case 'startsWith':
                return str_starts_with($actualString, $expectedString);

            case 'endsWith':
                return str_ends_with($actualString, $expectedString);

            case 'matches':
            case 'notMatches':
                $pattern = $this->toPattern($expectedString);
                $matched = $pattern !== null && preg_match($pattern, $actualString) === 1;

                return $operator === 'matches' ? $matched : !$matched;

            case 'greaterThan':
                return (float) $actualString > (float) $expectedString;

            case 'lessThan':
                return (float) $actualString < (float) $expectedString;

            case 'greaterOrEqual':
                return (float) $actualString >= (float) $expectedString;

            case 'lessOrEqual':
                return (float) $actualString <= (float) $expectedString;

            case 'between':
                $bounds = array_map('trim', explode(',', $expectedString));

                if (count($bounds) !== 2) {
                    return false;
                }

                return (float) $actualString >= (float) $bounds[0] &&
                    (float) $actualString <= (float) $bounds[1];

            case 'inList':
            case 'notInList':
                $list = array_map('trim', explode(',', $expectedString));
                $inList = in_array(trim($actualString), $list, true);

                return $operator === 'inList' ? $inList : !$inList;

            case 'lengthEquals':
                return strlen($actualString) === (int) $expectedString;

            case 'countEquals':
                return is_array($actual) && count($actual) === (int) $expectedString;

            case 'hasKeys':
                if (!is_array($actual)) {
                    return false;
                }

                foreach (array_map('trim', explode(',', $expectedString)) as $key) {
                    if ($key !== '' && !array_key_exists($key, $actual)) {
                        return false;
                    }
                }

                return true;
        }

        return false;
    }

    /**
     * Accepts both /pattern/flags and a bare pattern.
     */
    private function toPattern(string $expression): ?string
    {
        if ($expression === '') {
            return null;
        }

        if (strlen($expression) > 2 && $expression[0] === '/' &&
            ($lastSlash = strrpos($expression, '/')) > 0) {

            $body = substr($expression, 1, $lastSlash - 1);
            $flags = preg_replace('/[^imsuxU]/', '', substr($expression, $lastSlash + 1));

            return '~' . str_replace('~', '\~', $body) . '~' . $flags;
        }

        return '~' . str_replace('~', '\~', $expression) . '~';
    }

    /**
     * @param mixed $value
     */
    private function stringify($value, int $limit): string
    {
        if ($value === null) {
            return '(absent)';
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            $text = (string) $value;
        }
        else {
            $text = (string) json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        if ($limit > 0 && strlen($text) > $limit) {
            return substr($text, 0, $limit) . '...';
        }

        return $text;
    }

    /**
     * @param mixed $expected
     */
    private function describe(string $source, string $property, string $operator, $expected): string
    {
        $subject = $property !== '' ? $source . ' ' . $property : $source;

        return $subject . ' ' . $this->describeOperator($operator, $expected);
    }

    /**
     * @param mixed $expected
     */
    private function describeOperator(string $operator, $expected): string
    {
        $noArgument = [
            'exists', 'notExists', 'isEmpty', 'isNotEmpty', 'isJson', 'isXml',
            'isNull', 'isTrue', 'isFalse', 'isArray', 'isObject', 'isNumber',
        ];

        $words = strtolower(trim((string) preg_replace('/([A-Z])/', ' $1', $operator)));

        if (in_array($operator, $noArgument, true)) {
            return $words;
        }

        return $words . ' ' . $this->stringify($expected, 120);
    }
}
