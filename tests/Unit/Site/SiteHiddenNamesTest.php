<?php

declare(strict_types=1);

namespace Tests\Unit\Site;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Holds both websites' `.htaccess` to refusing every hidden name but `/.well-known/`, which a
 * certificate renewal reads.
 *
 * Apache matches a rule against the path without its first slash, with PCRE, as this test does.
 */
final class SiteHiddenNamesTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../..';

    private const array FILES = ['site/public/.htaccess', 'presets/public/.htaccess'];

    /** @var array<string, bool> Each path, and whether it is refused. */
    private const array PATHS = [
        '.htaccess'                           => true,
        '.git/config'                         => true,
        '.env'                                => true,
        '.well-known-not'                     => true,
        '.well-knownx/a'                      => true,
        '.Well-Known/a'                       => true,
        'assets/.hidden'                      => true,
        'a/.well-known/b'                     => true,
        '.well-known/.hidden'                 => true,
        '.well-known/acme-challenge/.git/x'   => true,
        '.well-known/../.env'                 => true,
        '.well-known'                         => false,
        '.well-known/'                        => false,
        '.well-known/acme-challenge/Ab-_9.x'  => false,
        ''                                    => false,
        'index.php'                           => false,
        'assets/site.css'                     => false,
        'assets/fonts/IBMPlexMono-Medium.x2'  => false,
    ];

    /** @return iterable<string, array{string}> */
    public static function files(): iterable
    {
        foreach (self::FILES as $file) {
            yield $file => [$file];
        }
    }

    #[DataProvider('files')]
    public function testEveryHiddenNameButOneFolderIsRefused(string $file): void
    {
        $source = (string) file_get_contents(self::ROOT . '/' . $file);
        self::assertGreaterThan(0, preg_match_all('~^\s*RewriteRule (\S+) - \[F\]$~m', $source, $rules), "{$file} refuses nothing.");
        self::assertLessThan(strpos($source, 'RewriteRule ^ index.php'), strrpos($source, '[F]'), 'A refusal after the front controller refuses nothing.');

        $refused = [];
        foreach (array_keys(self::PATHS) as $path) {
            $refused[$path] = array_any($rules[1], static fn(string $rule): bool => preg_match('~' . $rule . '~', (string) $path) === 1);
        }

        self::assertSame(self::PATHS, $refused);
    }
}
