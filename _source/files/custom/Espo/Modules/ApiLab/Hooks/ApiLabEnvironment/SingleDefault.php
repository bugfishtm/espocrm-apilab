<?php

namespace Espo\Modules\ApiLab\Hooks\ApiLabEnvironment;

use Espo\ORM\Entity;
use Espo\ORM\EntityManager;

/**
 * Keeps "default environment" a single choice.
 *
 * The workbench preselects the default environment on open, so two defaults
 * would make which one you get depend on record order - a subtle way to send a
 * request to production while believing you are on staging.
 */
class SingleDefault
{
    public static $order = 9;

    public function __construct(private EntityManager $entityManager)
    {}

    public function afterSave(Entity $entity, array $options = []): void
    {
        if (!$entity->get('isDefault') || !$entity->isAttributeChanged('isDefault')) {
            return;
        }

        $list = $this->entityManager
            ->getRDBRepository('ApiLabEnvironment')
            ->where([
                'isDefault' => true,
                'id!=' => $entity->getId(),
            ])
            ->limit(0, 100)
            ->find();

        foreach ($list as $other) {
            $other->set('isDefault', false);

            $this->entityManager->saveEntity($other, ['skipAll' => true]);
        }
    }
}
