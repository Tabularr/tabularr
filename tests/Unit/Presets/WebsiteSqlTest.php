<?php

declare(strict_types=1);

namespace Tests\Unit\Presets;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds the SQL of both websites to what MariaDB 11.8 takes, because the gate runs no database.
 *
 * The integration tests over MariaDB find the rest, and each kind here was one they found.
 */
final class WebsiteSqlTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    /** @return iterable<string, array{string, string}> */
    public static function mySqlOnly(): iterable
    {
        yield 'FOR SHARE, which MariaDB writes LOCK IN SHARE MODE' => ['/\bFOR\s+SHARE\b/i', 'FOR SHARE'];
        yield 'a row alias after INSERT' => ['/\)\s*AS\s+\w+\s+ON\s+DUPLICATE\s+KEY/i', 'a row alias after VALUES'];
        yield 'the operator ->>' => ['/->>\s*\'\$/', '->>'];
        yield 'cte_max_recursion_depth, which MariaDB names max_recursive_iterations' => ['/cte_max_recursion_depth/i', 'cte_max_recursion_depth'];
        yield 'a collation of MySQL 8' => ['/utf8mb4_0900_\w+/i', 'utf8mb4_0900'];
    }

    #[DataProvider('mySqlOnly')]
    public function testNoWebsiteWritesSqlThatOnlyMySqlTakes(string $pattern, string $name): void
    {
        $found = [];
        foreach (self::files() as $file) {
            if (preg_match($pattern, (string) file_get_contents($file)) === 1) {
                $found[] = substr($file, strlen(self::ROOT) + 1);
            }
        }

        self::assertSame([], $found, "MariaDB refuses {$name}.");
    }

    /**
     * Each website's connection turns autocommit on, and the preset website's turns MariaDB's refusal of a row
     * changed since the transaction's first read off, which lost downloads under load. The tests over MariaDB
     * hold what they do; this holds them where the gate runs no database.
     */
    public function testEachConnectionSetsWhatTheWorkExpects(): void
    {
        $presets  = (string) file_get_contents(self::ROOT . '/presets/src/Database/Database.php');
        $feedback = (string) file_get_contents(self::ROOT . '/feedback/src/Store/Database.php');

        self::assertMatchesRegularExpression("/SET SESSION sql_mode = [^\\n]*autocommit = 1 \\/\\*M!110602 , innodb_snapshot_isolation = OFF \\*\\/\"\\);/", $presets);
        self::assertMatchesRegularExpression('/SET SESSION sql_mode = [^\n]*autocommit = 1, /', $feedback);
    }

    /** @return list<string> */
    private static function files(): array
    {
        $files = [];
        foreach (['presets/src', 'presets/bin', 'presets/database', 'feedback/src', 'feedback/bin', 'feedback/public', 'feedback/database', 'tests/Integration/Presets', 'tests/Integration/Feedback', 'tests/Support/Presets', 'tests/Support/Feedback'] as $folder) {
            $all = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::ROOT . '/' . $folder, \FilesystemIterator::SKIP_DOTS));
            foreach ($all as $file) {
                if ($file instanceof \SplFileInfo && in_array($file->getExtension(), ['php', 'sql'], true)) {
                    $files[] = str_replace('\\', '/', $file->getPathname());
                }
            }
        }
        sort($files);

        return $files;
    }
}
