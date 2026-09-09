<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * The structured parts of a request (headers, params, auth, settings,
 * assertions) are stored as JSON text so that the shape can grow without a
 * schema migration for every new option.
 *
 * Everything read back through here is tolerant: a hand-edited field that no
 * longer parses degrades to an empty list instead of breaking the workbench.
 */
class Json
{
    /**
     * @param mixed $value
     * @return array<int, array<string, mixed>>
     */
    public static function toList($value): array
    {
        $decoded = self::decode($value);

        if (!is_array($decoded)) {
            return [];
        }

        $result = [];

        foreach ($decoded as $item) {
            if (is_array($item)) {
                $result[] = $item;
            }
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return array<string, mixed>
     */
    public static function toMap($value): array
    {
        $decoded = self::decode($value);

        if (!is_array($decoded)) {
            return [];
        }

        // A list of {key, value} rows is accepted as a map too, because the
        // editors emit rows while several APIs expect an object.
        if ($decoded && array_is_list($decoded)) {
            $map = [];

            foreach ($decoded as $item) {
                if (is_array($item) && isset($item['key'])) {
                    $map[(string) $item['key']] = $item['value'] ?? '';
                }
            }

            return $map;
        }

        return $decoded;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public static function decode($value)
    {
        if (is_array($value)) {
            return $value;
        }

        if (is_object($value)) {
            return json_decode((string) json_encode($value), true);
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        $decoded = json_decode($value, true);

        return json_last_error() === JSON_ERROR_NONE ? $decoded : null;
    }

    /**
     * @param mixed $value
     */
    public static function encode($value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    /**
     * @param mixed $value
     */
    public static function pretty($value): string
    {
        return (string) json_encode(
            $value,
            JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT |
            JSON_PARTIAL_OUTPUT_ON_ERROR
        );
    }

    /**
     * Normalises a key/value editor row list, dropping disabled and unnamed rows.
     *
     * @param mixed $value
     * @return array<int, array{key: string, value: string}>
     */
    public static function toPairList($value): array
    {
        $result = [];

        foreach (self::toList($value) as $row) {
            if (array_key_exists('enabled', $row) && !$row['enabled']) {
                continue;
            }

            $key = trim((string) ($row['key'] ?? ''));

            if ($key === '') {
                continue;
            }

            $result[] = [
                'key' => $key,
                'value' => (string) ($row['value'] ?? ''),
            ];
        }

        return $result;
    }
}
