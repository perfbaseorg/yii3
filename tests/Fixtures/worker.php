<?php

/*
 * A second process for the tests: the console application of PERFBASE_WORKER
 * (JSON) running the command given as arguments, as `./yii` would.
 */

declare(strict_types=1);

use Perfbase\Yii3\Command\ClearCommand;
use Perfbase\Yii3\Command\SyncCommand;
use Perfbase\Yii3\Tests\Fixtures\InMemoryExtension;
use Perfbase\Yii3\Tests\Fixtures\TestApp;
use Psr\SimpleCache\CacheInterface;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\CommandLoader\FactoryCommandLoader;
use Yiisoft\Aliases\Aliases;
use Yiisoft\Cache\ArrayCache;
use Yiisoft\Db\Connection\ConnectionInterface;

require dirname(__DIR__) . '/bootstrap.php';

$settings = json_decode((string) getenv('PERFBASE_WORKER'), true);
ini_set('error_log', $settings['directory'] . '/' . $settings['name'] . '.messages');

$container = TestApp::container(
    ['enabled' => true, 'sample_rate' => 1.0, 'api_key' => $settings['api_key'], 'sending' => $settings['sending']],
    [
        ConnectionInterface::class => static fn () => TestApp::connection($settings['db']),
        Aliases::class => TestApp::aliases($settings['directory']),
        CacheInterface::class => new ArrayCache(),
    ],
    new InMemoryExtension(),
    null,
    $settings['url']
);

$app = new Application();
$app->setCommandLoader(new FactoryCommandLoader([
    'perfbase:sync' => static fn () => $container->get(SyncCommand::class),
    'perfbase:clear' => static fn () => $container->get(ClearCommand::class),
]));

// Booting takes long enough for one run to finish before the next has begun.
$gate = getenv('PERFBASE_WORKER_GATE');
if ($gate) {
    touch($gate . '-' . getmypid());
    for ($i = 0; $i < 6000 && !file_exists($gate); $i++) {
        usleep(10000);
        clearstatcache();
    }
}

$app->setAutoExit(false);
$before = memory_get_usage();
$code = $app->run();
// What the command needed on top of the booted app.
echo 'peak=' . (memory_get_peak_usage() - $before) . "\n";

foreach (@file($settings['directory'] . '/' . $settings['name'] . '.messages') ?: [] as $line) {
    // Without the time in front.
    echo 'log: ' . preg_replace('/^\[[^\]]*\] /', '', $line);
}
exit($code);
