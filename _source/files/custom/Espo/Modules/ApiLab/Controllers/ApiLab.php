<?php

namespace Espo\Modules\ApiLab\Controllers;

use Espo\Core\Acl;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Config;
use Espo\Core\Utils\Config\ConfigWriter;
use Espo\Entities\User;
use Espo\Modules\ApiLab\Core\Executor;
use Espo\Modules\ApiLab\Core\Guard;
use Espo\Modules\ApiLab\Core\Import\ImportManager;
use Espo\Modules\ApiLab\Core\Auth\OAuth2;
use Espo\Modules\ApiLab\Core\Json;
use Espo\ORM\EntityManager;

/**
 * The workbench API.
 *
 * Record CRUD goes through EspoCRM's own endpoints - collections, requests,
 * environments and conversations are ordinary entities. What lives here is the
 * part that has no record semantics: preparing a request, sending it, taking a
 * result back from the browser engine, fetching OAuth tokens, importing, and
 * reading or writing the safety policy.
 *
 * Access is deliberately narrow. Sending is admin-only until an admin turns on
 * apiLabAllowNonAdminExecution, because a server-side HTTP client reaches
 * everything the CRM host can reach.
 */
class ApiLab
{
    public function __construct(
        private User $user,
        private Acl $acl,
        private Config $config,
        private EntityManager $entityManager,
        private InjectableFactory $injectableFactory
    ) {}

    /**
     * Everything the workspace needs for a cold start, in one round trip.
     */
    public function getActionBootstrap(Request $request, Response $response): void
    {
        $this->assertRead();

        $collections = $this->entityManager
            ->getRDBRepository('ApiLabCollection')
            ->order('order')
            ->order('name')
            ->limit(0, 500)
            ->find();

        $collectionList = [];

        foreach ($collections as $collection) {
            $collectionList[] = [
                'id' => $collection->getId(),
                'name' => $collection->get('name'),
                'description' => $collection->get('description'),
                'baseUrl' => $collection->get('baseUrl'),
                'authType' => $collection->get('authType'),
                'auth' => Json::toMap($collection->get('auth')),
                'headers' => Json::toList($collection->get('headers')),
                'params' => Json::toList($collection->get('params')),
                'variables' => Json::toList($collection->get('variables')),
                'settings' => Json::toMap($collection->get('settings')),
                'docs' => $collection->get('docs'),
                'order' => (int) $collection->get('order'),
            ];
        }

        $requests = $this->entityManager
            ->getRDBRepository('ApiLabRequest')
            ->order('order')
            ->order('name')
            ->limit(0, 2000)
            ->find();

        $requestList = [];

        foreach ($requests as $item) {
            $requestList[] = [
                'id' => $item->getId(),
                'name' => $item->get('name'),
                'method' => $item->get('method'),
                'customMethod' => $item->get('customMethod'),
                'url' => $item->get('url'),
                'protocol' => $item->get('protocol'),
                'engine' => $item->get('engine'),
                'collectionId' => $item->get('apiCollectionId'),
                'order' => (int) $item->get('order'),
                'tags' => $item->get('tags') ?: [],
                'isMonitored' => (bool) $item->get('isMonitored'),
                'monitorStatus' => $item->get('monitorStatus'),
                'lastStatusCode' => $item->get('lastStatusCode'),
                'lastDurationMs' => $item->get('lastDurationMs'),
                'lastExecutedAt' => $item->get('lastExecutedAt'),
            ];
        }

        $environments = $this->entityManager
            ->getRDBRepository('ApiLabEnvironment')
            ->order('order')
            ->order('name')
            ->limit(0, 200)
            ->find();

        $environmentList = [];

        foreach ($environments as $environment) {
            $environmentList[] = [
                'id' => $environment->getId(),
                'name' => $environment->get('name'),
                'description' => $environment->get('description'),
                'isDefault' => (bool) $environment->get('isDefault'),
                'variables' => Json::toList($environment->get('variables')),
                'tokenCache' => Json::toMap($environment->get('tokenCache')),
            ];
        }

        $this->respond($response, [
            'collections' => $collectionList,
            'requests' => $requestList,
            'environments' => $environmentList,
            'conversations' => $this->readConversationList(null, 60),
            'policy' => $this->createGuard()->describe(),
            'system' => $this->describeSystem(),
            'isAdmin' => $this->user->isAdmin(),
            'canExecute' => $this->canExecute(),
        ]);
    }

    /**
     * The conversation list, optionally narrowed to one request.
     */
    public function getActionConversations(Request $request, Response $response): void
    {
        $this->assertRead();

        $this->respond($response, [
            'list' => $this->readConversationList(
                $request->getQueryParam('requestId'),
                (int) ($request->getQueryParam('maxSize') ?: 60)
            ),
        ]);
    }

    /**
     * Every exchange of one conversation, oldest first - the thread view.
     */
    public function getActionExchanges(Request $request, Response $response): void
    {
        $this->assertRead();

        $conversationId = $request->getQueryParam('conversationId');

        if (!$conversationId) {
            throw new BadRequest('API Lab: conversationId is required.');
        }

        $list = $this->entityManager
            ->getRDBRepository('ApiLabExchange')
            ->where(['apiConversationId' => $conversationId])
            ->order('sequence')
            ->limit(0, 200)
            ->find();

        $result = [];

        foreach ($list as $exchange) {
            $result[] = [
                'id' => $exchange->getId(),
                'name' => $exchange->get('name'),
                'sequence' => (int) $exchange->get('sequence'),
                'engine' => $exchange->get('engine'),
                'protocol' => $exchange->get('protocol'),
                'method' => $exchange->get('method'),
                'url' => $exchange->get('url'),
                'requestHeaders' => Json::decode($exchange->get('requestHeaders')) ?: [],
                'requestBody' => $exchange->get('requestBody'),
                'statusCode' => (int) $exchange->get('statusCode'),
                'statusText' => $exchange->get('statusText'),
                'ok' => (bool) $exchange->get('ok'),
                'responseHeaders' => Json::decode($exchange->get('responseHeaders')) ?: [],
                'responseBody' => $exchange->get('responseBody'),
                'responseEncoding' => $exchange->get('responseEncoding'),
                'responseTruncated' => (bool) $exchange->get('responseTruncated'),
                'responseSize' => (int) $exchange->get('responseSize'),
                'contentType' => $exchange->get('contentType'),
                'durationMs' => (int) $exchange->get('durationMs'),
                'timings' => Json::decode($exchange->get('timings')) ?: [],
                'redirectChain' => Json::decode($exchange->get('redirectChain')) ?: [],
                'cookies' => Json::decode($exchange->get('cookies')) ?: [],
                'verboseLog' => $exchange->get('verboseLog'),
                'errorMessage' => $exchange->get('errorMessage'),
                'assertionResult' => Json::decode($exchange->get('assertionResult')) ?: [],
                'assertionsPassed' => (int) $exchange->get('assertionsPassed'),
                'assertionsFailed' => (int) $exchange->get('assertionsFailed'),
                'extractedVariables' => Json::decode($exchange->get('extractedVariables')) ?: [],
                'curlCommand' => $exchange->get('curlCommand'),
                'isMonitorRun' => (bool) $exchange->get('isMonitorRun'),
                'executedAt' => $exchange->get('executedAt'),
            ];
        }

        $this->respond($response, ['list' => $result]);
    }

    /**
     * Resolves a request without sending it. Used by the browser engine, by the
     * request preview and by the code-snippet generator.
     */
    public function postActionPrepare(Request $request, Response $response): void
    {
        $this->assertExecute();

        $input = $this->readBody($request);

        $executor = $this->injectableFactory->create(Executor::class);

        $prepared = $executor->prepare($input);

        unset($prepared['meta']['secretValues']);

        $this->respond($response, $prepared);
    }

    /**
     * Runs the request with the PHP engine and records the exchange.
     */
    public function postActionExecute(Request $request, Response $response): void
    {
        $this->assertExecute();

        $executor = $this->injectableFactory->create(Executor::class);

        $this->respond($response, $executor->execute($this->readBody($request)));
    }

    /**
     * Takes the result the browser engine produced, verifies it server-side and
     * records it into the same conversation stream.
     */
    public function postActionRecord(Request $request, Response $response): void
    {
        $this->assertExecute();

        $executor = $this->injectableFactory->create(Executor::class);

        $this->respond($response, $executor->recordBrowserResult($this->readBody($request)));
    }

    public function postActionOauthToken(Request $request, Response $response): void
    {
        $this->assertExecute();

        $input = $this->readBody($request);

        $oauth2 = $this->injectableFactory->create(OAuth2::class);

        $this->respond($response, $oauth2->fetchToken(
            (array) ($input['auth'] ?? []),
            $input['environmentId'] ?? null
        ));
    }

    public function postActionOauthAuthorizeUrl(Request $request, Response $response): void
    {
        $this->assertExecute();

        $input = $this->readBody($request);

        $oauth2 = $this->injectableFactory->create(OAuth2::class);

        $this->respond($response, $oauth2->buildAuthorizeUrl((array) ($input['auth'] ?? [])));
    }

    public function postActionImport(Request $request, Response $response): void
    {
        $this->assertExecute();

        $input = $this->readBody($request);

        $type = (string) ($input['type'] ?? '');

        if (!in_array($type, ImportManager::TYPE_LIST, true)) {
            throw new BadRequest('API Lab: unknown import type.');
        }

        $manager = $this->injectableFactory->create(ImportManager::class);

        $this->respond($response, $manager->import(
            $type,
            $input['payload'] ?? '',
            (array) ($input['options'] ?? [])
        ));
    }

    /**
     * Exports a collection in the lab's own format, ready to be re-imported
     * anywhere else.
     */
    public function getActionExport(Request $request, Response $response): void
    {
        $this->assertRead();

        $collectionId = $request->getQueryParam('collectionId');

        if (!$collectionId) {
            throw new BadRequest('API Lab: collectionId is required.');
        }

        $collection = $this->entityManager->getEntityById('ApiLabCollection', $collectionId);

        if (!$collection) {
            throw new BadRequest('API Lab: the collection no longer exists.');
        }

        $requests = $this->entityManager
            ->getRDBRepository('ApiLabRequest')
            ->where(['apiCollectionId' => $collectionId])
            ->order('order')
            ->limit(0, 2000)
            ->find();

        $requestList = [];

        foreach ($requests as $item) {
            $requestList[] = [
                'name' => $item->get('name'),
                'description' => $item->get('description'),
                'protocol' => $item->get('protocol'),
                'method' => $item->get('method'),
                'customMethod' => $item->get('customMethod'),
                'url' => $item->get('url'),
                'engine' => $item->get('engine'),
                'params' => Json::toList($item->get('params')),
                'headers' => Json::toList($item->get('headers')),
                'bodyType' => $item->get('bodyType'),
                'body' => $item->get('body'),
                'formFields' => Json::toList($item->get('formFields')),
                'websocket' => Json::toMap($item->get('websocket')),
                'graphqlQuery' => $item->get('graphqlQuery'),
                'graphqlVariables' => $item->get('graphqlVariables'),
                'graphqlOperationName' => $item->get('graphqlOperationName'),
                'authType' => $item->get('authType'),
                'auth' => Json::toMap($item->get('auth')),
                'settings' => Json::toMap($item->get('settings')),
                'assertions' => Json::toList($item->get('assertions')),
                'extractors' => Json::toList($item->get('extractors')),
                'variables' => Json::toList($item->get('variables')),
                'tags' => $item->get('tags') ?: [],
            ];
        }

        $this->respond($response, [
            'format' => 'espo-api-lab',
            'version' => 1,
            'exportedAt' => gmdate('c'),
            'collection' => [
                'name' => $collection->get('name'),
                'description' => $collection->get('description'),
                'baseUrl' => $collection->get('baseUrl'),
                'headers' => Json::toList($collection->get('headers')),
                'params' => Json::toList($collection->get('params')),
                'variables' => Json::toList($collection->get('variables')),
                'authType' => $collection->get('authType'),
                'auth' => Json::toMap($collection->get('auth')),
                'settings' => Json::toMap($collection->get('settings')),
                'docs' => $collection->get('docs'),
            ],
            'requests' => $requestList,
        ]);
    }

    public function getActionSettings(Request $request, Response $response): void
    {
        $this->assertAdmin();

        $this->respond($response, $this->createGuard()->describe() + [
            'system' => $this->describeSystem(),
        ]);
    }

    /**
     * Writes the safety policy. Admin only, and every value is normalised here
     * rather than trusted as sent.
     */
    public function postActionSettings(Request $request, Response $response): void
    {
        $this->assertAdmin();

        $input = $this->readBody($request);

        $configWriter = $this->injectableFactory->create(ConfigWriter::class);

        $map = [
            'apiLabAllowedSchemes' => fn ($value) => $this->toStringList($value) ?: ['http', 'https'],
            'apiLabHostAllowList' => fn ($value) => $this->toStringList($value),
            'apiLabHostDenyList' => fn ($value) => $this->toStringList($value),
            'apiLabBlockPrivateNetworks' => fn ($value) => (bool) $value,
            'apiLabMaxTimeout' => fn ($value) => max(1, min(600, (int) $value)),
            'apiLabMaxResponseSize' => fn ($value) => max(1024, min(134217728, (int) $value)),
            'apiLabMaxStoredBodySize' => fn ($value) => max(0, min(16777216, (int) $value)),
            'apiLabAllowNonAdminExecution' => fn ($value) => (bool) $value,
            'apiLabExchangeRetentionDays' => fn ($value) => max(0, min(3650, (int) $value)),
        ];

        foreach ($map as $key => $normalise) {
            if (array_key_exists($key, $input)) {
                $configWriter->set($key, $normalise($input[$key]));
            }
        }

        $configWriter->save();

        $this->respond($response, $this->createGuard()->describe());
    }

    public function getActionSystemInfo(Request $request, Response $response): void
    {
        $this->assertRead();

        $this->respond($response, $this->describeSystem());
    }

    /**
     * @param mixed $value
     * @return string[]
     */
    private function toStringList($value): array
    {
        if (is_string($value)) {
            $value = preg_split('/[\s,;]+/', $value) ?: [];
        }

        if (!is_array($value)) {
            return [];
        }

        $result = [];

        foreach ($value as $item) {
            $item = trim((string) $item);

            if ($item !== '') {
                $result[] = $item;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function readConversationList(?string $requestId, int $limit): array
    {
        $repository = $this->entityManager->getRDBRepository('ApiLabConversation');

        if ($requestId) {
            $repository = $repository->where(['apiRequestId' => $requestId]);
        }

        $list = $repository
            ->order('isPinned', 'DESC')
            ->order('lastExecutedAt', 'DESC')
            ->order('createdAt', 'DESC')
            ->limit(0, max(1, min(200, $limit)))
            ->find();

        $result = [];

        foreach ($list as $conversation) {
            $result[] = [
                'id' => $conversation->getId(),
                'name' => $conversation->get('name'),
                'requestId' => $conversation->get('apiRequestId'),
                'collectionId' => $conversation->get('apiCollectionId'),
                'environmentId' => $conversation->get('apiEnvironmentId'),
                'exchangeCount' => (int) $conversation->get('exchangeCount'),
                'lastStatusCode' => $conversation->get('lastStatusCode'),
                'lastOk' => (bool) $conversation->get('lastOk'),
                'lastDurationMs' => $conversation->get('lastDurationMs'),
                'lastExecutedAt' => $conversation->get('lastExecutedAt'),
                'isPinned' => (bool) $conversation->get('isPinned'),
                'notes' => $conversation->get('notes'),
            ];
        }

        return $result;
    }

    /**
     * What this particular server can actually do, so the UI can grey out what
     * it cannot rather than failing at send time.
     *
     * @return array<string, mixed>
     */
    private function describeSystem(): array
    {
        $curl = function_exists('curl_version') ? curl_version() : null;

        $features = [];

        if (is_array($curl)) {
            $featureMap = [
                'HTTP2' => defined('CURL_VERSION_HTTP2') ? CURL_VERSION_HTTP2 : null,
                'HTTP3' => defined('CURL_VERSION_HTTP3') ? CURL_VERSION_HTTP3 : null,
                'NTLM' => defined('CURL_VERSION_NTLM') ? CURL_VERSION_NTLM : null,
                'GSSAPI' => defined('CURL_VERSION_GSSAPI') ? CURL_VERSION_GSSAPI : null,
                'BROTLI' => defined('CURL_VERSION_BROTLI') ? CURL_VERSION_BROTLI : null,
                'ZSTD' => defined('CURL_VERSION_ZSTD') ? CURL_VERSION_ZSTD : null,
            ];

            foreach ($featureMap as $name => $bit) {
                $features[$name] = $bit !== null && (($curl['features'] ?? 0) & $bit) !== 0;
            }
        }

        return [
            'phpVersion' => PHP_VERSION,
            'curlAvailable' => function_exists('curl_init'),
            'curlVersion' => is_array($curl) ? ($curl['version'] ?? '') : '',
            'sslVersion' => is_array($curl) ? ($curl['ssl_version'] ?? '') : '',
            'protocols' => is_array($curl) ? array_values((array) ($curl['protocols'] ?? [])) : [],
            'features' => $features,
            'opensslAvailable' => function_exists('openssl_sign'),
            'yamlSupport' => function_exists('yaml_parse') || class_exists('\Symfony\Component\Yaml\Yaml'),
            'siteUrl' => (string) $this->config->get('siteUrl'),
        ];
    }

    private function createGuard(): Guard
    {
        return $this->injectableFactory->create(Guard::class);
    }

    /**
     * @return array<string, mixed>
     */
    private function readBody(Request $request): array
    {
        $body = $request->getParsedBody();

        $decoded = json_decode((string) json_encode($body), true);

        if (!is_array($decoded)) {
            throw new BadRequest('API Lab: the request body must be a JSON object.');
        }

        return $decoded;
    }

    /**
     * @param mixed $data
     */
    private function respond(Response $response, $data): void
    {
        $response
            ->setHeader('Content-Type', 'application/json')
            ->writeBody(Json::encode($data));
    }

    private function assertAdmin(): void
    {
        if (!$this->user->isAdmin()) {
            throw new Forbidden('API Lab: administrator access is required.');
        }
    }

    private function assertRead(): void
    {
        if ($this->user->isAdmin()) {
            return;
        }

        if (!$this->acl->check('ApiLabRequest', 'read')) {
            throw new Forbidden('API Lab: no access to API Lab requests.');
        }
    }

    /**
     * Sending is the privileged part: it makes the CRM host issue arbitrary
     * outbound requests. Admins always may; everyone else needs both record
     * access and an explicit opt-in from an admin.
     */
    private function assertExecute(): void
    {
        if ($this->user->isAdmin()) {
            return;
        }

        if (!$this->canExecute()) {
            throw new Forbidden(
                'API Lab: sending requests is restricted to administrators. ' .
                'An administrator can allow it in the API Lab settings.'
            );
        }
    }

    private function canExecute(): bool
    {
        if ($this->user->isAdmin()) {
            return true;
        }

        return $this->createGuard()->isNonAdminExecutionAllowed() &&
            $this->acl->check('ApiLabRequest', 'read');
    }
}
