<?php

namespace Espo\Modules\ApiLab\Core;

/**
 * Keeps credentials out of stored conversations.
 *
 * The person who pressed Send sees the full request in the response viewer -
 * that is the whole point of the tool. What gets written to the database is a
 * different question: a conversation is a record other users may be able to
 * read, it ends up in backups, and it outlives the token it contains. So every
 * value that came from a variable marked "secret", plus the credential fields of
 * the auth block, is replaced before the exchange is saved.
 */
class Redactor
{
    public const MASK = '**redacted**';

    private const SENSITIVE_HEADER_LIST = [
        'authorization',
        'proxy-authorization',
        'x-api-key',
        'x-hmac-authorization',
        'x-amz-security-token',
        'cookie',
        'set-cookie',
    ];

    /** @var string[] */
    private array $secretList = [];

    private bool $redactHeaders;

    /**
     * @param string[] $secretValueList
     */
    public function __construct(array $secretValueList = [], bool $redactHeaders = true)
    {
        foreach ($secretValueList as $value) {
            $value = (string) $value;

            // Very short values would match everywhere and turn the record into
            // a wall of masks.
            if (strlen($value) >= 4) {
                $this->secretList[] = $value;
            }
        }

        // Longest first, so an overlapping pair does not leave a fragment behind.
        usort($this->secretList, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        $this->redactHeaders = $redactHeaders;
    }

    public function hasSecrets(): bool
    {
        return $this->secretList !== [];
    }

    public function text(?string $value): string
    {
        if ($value === null || $value === '') {
            return (string) $value;
        }

        return str_replace($this->secretList, self::MASK, $value);
    }

    /**
     * @param array<int, array{key: string, value: string}> $headers
     * @return array<int, array{key: string, value: string}>
     */
    public function headers(array $headers): array
    {
        $result = [];

        foreach ($headers as $header) {
            $key = (string) ($header['key'] ?? '');
            $value = (string) ($header['value'] ?? '');

            if ($this->redactHeaders && in_array(strtolower($key), self::SENSITIVE_HEADER_LIST, true)) {
                $value = $this->maskKeepingShape($value);
            }
            else {
                $value = $this->text($value);
            }

            $result[] = ['key' => $key, 'value' => $value];
        }

        return $result;
    }

    /**
     * Masks a credential but keeps its scheme visible, so a stored exchange
     * still shows that it was, say, a bearer token rather than basic auth.
     */
    private function maskKeepingShape(string $value): string
    {
        if ($value === '') {
            return $value;
        }

        if (preg_match('/^(\S+)\s+(.+)$/s', $value, $match)) {
            $scheme = $match[1];

            $knownSchemes = ['bearer', 'basic', 'digest', 'oauth', 'ntlm', 'negotiate', 'aws4-hmac-sha256'];

            if (in_array(strtolower($scheme), $knownSchemes, true)) {
                return $scheme . ' ' . self::MASK;
            }
        }

        return self::MASK;
    }

    /**
     * Masks the credential-bearing members of an auth block while keeping the
     * non-secret ones (region, service, algorithm) readable.
     *
     * @param array<string, mixed> $auth
     * @return array<string, mixed>
     */
    public function auth(array $auth): array
    {
        $secretKeyList = [
            'password', 'token', 'secret', 'secretKey', 'clientSecret', 'accessToken',
            'refreshToken', 'consumerSecret', 'tokenSecret', 'apiKey', 'value',
            'sessionToken', 'clientKeyPassword', 'privateKey',
        ];

        $result = [];

        foreach ($auth as $key => $value) {
            if (is_array($value)) {
                $result[$key] = $this->auth($value);

                continue;
            }

            if (in_array($key, $secretKeyList, true) && is_string($value) && $value !== '') {
                $result[$key] = self::MASK;

                continue;
            }

            $result[$key] = is_string($value) ? $this->text($value) : $value;
        }

        return $result;
    }

    /**
     * @param mixed $value
     * @return mixed
     */
    public function deep($value)
    {
        if (is_string($value)) {
            return $this->text($value);
        }

        if (is_array($value)) {
            $result = [];

            foreach ($value as $key => $item) {
                $result[$key] = $this->deep($item);
            }

            return $result;
        }

        return $value;
    }
}
