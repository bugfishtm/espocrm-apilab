<?php

use Espo\Core\Utils\Config\ConfigWriter;

/**
 * Leaves the installation tidy: the navigation group goes, and the scheduled job
 * is removed so cron does not keep trying to run a class that is no longer there.
 *
 * Records are deliberately left alone. Uninstalling an extension is not the same
 * as asking for the saved requests, environments and conversations to be
 * destroyed, and re-installing should find them where they were.
 */
class AfterUninstall
{
    private const SCOPE_LIST = [
        'ApiLab',
        'ApiLabRequest',
        'ApiLabCollection',
        'ApiLabEnvironment',
        'ApiLabConversation',
        'ApiLabExchange',
    ];

    public function run($container): void
    {
        try {
            $this->removeTabs($container);
        }
        catch (\Throwable $e) {
            $this->warn('could not clean the tab list. ' . $e->getMessage());
        }

        try {
            $this->removeScheduledJob($container);
        }
        catch (\Throwable $e) {
            $this->warn('could not remove the scheduled job. ' . $e->getMessage());
        }
    }

    private function removeTabs($container): void
    {
        $config = $container->get('config');

        $tabList = $config->get('tabList');

        if (!is_array($tabList)) {
            return;
        }

        $result = [];
        $changed = false;

        foreach ($tabList as $item) {
            if (is_string($item)) {
                if (in_array($item, self::SCOPE_LIST, true)) {
                    $changed = true;

                    continue;
                }

                $result[] = $item;

                continue;
            }

            $itemArray = is_object($item) ? get_object_vars($item) : (array) $item;

            if (!isset($itemArray['itemList']) || !is_array($itemArray['itemList'])) {
                $result[] = $item;

                continue;
            }

            $remaining = array_values(array_filter(
                $itemArray['itemList'],
                fn ($subItem) => !is_string($subItem) || !in_array($subItem, self::SCOPE_LIST, true)
            ));

            if (count($remaining) === count($itemArray['itemList'])) {
                $result[] = $item;

                continue;
            }

            $changed = true;

            // A group that held nothing but API Lab items goes with them.
            if (!$remaining) {
                continue;
            }

            $itemArray['itemList'] = $remaining;
            $result[] = $itemArray;
        }

        if (!$changed) {
            return;
        }

        $configWriter = $container->get('injectableFactory')->create(ConfigWriter::class);

        $configWriter->set('tabList', $result);
        $configWriter->save();
    }

    private function removeScheduledJob($container): void
    {
        $entityManager = $container->get('entityManager');

        $list = $entityManager
            ->getRDBRepository('ScheduledJob')
            ->where(['job' => 'ApiLabMonitor'])
            ->find();

        foreach ($list as $job) {
            $entityManager->removeEntity($job, ['skipAll' => true]);
        }
    }

    private function warn(string $message): void
    {
        if (isset($GLOBALS['log'])) {
            $GLOBALS['log']->warning('API Lab: ' . $message);
        }
    }
}
