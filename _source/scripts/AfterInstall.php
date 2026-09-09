<?php

use Espo\Core\Utils\Config\ConfigWriter;

/**
 * Makes the extension usable the moment it finishes installing: a navigation
 * group so the workbench is reachable, a scheduled job so monitors can run, and
 * the safety policy written out explicitly so an administrator can see and edit
 * it in data/config.php or in the workbench settings.
 *
 * Nothing here is allowed to fail the installation - a CRM that will not start
 * because a tab could not be added is a worse outcome than a missing tab.
 */
class AfterInstall
{
    private const SCOPE_LIST = [
        'ApiLab',
        'ApiLabRequest',
        'ApiLabCollection',
        'ApiLabEnvironment',
        'ApiLabConversation',
    ];

    /**
     * Deliberately permissive where a stricter default would break the main use
     * case (testing an internal API), and deliberately strict where the risk is
     * real (who may send at all).
     */
    private const DEFAULT_CONFIG = [
        'apiLabAllowedSchemes' => ['http', 'https'],
        'apiLabHostAllowList' => [],
        'apiLabHostDenyList' => [],
        'apiLabBlockPrivateNetworks' => false,
        'apiLabMaxTimeout' => 120,
        'apiLabMaxResponseSize' => 8388608,
        'apiLabMaxStoredBodySize' => 262144,
        'apiLabAllowNonAdminExecution' => false,
        'apiLabExchangeRetentionDays' => 0,
    ];

    public function run($container): void
    {
        try {
            $this->writeDefaults($container);
        }
        catch (\Throwable $e) {
            $this->warn('could not write the default policy. ' . $e->getMessage());
        }

        try {
            $this->addTabs($container);
        }
        catch (\Throwable $e) {
            $this->warn('could not update the tab list. ' . $e->getMessage());
        }

        try {
            $this->createScheduledJob($container);
        }
        catch (\Throwable $e) {
            $this->warn('could not create the scheduled job. ' . $e->getMessage());
        }
    }

    private function writeDefaults($container): void
    {
        $config = $container->get('config');

        $missing = [];

        foreach (self::DEFAULT_CONFIG as $key => $value) {
            if ($config->get($key) === null) {
                $missing[$key] = $value;
            }
        }

        if (!$missing) {
            return;
        }

        $configWriter = $container->get('injectableFactory')->create(ConfigWriter::class);

        foreach ($missing as $key => $value) {
            $configWriter->set($key, $value);
        }

        $configWriter->save();
    }

    private function addTabs($container): void
    {
        $config = $container->get('config');

        $tabList = $config->get('tabList');

        if (!is_array($tabList)) {
            $tabList = [];
        }

        $missing = array_values(array_diff(self::SCOPE_LIST, $this->getPresentScopeList($tabList)));

        if (!$missing) {
            return;
        }

        $tabList[] = [
            'type' => 'group',
            'id' => 'apiLab' . substr(md5(uniqid('apiLab', true)), 0, 8),
            'text' => 'API Lab',
            'iconClass' => 'fas fa-flask',
            'itemList' => $missing,
        ];

        $configWriter = $container->get('injectableFactory')->create(ConfigWriter::class);

        $configWriter->set('tabList', $tabList);
        $configWriter->save();
    }

    /**
     * Collects every scope already in the tab list, including the ones nested
     * inside groups. Items may be strings, arrays or objects.
     *
     * @return string[]
     */
    private function getPresentScopeList(array $tabList): array
    {
        $list = [];

        foreach ($tabList as $item) {
            if (is_string($item)) {
                $list[] = $item;

                continue;
            }

            $itemArray = is_object($item) ? get_object_vars($item) : (array) $item;

            if (!isset($itemArray['itemList']) || !is_array($itemArray['itemList'])) {
                continue;
            }

            foreach ($itemArray['itemList'] as $subItem) {
                if (is_string($subItem)) {
                    $list[] = $subItem;
                }
            }
        }

        return $list;
    }

    /**
     * The job is created active, but it does nothing until a request is marked
     * as monitored - so an idle installation pays nothing for it.
     */
    private function createScheduledJob($container): void
    {
        $entityManager = $container->get('entityManager');

        $existing = $entityManager
            ->getRDBRepository('ScheduledJob')
            ->where(['job' => 'ApiLabMonitor'])
            ->findOne();

        if ($existing) {
            return;
        }

        $entityManager->createEntity('ScheduledJob', [
            'name' => 'API Lab Monitor',
            'job' => 'ApiLabMonitor',
            'status' => 'Active',
            'scheduling' => '*/5 * * * *',
        ], ['skipAll' => true]);
    }

    private function warn(string $message): void
    {
        if (isset($GLOBALS['log'])) {
            $GLOBALS['log']->warning('API Lab: ' . $message);
        }
    }
}
