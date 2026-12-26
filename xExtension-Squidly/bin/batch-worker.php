<?php
declare(strict_types=1);

use Squidly\Events\Service;

if (PHP_SAPI !== 'cli') exit(1);
$root = $argv[1] ?? '';
if ($root === '' || $root[0] !== '/' || !is_file($root.'/constants.php')) {
    fwrite(STDERR, "Usage: php batch-worker.php /absolute/FreshRSS/root [--once]\n");
    exit(2);
}

try {
    chdir($root);
    require $root.'/constants.php';
    require LIB_PATH.'/lib_rss.php';
    require dirname(__DIR__).'/vendor/autoload.php';
    Minz_Session::init('FreshRSS', volatile:true);
    FreshRSS_Context::initSystem();
    Minz_Translate::init();

    do {
        FreshRSS_Context::initSystem(reload:true);
        if (!Service::available() || !Service::batchesEnabled()
            || empty(FreshRSS_Context::systemConf()->extensions_enabled['Squidly'])) {
            throw new RuntimeException('Batch events unavailable.');
        }
        Service::local()->processBatches();
        if (($argv[2] ?? '') === '--once') break;
        sleep(5);
    } while (true);
} catch (Throwable) {
    fwrite(STDERR, "Squidly batch worker stopped. Check FreshRSS and Squidly configuration.\n");
    exit(1);
}
