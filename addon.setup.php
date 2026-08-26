<?php

require PATH_THIRD . 'burrow/config.php';

$autoload = __DIR__ . '/vendor/autoload.php';
if (is_readable($autoload)) {
    require_once $autoload;
}

return [
    'author' => BURROW_AUTHOR,
    'author_url' => BURROW_AUTHOR_URL,
    'docs_url' => BURROW_DOCS_URL,
    'name' => BURROW_NAME,
    'description' => BURROW_DESC,
    'version' => BURROW_VERSION,
    'namespace' => 'Burrow\\Addons\\Burrow',
    'settings_exist' => true,
    'services.singletons' => [
        'State' => static fn () => new \Burrow\Addons\Burrow\Services\StateService(),
        'BurrowApi' => static fn () => new \Burrow\Addons\Burrow\Services\BurrowApiService(),
        'Queue' => static fn () => new \Burrow\Addons\Burrow\Services\QueueService(),
        'EventLog' => static fn () => new \Burrow\Addons\Burrow\Services\EventLogService(),
        'Integrations' => static fn () => new \Burrow\Addons\Burrow\Services\IntegrationsService(),
        'FormTracking' => static fn () => new \Burrow\Addons\Burrow\Services\FormTrackingService(),
        'CommerceTracking' => static fn () => new \Burrow\Addons\Burrow\Services\CommerceTrackingService(),
        'SystemSnapshot' => static fn () => new \Burrow\Addons\Burrow\Services\SystemSnapshotService(),
        'Backfill' => static fn () => new \Burrow\Addons\Burrow\Services\BackfillService(),
        'QueueBridge' => static fn () => new \Burrow\Addons\Burrow\Services\QueueBridge(),
    ],
];
