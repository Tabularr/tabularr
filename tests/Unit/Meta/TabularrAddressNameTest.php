<?php

declare(strict_types=1);

namespace Tests\Unit\Meta;

use App\Core\AppAddress;
use App\Core\Utils\NameMark;
use App\Web\Config\SettingsSearchKeywords;
use PHPUnit\Framework\TestCase;

/**
 * The setting `server.app_address` is called Tabularr Address wherever a person reads it.
 *
 * Its stored key and the `AppAddress` class keep their names. The settings search keeps the old
 * name as a keyword, so a reader who learned it still finds the setting. Released notes keep
 * the words they shipped with.
 */
final class TabularrAddressNameTest extends TestCase
{
    private const string REPO_ROOT = __DIR__ . '/../../..';

    /** A space, or a line break with the comment marker of the next line. */
    private const string GAP = '(?:[ \t]+|[ \t]*\R[ \t]*(?:\*|\/\/|#|>)?[ \t]*)';

    /** The folders and files read, each to the extensions read in it. */
    private const array TREES = [
        'api'           => ['json', 'yaml'],
        'docs'          => ['md'],
        'site/content'  => ['md'],
        'site/data'     => ['json'],
        'site/shots'    => ['mjs'],
        'src'           => ['php'],
        'web/assets'    => ['js', 'css'],
        'tests/js'      => ['js'],
        'SECURITY.md'   => ['md'],
        'README.md'     => ['md'],
    ];

    /** Released history, and the keyword list that keeps the old name findable. */
    private const array SKIPPED = ['site/content/changelog/', 'src/Web/Config/SettingsSearchKeywords.php'];

    /** The trees hold about 3,500 files, so a shorter list means the test is not reading them. */
    private const int FILE_FLOOR = 1500;

    public function testNoFileCallsTheSettingAppAddress(): void
    {
        $read = 0;
        $offenders = [];
        foreach ($this->files() as $file) {
            $read++;
            foreach (self::hitsIn((string) file_get_contents(self::REPO_ROOT . '/' . $file)) as $hit) {
                $offenders[] = $file . ':' . $hit;
            }
        }

        self::assertGreaterThan(self::FILE_FLOOR, $read);
        self::assertSame([], $offenders, "Write Tabularr Address:\n  " . implode("\n  ", $offenders));
    }

    /** Each planted spelling is found, and the key, the class, and the new name are not. */
    public function testThePatternFindsTheOldNameAndNoCurrentOne(): void
    {
        foreach (['App Address', 'app address', "App\n * Address", 'App address is blank', '<strong>App Address</strong>'] as $planted) {
            self::assertCount(1, self::hitsIn($planted), $planted);
        }
        foreach (['Tabularr Address', 'server.app_address', 'AppAddress::KEY', '$appAddress', 'setup-app-address', 'the app addresses every column'] as $current) {
            self::assertSame([], self::hitsIn($current), $current);
        }
    }

    /** The settings search keeps the old name, so a reader who learned it finds the setting. */
    public function testTheSearchKeepsTheOldNameAsAKeyword(): void
    {
        self::assertContains('app address', SettingsSearchKeywords::KEYWORDS['general'][AppAddress::KEY]);
    }

    /** The messages that refuse a value name the setting. */
    public function testTheRefusalsNameTabularrAddress(): void
    {
        self::assertSame(NameMark::fromStars('*Tabularr Address* must start with http:// or https:// and name a host.'), AppAddress::problem('tabularr.lan'));
        self::assertSame(NameMark::fromStars('*Tabularr Address* takes no user name, query, or fragment.'), AppAddress::problem('http://tabularr.lan/?a=1'));
    }

    /** @return list<string> */
    private static function hitsIn(string $text): array
    {
        $hits = [];
        preg_match_all('/\bApp' . self::GAP . 'Address(?!es)\b/i', $text, $matches, PREG_OFFSET_CAPTURE);
        foreach ($matches[0] as [$found, $offset]) {
            $hits[] = (substr_count($text, "\n", 0, (int) $offset) + 1) . ': ' . preg_replace('/\s+/', ' ', $found);
        }

        return $hits;
    }

    /** @return \Generator<string> */
    private function files(): \Generator
    {
        foreach (self::TREES as $tree => $extensions) {
            $root = self::REPO_ROOT . '/' . $tree;
            if (is_file($root)) {
                yield $tree;
                continue;
            }
            /** @var \SplFileInfo $info */
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS)) as $info) {
                $file = $tree . str_replace('\\', '/', substr($info->getPathname(), strlen($root)));
                if (!in_array($info->getExtension(), $extensions, true)
                    || array_any(self::SKIPPED, static fn(string $skipped): bool => str_starts_with($file, $skipped))) {
                    continue;
                }
                yield $file;
            }
        }
    }
}
