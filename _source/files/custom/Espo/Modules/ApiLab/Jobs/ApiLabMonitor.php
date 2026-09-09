<?php

namespace Espo\Modules\ApiLab\Jobs;

use Espo\Core\Job\JobDataLess;
use Espo\Core\Utils\Log;
use Espo\Modules\ApiLab\Core\Executor;
use Espo\Modules\ApiLab\Core\Recorder;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Re-runs the requests marked as monitored and records the result.
 *
 * This is what turns a saved request into a check: the same URL, the same auth,
 * the same declarative assertions, executed on a schedule with no browser
 * present. Because assertions are data rather than script, a test written by
 * hand in the workbench behaves identically here.
 *
 * Each monitored request keeps one long-running conversation, so its history
 * reads as a single timeline rather than one thread per run.
 */
class ApiLabMonitor implements JobDataLess
{
    private const MAX_PER_RUN = 25;

    public function __construct(
        private EntityManager $entityManager,
        private Executor $executor,
        private Recorder $recorder,
        private Log $log
    ) {}

    public function run(): void
    {
        $now = time();
        $processed = 0;

        $list = $this->entityManager
            ->getRDBRepository('ApiLabRequest')
            ->where(['isMonitored' => true])
            ->order('monitorLastRunAt', 'ASC')
            ->limit(0, 200)
            ->find();

        foreach ($list as $request) {
            if ($processed >= self::MAX_PER_RUN) {
                break;
            }

            if (!$this->isDue($request, $now)) {
                continue;
            }

            $processed++;

            $this->runOne($request);
        }

        try {
            $this->recorder->applyRetention();
        }
        catch (\Throwable $e) {
            $this->log->warning('API Lab: retention cleanup failed. ' . $e->getMessage());
        }
    }

    private function isDue(Entity $request, int $now): bool
    {
        $lastRun = $request->get('monitorLastRunAt');

        if (!$lastRun) {
            return true;
        }

        $interval = max(1, (int) ($request->get('monitorInterval') ?: 60));

        $lastRunTime = strtotime((string) $lastRun . ' UTC');

        if ($lastRunTime === false) {
            return true;
        }

        return $now >= $lastRunTime + $interval * 60;
    }

    private function runOne(Entity $request): void
    {
        $conversation = $this->resolveConversation($request);

        $status = 'failed';
        $summary = '';

        try {
            $result = $this->executor->execute([
                'requestId' => $request->getId(),
                'environmentId' => $conversation->get('apiEnvironmentId') ?: $this->findDefaultEnvironmentId(),
                'conversationId' => $conversation->getId(),
                'saveExchange' => true,
                'isMonitorRun' => true,
            ]);

            $failed = (int) ($result['assertions']['failed'] ?? 0);
            $statusCode = (int) ($result['response']['statusCode'] ?? 0);
            $error = $result['response']['error'] ?? null;

            $ok = !$error && $statusCode >= 200 && $statusCode < 400 && $failed === 0;

            $status = $ok ? 'ok' : 'failed';

            $summary = $error
                ? (string) $error
                : 'HTTP ' . $statusCode . ($failed > 0 ? ', ' . $failed . ' assertion(s) failed' : '');
        }
        catch (\Throwable $e) {
            $summary = $e->getMessage();

            $this->log->warning(
                'API Lab monitor: "' . $request->get('name') . '" could not run. ' . $e->getMessage()
            );
        }

        $previousStatus = (string) ($request->get('monitorStatus') ?: 'none');

        $request->set([
            'monitorLastRunAt' => gmdate('Y-m-d H:i:s'),
            'monitorStatus' => $status,
        ]);

        $this->entityManager->saveEntity($request, ['skipAll' => true]);

        // Only the transition is worth a notification; a check that has been
        // failing for a day should not produce a message every interval.
        if ($status === 'failed' && $previousStatus !== 'failed') {
            $this->notify($request, 'API Lab monitor failed: ' . $request->get('name') . ' - ' . $summary);
        }
        elseif ($status === 'ok' && $previousStatus === 'failed') {
            $this->notify($request, 'API Lab monitor recovered: ' . $request->get('name') . ' - ' . $summary);
        }
    }

    private function resolveConversation(Entity $request): Entity
    {
        $conversation = $this->entityManager
            ->getRDBRepository('ApiLabConversation')
            ->where([
                'apiRequestId' => $request->getId(),
                'name*' => 'Monitor%',
            ])
            ->order('createdAt', 'ASC')
            ->findOne();

        if ($conversation) {
            return $conversation;
        }

        $conversation = $this->entityManager->getRDBRepository('ApiLabConversation')->getNew();

        $conversation->set([
            'name' => 'Monitor - ' . $request->get('name'),
            'apiRequestId' => $request->getId(),
            'apiCollectionId' => $request->get('apiCollectionId'),
            'apiEnvironmentId' => $this->findDefaultEnvironmentId(),
            'isPinned' => true,
            'exchangeCount' => 0,
            'notes' => 'Created automatically by the API Lab monitor.',
        ]);

        $this->entityManager->saveEntity($conversation, ['skipAll' => true]);

        return $conversation;
    }

    private function findDefaultEnvironmentId(): ?string
    {
        $environment = $this->entityManager
            ->getRDBRepository('ApiLabEnvironment')
            ->where(['isDefault' => true])
            ->findOne();

        return $environment?->getId();
    }

    private function notify(Entity $request, string $message): void
    {
        // The link-multiple field is not loaded by a plain find(), so the
        // relation is queried rather than read off the entity.
        $recipients = $this->entityManager
            ->getRDBRepository('ApiLabRequest')
            ->getRelation($request, 'monitorRecipients')
            ->limit(0, 50)
            ->find();

        foreach ($recipients as $recipient) {
            try {
                $this->entityManager->createEntity('Notification', [
                    'type' => 'Message',
                    'userId' => $recipient->getId(),
                    'message' => mb_substr($message, 0, 255),
                    'relatedType' => 'ApiLabRequest',
                    'relatedId' => $request->getId(),
                ], ['skipAll' => true]);
            }
            catch (\Throwable $e) {
                $this->log->warning('API Lab: could not create a monitor notification. ' . $e->getMessage());
            }
        }
    }
}
