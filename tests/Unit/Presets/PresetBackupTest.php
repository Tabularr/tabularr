<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PresetSite\Backup\Dump;
use PresetSite\Backup\WeeklyExport;
use PresetSite\Fetch\Fetcher;
use PresetSite\Fetch\OpenedDump;
use PresetSite\Fetch\Program;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Holds the script that fetches the preset website's backup: what it opens, what it refuses, and what it
 * deletes. SSH is a folder of the test.
 */
final class PresetBackupTest extends TestCase
{
    use CreatesTemporaryDirectories;

    /** 2026-12-15 12:00 UTC. */
    private const int NOW = 1_797_336_000;

    private string $host;

    private string $local;

    protected function setUp(): void
    {
        $this->host  = $this->createTemporaryDirectory('presets-remote');
        $this->local = $this->createTemporaryDirectory('presets-local');
        mkdir($this->host . '/backup');
        mkdir($this->host . '/export');
    }

    /** @return iterable<string, array{string, list<string|int|null>|null}> */
    public static function rows(): iterable
    {
        yield 'plain' => ["1, -2, NULL, 'a'", [1, -2, null, 'a']];
        yield 'empty' => ["'', ''", ['', '']];
        yield 'what is escaped' => ["'a\\'b''c\\\\', '\\n\\r\\0\\Z\\\"', '\\\\n'", ["a'b'c\\", "\n\r\0\x1A\"", '\\n']];
        yield 'what looks like SQL' => ["'), (1, \\'x\\');', 2", ["), (1, 'x');", 2]];
        yield 'any alphabet' => ["'Плекс 你好 🎬'", ['Плекс 你好 🎬']];
        yield 'no end' => ["'abc", null];
        yield 'an escape at the end' => ["'abc\\'", null];
        yield 'no comma' => ["'a' 'b'", null];
        yield 'a word' => ['CURRENT_USER()', null];
    }

    /**
     * @param list<string|int|null>|null $values
     */
    #[DataProvider('rows')]
    public function testEachValueIsReadAsItWas(string $sql, ?array $values): void
    {
        self::assertSame($values, OpenedDump::values($sql));
    }

    public function testALargeDrawingIsRead(): void
    {
        $html = str_repeat('<td class="x">\'a\' \\ b</td>' . "\n", 120_000);
        $sql  = "'" . strtr($html, ['\\' => '\\\\', "'" => "\\'", "\n" => '\\n']) . "', 3";
        self::assertSame([$html, 3], OpenedDump::values($sql));
    }

    public function testAWholeDumpIsFetchedAndOpened(): void
    {
        $this->dump('2026-12-13');
        $this->dump('2026-12-14');
        file_put_contents($this->host . '/backup/presets-2026-12-15.sql.gz.part', 'half');
        $end = $this->fetch();

        self::assertTrue($end->isGood, $end->says);
        self::assertStringContainsString('presets-2026-12-14.sql.gz, ', $end->says);
        self::assertStringContainsString('6 rows in 12 tables of version 4. Public presets: 1. The latest preset was sent at 2026-12-01 19:00:00 UTC.', $end->says);
        self::assertStringContainsString('The host holds no weekly export yet.', $end->says);
        self::assertSame(['presets-2026-12-14.sql.gz'], $this->kept());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function broken(): iterable
    {
        yield 'cut off' => ['-- Complete: 6 rows in 12 tables.', '', 'The dump has no end'];
        yield 'a row less' => ["INSERT INTO `people` (`github_id`, `login`) VALUES (2002, 'stranger');\n", '', 'holds “-- Complete: 5 rows'];
        yield 'another’s row' => ['VALUES (\'0123abcd\', 2002, 1, NULL)', 'VALUES (\'0123abcd\', 3003, 1, NULL)', 'Rows of presets that belong to no row of people: 1.'];
        yield 'no public version' => ['VALUES (\'0123abcd\', 2002, 1, NULL)', 'VALUES (\'0123abcd\', 2002, 7, NULL)', 'Public presets without an approved version: 1.'];
        yield 'a file that is none' => ['\'{\\"name\\": 1}\'', '\'{\'', 'The file of version 1 of 0123abcd is not JSON.'];
        yield 'a line that is none' => ['SET NAMES utf8mb4;', 'GRANT ALL ON *.* TO x;', 'The dump holds a line that cannot be read: GRANT ALL'];
        yield 'a session' => ['-- Complete: 6 rows in 12 tables.', "INSERT INTO `sessions` (`token_hash`) VALUES ('a');\n-- Complete: 7 rows in 12 tables.", 'The table sessions should be empty in a backup.'];
        yield 'a setting of the server' => ['SET NAMES utf8mb4;', 'SET GLOBAL general_log = 1;', 'The dump holds a line that cannot be read: SET GLOBAL'];
        yield 'a statement after a table' => [") ENGINE=InnoDB;\nDROP TABLE IF EXISTS `people`", ") ENGINE=InnoDB; GRANT ALL ON x.* TO y;\nDROP TABLE IF EXISTS `people`", 'The dump holds a line that cannot be read: CREATE TABLE'];
        yield 'a table of other rows' => [") ENGINE=InnoDB;\nDROP TABLE IF EXISTS `people`", ") ENGINE=InnoDB AS SELECT 1 AS preset;\nDROP TABLE IF EXISTS `people`", 'The dump holds a line that cannot be read: CREATE TABLE'];
        yield 'a column SQLite has no room for' => ['CREATE TABLE `drawings` (   `preset` char(8) NOT NULL,', 'CREATE TABLE `drawings` (   `preset` char(8) NOT NULL,   `preset` char(8) NOT NULL,', 'The dump holds a line that cannot be read: CREATE TABLE'];
        yield 'what commands a terminal' => ['SET NAMES utf8mb4;', "\x1B]0;owned\x07\x1B[2J", 'The dump holds a line that cannot be read: ?]0;owned??[2J'];
        yield 'what commands a terminal at its end' => ['-- Complete: 6 rows in 12 tables.', "-- Complete: \x1B[2J", 'The dump holds a line that cannot be read: -- Complete: ?[2J'];
        yield 'no table' => ["CREATE TABLE `drawings` (   `preset` char(8) NOT NULL,   PRIMARY KEY (`preset`) ) ENGINE=InnoDB;\n", '', 'holds “-- Complete: 6 rows in 11 tables'];
    }

    #[DataProvider('broken')]
    public function testABrokenDumpIsRefusedAndNotKept(string $find, string $put, string $problem): void
    {
        $this->dump('2026-12-14', $find, $put);
        $end = $this->fetch();
        self::assertFalse($end->isGood);
        self::assertStringContainsString($problem, $end->says);
        self::assertSame([], $this->kept());
    }

    public function testAColumnMayHaveAWordOfTheLanguageAsItsName(): void
    {
        $this->dump('2026-12-14', '`decisions` (   `id` varchar(60) NOT NULL,', '`decisions` (   `group` varchar(60) NOT NULL,   `id` varchar(60) NOT NULL,');
        self::assertTrue($this->fetch()->isGood);
    }

    public function testNoMoreIsReadThanABackupHolds(): void
    {
        $this->dump('2026-12-14');
        $file = $this->host . '/backup/presets-2026-12-14.sql.gz';
        self::assertInstanceOf(OpenedDump::class, OpenedDump::open($file, 2_000, 10_000, 1_000));
        foreach ([[100, 10_000, 1_000], [2_000, 1_000, 1_000], [2_000, 10_000, 100]] as [$line, $text, $kept]) {
            self::assertSame('The dump holds more than a backup can.', OpenedDump::open($file, $line, $text, $kept));
        }
        // A small file that is one endless line.
        file_put_contents($file, gzencode(str_repeat('-', 40_000_000)));
        self::assertLessThan(100_000, filesize($file));
        $end = $this->fetch();
        self::assertStringContainsString('The dump holds more than a backup can.', $end->says);
        self::assertSame([], $this->kept());
    }

    public function testManyProblemsAreNotAllNamed(): void
    {
        $row = static fn(int $number): string => "INSERT INTO `versions` (`preset`, `number`, `state`, `json`, `sent_at`) VALUES ('0123abcd', {$number}, 'x\x1B[2J', '{', '2026-12-01 19:00:00');\n";
        $this->dump('2026-12-14', "SET FOREIGN_KEY_CHECKS = 1;\n-- Complete: 6 rows", implode('', array_map($row, range(100, 199))) . "SET FOREIGN_KEY_CHECKS = 1;\n-- Complete: 106 rows");
        $end = $this->fetch();
        self::assertSame(20, substr_count($end->says, 'is not JSON.'));
        self::assertStringContainsString('And perhaps more.', $end->says);
    }

    public function testADayThatHasNotComeIsNoBackup(): void
    {
        $this->dump('2026-12-14');
        $this->dump('9999-12-31');
        $end = $this->fetch();
        self::assertStringContainsString('presets-2026-12-14.sql.gz, ', $end->says);
        self::assertSame(['presets-2026-12-14.sql.gz'], $this->kept());
    }

    public function testOnlyItsOwnHalfCopiesAreDeleted(): void
    {
        $this->dump('2026-12-14');
        foreach (['film.part', 'presets-2026-12-01.sql.gz.part'] as $name) {
            file_put_contents($this->local . '/' . $name, 'half');
        }
        $this->fetch();
        self::assertSame(['film.part', 'presets-2026-12-14.sql.gz'], $this->kept());
    }

    public function testAProgramsAnswerEndsWhereItMay(): void
    {
        $long = [PHP_BINARY, '-r', 'print str_repeat("a", 300000);'];
        self::assertSame(['code' => 0, 'output' => str_repeat('a', 300_000)], Program::run($long, 300_000));
        self::assertSame(['code' => 1, 'output' => ''], Program::run($long, 299_999));
        self::assertSame(['code' => 0, 'output' => ''], Program::run($long, 300_000, $this->local . '/answer'));
        self::assertSame(300_000, filesize($this->local . '/answer'));
        self::assertSame(1, Program::run($long, 100, $this->local . '/answer')['code']);
        self::assertLessThanOrEqual(100, filesize($this->local . '/answer'));
        self::assertSame(7, Program::run([PHP_BINARY, '-r', 'exit(7);'], 10)['code']);
        self::assertSame(1, Program::run($long, 300_000, $this->local . '/no/folder')['code']);
    }

    public function testAnOldBackupFailsTheFetch(): void
    {
        $this->dump('2026-12-12');
        $end = $this->fetch();
        self::assertFalse($end->isGood);
        self::assertStringContainsString('It is 3 days old, so the host\'s nightly job does not run.', $end->says);
        $this->dump('2026-12-13');
        self::assertTrue($this->fetch()->isGood);
    }

    public function testAHostWithoutABackupFailsTheFetch(): void
    {
        self::assertFalse($this->fetch()->isGood);
        $this->dump('2026-12-14');
        $silent = (new Fetcher('u1@host.example', 22, 'private', $this->local, static fn(array $command): array => ['code' => 255, 'output' => ''], self::NOW))->run();
        self::assertSame([false, 'The host holds no backup, or it did not answer.'], [$silent->isGood, explode("\n", $silent->says)[0]]);
    }

    public function testACopyIsDeletedAfterFourWeeksAndTheLastOneStays(): void
    {
        foreach (['2026-11-15', '2026-11-16', '2026-11-17'] as $day) {
            file_put_contents($this->local . "/presets-{$day}.sql.gz", 'x');
            mkdir($this->local . "/presets-{$day}/filter", recursive: true);
            file_put_contents($this->local . "/presets-{$day}/filter/a.json", 'x');
        }
        file_put_contents($this->local . '/notes.txt', 'mine');
        $this->fetch();
        self::assertSame(['notes.txt', 'presets-2026-11-17', 'presets-2026-11-17.sql.gz'], $this->kept(), 'A host that does not answer took the last copy with it, or a copy of four weeks stayed.');
        self::assertSame(28, Fetcher::DAYS);

        $this->dump('2026-12-14');
        file_put_contents($this->local . '/presets-2026-11-18.sql.gz', 'x');
        self::assertStringContainsString('presets-2026-11-17.sql.gz was deleted, because it is 28 days old.', $this->fetch()->says);
        self::assertSame(['notes.txt', 'presets-2026-11-17', 'presets-2026-11-18.sql.gz', 'presets-2026-12-14.sql.gz'], $this->kept(), 'A copy of 27 days was deleted, or the last export.');
    }

    public function testAnExportIsHeldToItsList(): void
    {
        $this->dump('2026-12-14');
        $file = '{"a": 1}';
        $good = ['file' => 'filter/0123abcd-a.json', 'bytes' => 8, 'sha256' => hash('sha256', $file)];
        $this->export('2026-12-13', [$good], $file);
        // What the list does not name stays on the host.
        file_put_contents($this->host . '/export/presets-2026-12-13/index.html', 'x');
        mkdir($this->host . '/export/presets-2026-12-13/.github');
        $end = $this->fetch();
        self::assertTrue($end->isGood, $end->says);
        self::assertStringContainsString('presets-2026-12-13 was fetched. Presets: 1.', $end->says);
        $folder = $this->local . '/presets-2026-12-13';
        self::assertSame(['README.md', 'filter', 'presets.json'], array_values(array_diff(scandir($folder) ?: [], ['.', '..'])));
        self::assertSame(['0123abcd-a.json'], array_values(array_diff(scandir($folder . '/filter') ?: [], ['.', '..'])));
        self::assertSame($file, file_get_contents($folder . '/filter/0123abcd-a.json'));
        self::assertStringContainsString('Every one is public on https://presets.tabularr.com.', (string) file_get_contents($folder . '/README.md'));

        foreach ([
            'lacks a file of its list, or holds another one.' => [['sha256' => hash('sha256', 'other')], ['bytes' => 7], ['bytes' => 9], ['file' => 'filter/ffffffff-a.json']],
            'has no list that can be used.'                   => [['file' => '../../x.json'], ['file' => 'filter/0123abcd-a.json:x'], ['file' => 'other/0123abcd-a.json'], ['bytes' => 200_000], ['bytes' => '8'], ['sha256' => null]],
        ] as $says => $changes) {
            foreach ($changes as $change) {
                $this->export('2026-12-14', [$change + $good], $file);
                self::assertStringContainsString($says, $this->fetch()->says, json_encode($change, JSON_THROW_ON_ERROR));
                self::assertDirectoryDoesNotExist($this->local . '/presets-2026-12-14');
                self::assertDirectoryDoesNotExist($this->local . '/presets-2026-12-14.part');
            }
        }
        $this->export('2026-12-14', [$good, $good], $file);
        self::assertStringContainsString('has no list that can be used.', $this->fetch()->says, 'One file is named twice.');
    }

    public function testALargeExportIsFetchedInParts(): void
    {
        $this->dump('2026-12-14');
        $rows = [];
        foreach (range(1, 450) as $number) {
            $name   = sprintf('filter/%08x-a.json', $number);
            $rows[] = ['file' => $name, 'bytes' => strlen("{{$number}}"), 'sha256' => hash('sha256', "{{$number}}")];
        }
        $this->export('2026-12-13', $rows, 'x');
        foreach (range(1, 450) as $number) {
            file_put_contents($this->host . sprintf('/export/presets-2026-12-13/filter/%08x-a.json', $number), "{{$number}}");
        }
        $end = $this->fetch();
        self::assertStringContainsString('Presets: 450.', $end->says);
        self::assertSame('{450}', file_get_contents($this->local . '/presets-2026-12-13/filter/000001c2-a.json'));
    }

    /** @return iterable<string, array{string, string}> */
    public static function hosts(): iterable
    {
        yield 'an option' => ['-oProxyCommand=x', 'private'];
        yield 'no user' => ['host.example', 'private'];
        yield 'an option as the host' => ['u1@-oProxyCommand=x', 'private'];
        yield 'a command in the folder' => ['u1@host.example', 'private; rm -rf x'];
        yield 'a space in the folder' => ['u1@host.example', 'a b'];
    }

    #[DataProvider('hosts')]
    public function testNoWordOfTheCommandLineBecomesACommand(string $host, string $remote): void
    {
        $asked = [];
        $end   = (new Fetcher($host, 22, $remote, $this->local, static function (array $command) use (&$asked): array {
            $asked[] = $command;

            return ['code' => 0, 'output' => ''];
        }, self::NOW))->run();
        self::assertFalse($end->isGood);
        self::assertSame([], $asked);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function written(): iterable
    {
        yield 'whole' => [(string) gzencode("-- a\n-- Complete: 12 rows in 3 tables.\n"), true];
        yield 'whole and long' => [(string) gzencode(str_repeat("INSERT;\n", 400_000) . "-- Complete: 12 rows in 3 tables.\n"), true];
        yield 'nothing, as of a full disk' => ['', false];
        yield 'cut off' => [substr((string) gzencode(random_bytes(60_000) . "\n-- Complete: 12 rows in 3 tables.\n"), 0, 40_000), false];
        yield 'without its end' => [(string) gzencode("-- a\nINSERT;\n"), false];
        yield 'with a half end' => [(string) gzencode("-- a\n-- Complete: 12 rows"), false];
        yield 'with more after its end' => [(string) gzencode("-- a\n-- Complete: 12 rows in 3 tables.\nINSERT;\n"), false];
        yield 'no such file' => ['-', false];
    }

    #[DataProvider('written')]
    public function testADumpIsOneOnlyWhenItCanBeReadToItsEnd(string $bytes, bool $isWhole): void
    {
        $file = $this->local . '/presets-2026-12-14.sql.gz';
        if ($bytes !== '-') {
            file_put_contents($file, $bytes);
        }
        self::assertSame($isWhole, Dump::isWhole($file));
    }

    public function testTheNamesOfTheCopies(): void
    {
        self::assertSame(1, preg_match(Dump::NAME, 'presets-2026-12-14.sql.gz'));
        foreach (['presets-2026-12-14.sql.gz.part', 'x-presets-2026-12-14.sql.gz', 'presets-2026-12-14.sql', "presets-2026-12-14.sql.gz\n"] as $name) {
            self::assertSame(0, preg_match(Dump::NAME, $name), $name);
        }
        self::assertSame(0, preg_match(WeeklyExport::NAME, 'presets-2026-12-14.part'));
        self::assertSame('2026-12-14', Dump::day('presets-2026-12-14.sql.gz'));
    }

    /** Fetches with the host played by the folder of the test. */
    private function fetch(): \PresetSite\Backup\Outcome
    {
        $run = function (array $command, int $most, string $file = ''): array {
            self::assertSame(['ssh', '-p', '65002', '-o', 'BatchMode=yes', 'u1@host.example'], array_slice($command, 0, 6));
            self::assertIsString($command[6] ?? null);
            self::assertCount(7, $command);
            self::assertSame(1, preg_match('~^(?:ls -1 domains/x/private/(backup|export)|cat domains/x/private/(backup/presets-[\d-]+\.sql\.gz)|cd domains/x/private/(export/presets-[\d-]+) && cat ((?:[a-z./0-9-]+ ?)+))$~D', $command[6], $m, PREG_UNMATCHED_AS_NULL), $command[6]);
            $answer = '';
            foreach (($m[4] ?? null) === null ? array_filter([$m[2] ?? null]) : array_map(static fn(string $name): string => $m[3] . '/' . $name, explode(' ', $m[4])) as $name) {
                if (!is_file($this->host . '/' . $name)) {
                    return ['code' => 1, 'output' => ''];
                }
                $answer .= file_get_contents($this->host . '/' . $name);
            }
            $answer = ($m[1] ?? null) === null ? $answer : implode("\r\n", array_diff(scandir($this->host . '/' . $m[1]) ?: [], ['.', '..'])) . "\n";
            if (strlen($answer) > $most) {
                return ['code' => 1, 'output' => ''];
            }
            if ($file !== '') {
                file_put_contents($file, $answer);
            }

            return ['code' => 0, 'output' => $file === '' ? $answer : ''];
        };

        return (new Fetcher('u1@host.example', 65_002, 'domains/x/private', $this->local, $run, self::NOW))->run();
    }

    /** @return list<string> */
    private function kept(): array
    {
        return array_values(array_diff(scandir($this->local) ?: [], ['.', '..']));
    }

    /**
     * @param list<array<string, string|int|null>> $rows
     */
    private function export(string $day, array $rows, string $file): void
    {
        $folder = $this->host . '/export/presets-' . $day;
        if (!is_dir($folder . '/filter')) {
            mkdir($folder . '/filter', recursive: true);
        }
        file_put_contents($folder . '/filter/0123abcd-a.json', $file);
        file_put_contents($folder . '/presets.json', json_encode(['presets' => $rows], JSON_THROW_ON_ERROR));
    }

    /** Writes a dump as the website writes one, with a part of it replaced. */
    private function dump(string $day, string $find = '', string $put = ''): void
    {
        $table = static fn(string $name, string $columns): string => "DROP TABLE IF EXISTS `{$name}`;\nCREATE TABLE `{$name}` (   " . implode(',   ', array_map(static fn(string $column): string => "`{$column}` varchar(60) NOT NULL", explode(' ', $columns))) . ",   PRIMARY KEY (`x`),   KEY `y` (`y`),   CONSTRAINT `z` FOREIGN KEY (`y`) REFERENCES `people` (`github_id`) ) ENGINE=InnoDB;\n";
        $text  = "-- presets.tabularr.com, {$day} 03:10:00 UTC.\nSET NAMES utf8mb4;\nSET FOREIGN_KEY_CHECKS = 0;\n"
            . $table('release_results', 'preset') . $table('person_downloads', 'person') . $table('totals', 'community') . $table('reports', 'community')
            . $table('decisions', 'id person')
            . "CREATE TABLE `drawings` (   `preset` char(8) NOT NULL,   PRIMARY KEY (`preset`) ) ENGINE=InnoDB;\n"
            . $table('people', 'github_id login') . "INSERT INTO `people` (`github_id`, `login`) VALUES (2002, 'stranger');\n"
            . $table('presets', 'id author public_number hidden_at') . "INSERT INTO `presets` (`id`, `author`, `public_number`, `hidden_at`) VALUES ('0123abcd', 2002, 1, NULL);\n"
            . $table('ratings', 'person community') . "INSERT INTO `ratings` (`person`, `community`) VALUES (2002, NULL);\n"
            . $table('schema_versions', 'version') . "INSERT INTO `schema_versions` (`version`) VALUES (3);\nINSERT INTO `schema_versions` (`version`) VALUES (4);\n"
            . $table('sessions', 'token_hash')
            . $table('versions', 'preset number state json sent_at') . "INSERT INTO `versions` (`preset`, `number`, `state`, `json`, `sent_at`) VALUES ('0123abcd', 1, 'approved', '{\\\"name\\\": 1}', '2026-12-01 19:00:00');\n"
            . "SET FOREIGN_KEY_CHECKS = 1;\n-- Complete: 6 rows in 12 tables.\n";
        if ($find !== '') {
            self::assertStringContainsString($find, $text, 'This test breaks nothing.');
            $text = str_replace($find, $put, $text);
        }
        file_put_contents($this->host . "/backup/presets-{$day}.sql.gz", gzencode($text));
    }
}
