<?php

namespace Espo\Modules\ApiLab\Core;

use Espo\Entities\User;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Writes a send into a conversation.
 *
 * A conversation is an ordered thread of exchanges against one request, which
 * is how API work actually looks: send, read, adjust one header, send again.
 * Keeping the thread rather than a flat log means the previous attempt is still
 * next to the current one when you need to compare them - and deleting a
 * conversation disposes of the whole episode, credentials included.
 */
class Recorder
{
    public function __construct(
        private EntityManager $entityManager,
        private Guard $guard,
        private User $user
    ) {}

    /**
     * @param array<string, mixed> $prepared the Preparer result
     * @param array<string, mixed> $response the engine result
     * @param array<string, mixed> $verification assertions and extractions
     * @param array<string, mixed> $options conversationId, conversationName, engine, isMonitorRun
     */
    public function record(array $prepared, array $response, array $verification, array $options = []): Entity
    {
        $meta = (array) ($prepared['meta'] ?? []);
        $request = (array) ($prepared['request'] ?? []);
        $settings = (array) ($request['settings'] ?? []);

        $redactor = new Redactor(
            (array) ($meta['secretValues'] ?? []),
            (bool) ($settings['redactStoredCredentials'] ?? true)
        );

        $conversation = $this->resolveConversation($meta, $options);

        $sequence = (int) ($conversation->get('exchangeCount') ?? 0) + 1;

        $statusCode = (int) ($response['statusCode'] ?? 0);
        $ok = (bool) ($response['ok'] ?? false) && (int) ($verification['failed'] ?? 0) === 0;

        $limit = $this->guard->getMaxStoredBodySize();

        $requestBody = $this->describeRequestBody($request['body'] ?? null);
        [$responseBody, $responseTruncated] = $this->clip(
            (string) ($response['body'] ?? ''),
            $limit
        );

        $exchange = $this->entityManager->getRDBRepository('ApiLabExchange')->getNew();

        $exchange->set([
            'name' => $this->buildName($request, $statusCode, $response),
            'apiConversationId' => $conversation->getId(),
            'apiRequestId' => $meta['requestId'] ?? null,
            'sequence' => $sequence,
            'engine' => (string) ($options['engine'] ?? $meta['engine'] ?? 'php'),
            'protocol' => (string) ($meta['protocol'] ?? 'http'),
            'method' => (string) ($request['method'] ?? ''),
            'url' => $this->clipText($redactor->text((string) ($request['url'] ?? '')), 1000),
            'requestHeaders' => Json::pretty($redactor->headers((array) ($request['headers'] ?? []))),
            'requestBody' => $this->clip($redactor->text($requestBody), $limit)[0],
            'requestSize' => strlen($requestBody),
            'statusCode' => $statusCode,
            'statusText' => $this->clipText((string) ($response['statusText'] ?? ''), 200),
            'ok' => $ok,
            'responseHeaders' => Json::pretty((array) ($response['headers'] ?? [])),
            'responseBody' => $responseBody,
            'responseEncoding' => (string) ($response['bodyEncoding'] ?? 'text'),
            'responseTruncated' => $responseTruncated || (bool) ($response['truncated'] ?? false),
            'responseSize' => (int) ($response['size'] ?? 0),
            'contentType' => $this->clipText((string) ($response['contentType'] ?? ''), 200),
            'durationMs' => (int) ($response['durationMs'] ?? 0),
            'timings' => Json::encode((array) ($response['timings'] ?? [])),
            'redirectChain' => Json::encode((array) ($response['redirects'] ?? [])),
            'cookies' => Json::encode($redactor->deep((array) ($response['cookies'] ?? []))),
            'verboseLog' => $this->clip($redactor->text((string) ($response['verbose'] ?? '')), $limit)[0],
            'errorMessage' => $redactor->text((string) ($response['error'] ?? '')),
            'assertionResult' => Json::encode((array) ($verification['list'] ?? [])),
            'assertionsPassed' => (int) ($verification['passed'] ?? 0),
            'assertionsFailed' => (int) ($verification['failed'] ?? 0),
            'extractedVariables' => Json::encode($this->describeExtractions($verification, $redactor)),
            'curlCommand' => $this->clip($redactor->text((string) ($meta['curl'] ?? '')), 20000)[0],
            'isMonitorRun' => (bool) ($options['isMonitorRun'] ?? false),
            'executedAt' => gmdate('Y-m-d H:i:s'),
            'createdById' => $this->user->getId(),
        ]);

        $this->entityManager->saveEntity($exchange, ['skipAll' => true]);

        $this->updateConversation($conversation, $exchange);
        $this->updateRequest($meta['requestId'] ?? null, $exchange);

        return $exchange;
    }

    /**
     * @param array<string, mixed> $meta
     * @param array<string, mixed> $options
     */
    private function resolveConversation(array $meta, array $options): Entity
    {
        $conversationId = $options['conversationId'] ?? null;

        if ($conversationId) {
            $conversation = $this->entityManager
                ->getEntityById('ApiLabConversation', (string) $conversationId);

            if ($conversation) {
                return $conversation;
            }
        }

        $conversation = $this->entityManager->getRDBRepository('ApiLabConversation')->getNew();

        $name = trim((string) ($options['conversationName'] ?? ''));

        if ($name === '') {
            $name = trim((string) ($meta['requestName'] ?? '')) ?: 'Ad-hoc request';
            $name .= ' - ' . date('Y-m-d H:i');
        }

        $conversation->set([
            'name' => $this->clipText($name, 250),
            'apiRequestId' => $meta['requestId'] ?? null,
            'apiCollectionId' => $meta['collectionId'] ?? null,
            'apiEnvironmentId' => $meta['environmentId'] ?? null,
            'exchangeCount' => 0,
            'createdById' => $this->user->getId(),
        ]);

        $this->entityManager->saveEntity($conversation, ['skipAll' => true]);

        return $conversation;
    }

    private function updateConversation(Entity $conversation, Entity $exchange): void
    {
        $conversation->set([
            'exchangeCount' => (int) $exchange->get('sequence'),
            'lastStatusCode' => (int) $exchange->get('statusCode'),
            'lastOk' => (bool) $exchange->get('ok'),
            'lastDurationMs' => (int) $exchange->get('durationMs'),
            'lastExecutedAt' => $exchange->get('executedAt'),
        ]);

        $this->entityManager->saveEntity($conversation, ['skipAll' => true]);
    }

    private function updateRequest($requestId, Entity $exchange): void
    {
        if (!$requestId) {
            return;
        }

        $request = $this->entityManager->getEntityById('ApiLabRequest', (string) $requestId);

        if (!$request) {
            return;
        }

        $request->set([
            'lastStatusCode' => (int) $exchange->get('statusCode'),
            'lastDurationMs' => (int) $exchange->get('durationMs'),
            'lastExecutedAt' => $exchange->get('executedAt'),
        ]);

        $this->entityManager->saveEntity($request, ['skipAll' => true]);
    }

    /**
     * @param array<string, mixed> $request
     * @param array<string, mixed> $response
     */
    private function buildName(array $request, int $statusCode, array $response): string
    {
        $url = (string) ($request['url'] ?? '');
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: '/');
        $host = (string) (parse_url($url, PHP_URL_HOST) ?: '');

        $outcome = $statusCode > 0
            ? (string) $statusCode
            : (($response['error'] ?? null) ? 'error' : 'no response');

        return $this->clipText(
            trim((string) ($request['method'] ?? '')) . ' ' . $host . $path . ' - ' . $outcome,
            250
        );
    }

    /**
     * A multipart body is a set of parts, not a string; describe it instead of
     * pretending it can be serialised.
     *
     * @param string|array|null $body
     */
    private function describeRequestBody($body): string
    {
        if ($body === null) {
            return '';
        }

        if (is_string($body)) {
            return $body;
        }

        $lines = [];

        foreach ($body as $name => $value) {
            if ($value instanceof \CURLFile) {
                $lines[] = $name . ': [file] ' . $value->getPostFilename();

                continue;
            }

            $lines[] = $name . ': ' . (string) $value;
        }

        return implode("\n", $lines);
    }

    /**
     * @param array<string, mixed> $verification
     * @return array<int, array<string, mixed>>
     */
    private function describeExtractions(array $verification, Redactor $redactor): array
    {
        $result = [];

        foreach ((array) ($verification['extracted'] ?? []) as $item) {
            $result[] = [
                'name' => (string) ($item['name'] ?? ''),
                'value' => $redactor->text($this->clipText((string) ($item['value'] ?? ''), 2000)),
                'target' => (string) ($item['target'] ?? 'runtime'),
                'ok' => (bool) ($item['ok'] ?? false),
                'message' => (string) ($item['message'] ?? ''),
            ];
        }

        return $result;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private function clip(string $value, int $limit): array
    {
        if ($limit <= 0 || strlen($value) <= $limit) {
            return [$value, false];
        }

        return [
            substr($value, 0, $limit) . "\n\n... [stored copy truncated at " . $limit . " bytes]",
            true,
        ];
    }

    private function clipText(string $value, int $limit): string
    {
        return strlen($value) > $limit ? substr($value, 0, $limit - 3) . '...' : $value;
    }

    /**
     * Drops exchanges older than the retention window. Called by the scheduled
     * job so that a busy lab does not grow without bound.
     */
    public function applyRetention(): int
    {
        $days = $this->guard->getExchangeRetentionDays();

        if ($days <= 0) {
            return 0;
        }

        $threshold = (new \DateTime('-' . $days . ' days'))->format('Y-m-d H:i:s');

        $repository = $this->entityManager->getRDBRepository('ApiLabExchange');

        $list = $repository
            ->where(['createdAt<' => $threshold])
            ->limit(0, 500)
            ->find();

        $count = 0;

        foreach ($list as $exchange) {
            $this->entityManager->removeEntity($exchange, ['skipAll' => true]);
            $count++;
        }

        return $count;
    }
}
