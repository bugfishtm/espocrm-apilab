<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * A small JSONPath reader used by assertions and by variable extractors.
 *
 * Supported: $.a.b, a.b (leading $ optional), ["quoted key"], [0], [*],
 * recursive descent (..name) and array slices ([1:3]). That covers what an API
 * test realistically needs while staying small enough to mirror exactly in the
 * browser engine, so the same expression behaves the same in both.
 */
class JsonPath
{
    /**
     * @param mixed $data
     * @return array<int, mixed> every match, in document order
     */
    public static function query($data, string $path): array
    {
        $path = trim($path);

        if ($path === '' || $path === '$') {
            return [$data];
        }

        $tokenList = self::tokenize($path);
        $current = [$data];

        foreach ($tokenList as $token) {
            $next = [];

            foreach ($current as $item) {
                foreach (self::step($item, $token) as $value) {
                    $next[] = $value;
                }
            }

            $current = $next;

            if (!$current) {
                return [];
            }
        }

        return $current;
    }

    /**
     * The first match, or null when the path does not resolve.
     *
     * @param mixed $data
     * @return mixed
     */
    public static function first($data, string $path)
    {
        $list = self::query($data, $path);

        return $list ? $list[0] : null;
    }

    /**
     * @param mixed $data
     */
    public static function exists($data, string $path): bool
    {
        return self::query($data, $path) !== [];
    }

    /**
     * @return array<int, array{type: string, value: mixed}>
     */
    private static function tokenize(string $path): array
    {
        if (str_starts_with($path, '$')) {
            $path = substr($path, 1);
        }

        $tokenList = [];
        $length = strlen($path);
        $index = 0;
        $buffer = '';
        $recursive = false;

        $flush = function () use (&$buffer, &$tokenList, &$recursive): void {
            if ($buffer === '') {
                return;
            }

            $tokenList[] = [
                'type' => $recursive ? 'descendant' : ($buffer === '*' ? 'wildcard' : 'key'),
                'value' => $buffer,
            ];

            $buffer = '';
            $recursive = false;
        };

        while ($index < $length) {
            $character = $path[$index];

            if ($character === '.') {
                $flush();

                if ($index + 1 < $length && $path[$index + 1] === '.') {
                    $recursive = true;
                    $index += 2;

                    continue;
                }

                $index++;

                continue;
            }

            if ($character === '[') {
                $flush();

                $close = self::findClosingBracket($path, $index);

                if ($close === null) {
                    break;
                }

                $inner = trim(substr($path, $index + 1, $close - $index - 1));
                $tokenList[] = self::bracketToken($inner);

                $index = $close + 1;

                continue;
            }

            $buffer .= $character;
            $index++;
        }

        $flush();

        return $tokenList;
    }

    private static function findClosingBracket(string $path, int $openIndex): ?int
    {
        $length = strlen($path);
        $quote = null;

        for ($i = $openIndex + 1; $i < $length; $i++) {
            $character = $path[$i];

            if ($quote !== null) {
                if ($character === '\\') {
                    $i++;

                    continue;
                }

                if ($character === $quote) {
                    $quote = null;
                }

                continue;
            }

            if ($character === '"' || $character === "'") {
                $quote = $character;

                continue;
            }

            if ($character === ']') {
                return $i;
            }
        }

        return null;
    }

    /**
     * @return array{type: string, value: mixed}
     */
    private static function bracketToken(string $inner): array
    {
        if ($inner === '*') {
            return ['type' => 'wildcard', 'value' => '*'];
        }

        $first = $inner === '' ? '' : $inner[0];

        if ($first === '"' || $first === "'") {
            $unquoted = substr($inner, 1, -1);

            return ['type' => 'key', 'value' => stripslashes($unquoted)];
        }

        if (str_contains($inner, ':')) {
            [$from, $to] = array_pad(explode(':', $inner, 2), 2, '');

            return [
                'type' => 'slice',
                'value' => [
                    $from === '' ? null : (int) $from,
                    $to === '' ? null : (int) $to,
                ],
            ];
        }

        if (preg_match('/^-?\d+$/', $inner)) {
            return ['type' => 'index', 'value' => (int) $inner];
        }

        return ['type' => 'key', 'value' => $inner];
    }

    /**
     * @param mixed $item
     * @param array{type: string, value: mixed} $token
     * @return array<int, mixed>
     */
    private static function step($item, array $token): array
    {
        $type = $token['type'];
        $value = $token['value'];

        if ($type === 'key') {
            $found = self::readKey($item, (string) $value);

            return $found === self::miss() ? [] : [$found];
        }

        if ($type === 'index') {
            $list = self::toList($item);

            if ($list === null) {
                return [];
            }

            $index = (int) $value;

            if ($index < 0) {
                $index += count($list);
            }

            return array_key_exists($index, $list) ? [$list[$index]] : [];
        }

        if ($type === 'slice') {
            $list = self::toList($item);

            if ($list === null) {
                return [];
            }

            [$from, $to] = $value;
            $count = count($list);
            $start = $from === null ? 0 : ($from < 0 ? max(0, $count + $from) : min($from, $count));
            $end = $to === null ? $count : ($to < 0 ? max(0, $count + $to) : min($to, $count));

            return $end > $start ? array_slice($list, $start, $end - $start) : [];
        }

        if ($type === 'wildcard') {
            return self::children($item);
        }

        if ($type === 'descendant') {
            $result = [];

            foreach (self::descendants($item) as $node) {
                $found = self::readKey($node, (string) $value);

                if ($found !== self::miss()) {
                    $result[] = $found;
                }
            }

            return $result;
        }

        return [];
    }

    /**
     * @param mixed $item
     * @return array<int, mixed>
     */
    private static function children($item): array
    {
        if (is_array($item)) {
            return array_values($item);
        }

        if (is_object($item)) {
            return array_values(get_object_vars($item));
        }

        return [];
    }

    /**
     * Every node of the tree, the node itself included.
     *
     * @param mixed $item
     * @return array<int, mixed>
     */
    private static function descendants($item): array
    {
        $result = [$item];

        foreach (self::children($item) as $child) {
            if (is_array($child) || is_object($child)) {
                foreach (self::descendants($child) as $node) {
                    $result[] = $node;
                }
            }
        }

        return $result;
    }

    /**
     * @param mixed $item
     * @return mixed the miss marker when the key is absent
     */
    private static function readKey($item, string $key)
    {
        if (is_array($item)) {
            return array_key_exists($key, $item) ? $item[$key] : self::miss();
        }

        if (is_object($item)) {
            return property_exists($item, $key) ? $item->{$key} : self::miss();
        }

        return self::miss();
    }

    /**
     * @param mixed $item
     * @return array<int, mixed>|null
     */
    private static function toList($item): ?array
    {
        if (is_array($item) && (!$item || array_is_list($item))) {
            return $item;
        }

        return null;
    }

    /**
     * A unique marker object, so that a stored null is distinguishable from a
     * missing key.
     */
    private static function miss(): object
    {
        static $miss;

        return $miss ??= new \stdClass();
    }
}
