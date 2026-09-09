<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * Resolves {{variable}} placeholders inside a request.
 *
 * Three sources are merged, later ones winning: collection variables,
 * environment variables, request variables. On top of that sit the dynamic
 * {{$...}} helpers, which are generated fresh for every send so that a request
 * can carry a nonce, a timestamp or a random identity without being edited.
 *
 * Resolution is iterative, so a variable may reference another variable, but it
 * is capped so that a self-referencing pair cannot spin forever.
 */
class Interpolator
{
    private const MAX_PASSES = 5;

    /** @var array<string, string> */
    private array $values;

    /** @var array<string, string> */
    private array $secretValues = [];

    /**
     * @param array<string, string> $values
     */
    public function __construct(array $values = [], array $secretKeyList = [])
    {
        $this->values = $values;

        foreach ($secretKeyList as $key) {
            if (isset($values[$key]) && $values[$key] !== '') {
                $this->secretValues[$key] = $values[$key];
            }
        }
    }

    /**
     * Builds an interpolator from the raw variable lists of every scope.
     * Each list is the decoded form of a "variables" field:
     * [{"key": "...", "value": "...", "enabled": true, "secret": false}, ...]
     *
     * @param array<int, array<string, mixed>> ...$lists
     */
    public static function fromLists(array ...$lists): self
    {
        $values = [];
        $secretKeys = [];

        foreach ($lists as $list) {
            foreach ($list as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $key = trim((string) ($row['key'] ?? ''));

                if ($key === '') {
                    continue;
                }

                if (array_key_exists('enabled', $row) && !$row['enabled']) {
                    continue;
                }

                $values[$key] = (string) ($row['value'] ?? '');

                if (!empty($row['secret'])) {
                    $secretKeys[] = $key;
                }
                else {
                    $secretKeys = array_values(array_diff($secretKeys, [$key]));
                }
            }
        }

        return new self($values, $secretKeys);
    }

    /** @return array<string, string> */
    public function getValues(): array
    {
        return $this->values;
    }

    /**
     * The resolved values of variables marked secret. The recorder uses this to
     * keep credentials out of the stored conversation.
     *
     * @return array<string, string>
     */
    public function getSecretValues(): array
    {
        return $this->secretValues;
    }

    public function set(string $key, string $value): void
    {
        $this->values[$key] = $value;
    }

    /**
     * Replaces every placeholder in a string. Unknown variables are left as
     * written, which makes a typo visible in the sent request instead of
     * silently turning into an empty string.
     */
    public function render(?string $text): string
    {
        if ($text === null || $text === '') {
            return (string) $text;
        }

        $result = $text;

        for ($pass = 0; $pass < self::MAX_PASSES; $pass++) {
            $replaced = preg_replace_callback(
                '/{{\s*([^{}\s][^{}]*?)\s*}}/',
                fn (array $match) => $this->resolveToken(trim($match[1]), $match[0]),
                $result
            );

            if ($replaced === null || $replaced === $result) {
                return $replaced ?? $result;
            }

            $result = $replaced;
        }

        return $result;
    }

    /**
     * Renders every string inside an arbitrarily nested structure.
     *
     * @param mixed $value
     * @return mixed
     */
    public function renderDeep($value)
    {
        if (is_string($value)) {
            return $this->render($value);
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[is_string($key) ? $this->render($key) : $key] = $this->renderDeep($item);
            }

            return $result;
        }

        return $value;
    }

    private function resolveToken(string $token, string $original): string
    {
        if (str_starts_with($token, '$')) {
            $dynamic = $this->resolveDynamic($token);

            return $dynamic ?? $original;
        }

        if (array_key_exists($token, $this->values)) {
            return $this->values[$token];
        }

        // {{process.env.X}} style is deliberately not supported: the server
        // environment must not leak into a request through a template.

        return $original;
    }

    /**
     * The {{$...}} helper set. Kept deliberately close to the names other API
     * clients use, so pasted collections keep working.
     */
    private function resolveDynamic(string $token): ?string
    {
        $name = substr($token, 1);
        $argument = null;

        if (str_contains($name, ':')) {
            [$name, $argument] = explode(':', $name, 2);
        }

        return match ($name) {
            'guid', 'uuid' => self::uuid4(),
            'timestamp' => (string) time(),
            'timestampMs' => (string) (int) round(microtime(true) * 1000),
            'isoTimestamp' => gmdate('Y-m-d\TH:i:s\Z'),
            'date' => date('Y-m-d'),
            'datetime' => date('Y-m-d H:i:s'),
            'randomInt' => (string) random_int(0, $argument !== null ? (int) $argument : 1000),
            'randomFloat' => (string) (random_int(0, 1000000) / 1000000),
            'randomAlpha' => self::randomString((int) ($argument ?: 12), 'abcdefghijklmnopqrstuvwxyz'),
            'randomHex' => self::randomString((int) ($argument ?: 16), '0123456789abcdef'),
            'randomString' => self::randomString(
                (int) ($argument ?: 16),
                'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789'
            ),
            'randomEmail' => self::randomString(8, 'abcdefghijklmnopqrstuvwxyz') . '@example.com',
            'randomBoolean' => random_int(0, 1) ? 'true' : 'false',
            'nonce' => bin2hex(random_bytes(16)),
            default => null,
        };
    }

    private static function randomString(int $length, string $alphabet): string
    {
        $length = max(1, min(4096, $length));
        $max = strlen($alphabet) - 1;
        $result = '';

        for ($i = 0; $i < $length; $i++) {
            $result .= $alphabet[random_int(0, $max)];
        }

        return $result;
    }

    private static function uuid4(): string
    {
        $data = random_bytes(16);

        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
