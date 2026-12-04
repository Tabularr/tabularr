<?php

declare(strict_types=1);

/**
 * Another request of a test over MariaDB, as {@see OtherRequest} starts it: runs statements in one
 * transaction, says so, waits, runs the others, and commits. Given a gate, it shuts that gate instead by
 * taking its named lock, says so, waits, runs the others on a second connection and commits them, and then
 * opens the gate.
 */

use Tests\Support\Presets\MariaDbTestCase;

require __DIR__ . '/../../../vendor/autoload.php';

/** @var array{host: string, name: string, admin_user: string, admin_password: string} $data */
$data = json_decode((string) getenv(MariaDbTestCase::VARIABLE), true, 4, JSON_THROW_ON_ERROR);
/** @var array{first?: list<string>, gate?: string, then: list<string>, wait: int} $work */
$work    = json_decode(base64_decode((string) ($argv[1] ?? ''), true) ?: '', true, 4, JSON_THROW_ON_ERROR);
$connect = static fn(): PDO => new PDO("mysql:host={$data['host']};dbname={$data['name']};charset=utf8mb4", $data['admin_user'], $data['admin_password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo     = $connect();
if (isset($work['gate'])) {
    $shut = $pdo->prepare("SELECT GET_LOCK(CONCAT(DATABASE(), '.', ?), 0)");
    $shut->execute([$work['gate']]);
    if ((int) $shut->fetchColumn() !== 1) {
        exit(1);
    }
    print "holds\n";
    usleep($work['wait'] * 1000);
    $changes = $connect();
    $changes->beginTransaction();
    foreach ($work['then'] as $sql) {
        $changes->prepare($sql)->execute();
    }
    $changes->commit();
    $pdo->prepare("SELECT RELEASE_LOCK(CONCAT(DATABASE(), '.', ?))")->execute([$work['gate']]);
    print "done\n";

    exit(0);
}
$pdo->beginTransaction();
foreach ($work['first'] ?? [] as $sql) {
    $pdo->prepare($sql)->execute();
}
print "holds\n";
usleep($work['wait'] * 1000);
foreach ($work['then'] as $sql) {
    $pdo->prepare($sql)->execute();
}
$pdo->commit();
print "done\n";
