<?php

declare(strict_types=1);

/*
 * One process of NewDatabaseImportsTheCopyOnceTest, on the data root TABULARR_DATA_DIR names, whose
 * database TABULARR_DB_PATH names and is migrated already.
 *
 *   new-database-import-child.php <name>
 *
 * It builds the application's container over that database, writes `ready-<name>` in the data root,
 * waits for `go` there, and asks LibrariesAndConnectionsStart to import the copy into the new
 * database, as each process of a start does. It prints one line of JSON: whether this process
 * imported the copy, and the answer's message.
 */

use App\Config\AppDataRoot;
use App\Config\Config;
use App\Connections\Registry\ConnectionTypes;
use App\Core\Database\MainDatabase;
use App\Core\Database\MainDatabasePermit;
use App\Core\Logging\LoggerInterface;
use App\Kernel\Definitions;
use App\Library\Services\LibrariesAndConnectionsStart;
use App\MediaServer\MediaServerIdentityRefresh;
use DI\ContainerBuilder;
use Tests\Support\Logging\SpyLogger;

require dirname(__DIR__, 3) . '/vendor/autoload.php';

$arguments = array_values(array_filter(array_slice(is_array($_SERVER['argv'] ?? null) ? $_SERVER['argv'] : [], 1), is_string(...)));
$name = $arguments[0] ?? '';
$root = (string) getenv(AppDataRoot::ENV_VAR);
if ($name === '' || $root === '' || (string) getenv(MainDatabase::PATH_ENVIRONMENT_VARIABLE) === '') {
    fwrite(STDERR, "A name, TABULARR_DATA_DIR, and TABULARR_DB_PATH are needed\n");
    exit(2);
}

ConnectionTypes::install(Definitions\ConnectionsDefinitions::MODULES);
$config = new Config([], $root . '/config.json');
$logger = new SpyLogger();
$builder = new ContainerBuilder();
$builder->addDefinitions(array_merge(
    Definitions\BackupDefinitions::definitions(),
    Definitions\ConnectionsDefinitions::definitions(),
    Definitions\CoreDefinitions::definitions(),
    Definitions\MediaInfoDefinitions::definitions(),
    Definitions\LibraryDefinitions::definitions(),
    Definitions\MediaServerDefinitions::definitions(),
    Definitions\MetadataProviderDefinitions::definitions(),
    Definitions\MediaProcessingDefinitions::definitions(),
    Definitions\RealtimeDefinitions::definitions(),
    Definitions\TasksDefinitions::definitions(),
    Definitions\UpdatesDefinitions::definitions(),
    Definitions\WebDefinitions::definitions(),
    Definitions\MediaManagerDefinitions::definitions(),
));
$builder->addDefinitions([
    Config::class                     => $config,
    LoggerInterface::class            => $logger,
    MediaServerIdentityRefresh::class => new class implements MediaServerIdentityRefresh {
        public function refreshAll(): void {}
    },
]);
$container = $builder->build();
// The test built the database, so the start check that would pass it in a start passes it here.
$permit = $container->get(MainDatabasePermit::class);
if (!$permit instanceof MainDatabasePermit) {
    fwrite(STDERR, "MainDatabasePermit did not resolve\n");
    exit(2);
}
$permit->allowExisting();
$start = $container->get(LibrariesAndConnectionsStart::class);
if (!$start instanceof LibrariesAndConnectionsStart) {
    fwrite(STDERR, "LibrariesAndConnectionsStart did not resolve\n");
    exit(2);
}

touch($root . '/ready-' . $name);
$waitUntil = microtime(true) + 60;
while (!is_file($root . '/go') && microtime(true) < $waitUntil) {
    usleep(5_000);
}

$imported = $start->importCopyIntoNewDatabase();
echo json_encode(['imported' => $imported->isSuccess() && !$imported->isNoOp(), 'message' => $imported->getMessage()], JSON_THROW_ON_ERROR), PHP_EOL;
exit($imported->isFailure() ? 1 : 0);
