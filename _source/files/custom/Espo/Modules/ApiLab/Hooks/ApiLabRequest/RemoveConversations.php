<?php

namespace Espo\Modules\ApiLab\Hooks\ApiLabRequest;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Deleting a request takes its conversations with it, which in turn take their
 * exchanges (see the conversation hook). Without this, deleting a request would
 * leave threads pointing at nothing.
 */
class RemoveConversations
{
    public static $order = 9;

    public function __construct(private EntityManager $entityManager)
    {}

    public function afterRemove(Entity $entity, array $options = []): void
    {
        $list = $this->entityManager
            ->getRDBRepository('ApiLabConversation')
            ->where(['apiRequestId' => $entity->getId()])
            ->limit(0, 500)
            ->find();

        foreach ($list as $conversation) {
            $this->entityManager->removeEntity($conversation);
        }
    }
}
