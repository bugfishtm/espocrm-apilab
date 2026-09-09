<?php

namespace Espo\Modules\ApiLab\Hooks\ApiLabConversation;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Deleting a conversation deletes its exchanges.
 *
 * A conversation is the unit a person thinks in ("that failed login attempt
 * from Tuesday"), and it is also the unit that holds request bodies and
 * response payloads. Leaving orphaned exchanges behind would mean the delete
 * button does not actually dispose of what the user meant to dispose of.
 */
class RemoveExchanges
{
    public static $order = 9;

    public function __construct(private EntityManager $entityManager)
    {}

    public function afterRemove(Entity $entity, array $options = []): void
    {
        $list = $this->entityManager
            ->getRDBRepository('ApiLabExchange')
            ->where(['apiConversationId' => $entity->getId()])
            ->limit(0, 1000)
            ->find();

        foreach ($list as $exchange) {
            $this->entityManager->removeEntity($exchange, ['skipAll' => true]);
        }
    }
}
