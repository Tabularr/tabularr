<?php

declare(strict_types=1);

namespace Tests\Support\Temp;

use App\Core\Process\WindowsLongPath;
use App\Core\Utils\PathNormalizer;
use PHPUnit\Framework\Attributes\Group;

/**
 * Gives a test a Windows share path past MAX_PATH, through the administrative share
 * `//localhost/C$` standing in for a NAS.
 *
 * A test using it is skipped off Windows, for an account that cannot open the
 * administrative share, and on a PHP build that opens no long device spelling. The
 * development machine's non-thread-safe PHP is such a build, so these tests run under the
 * bundled thread-safe PHP: `~/.frankenphp/php.exe -n -d extension_dir=… -d extension=mbstring`.
 *
 * A test that reaches a long share path carries `#[Group('long-share-path')]`, which the gate
 * runs under the PHP that `GATE_LONG_PATH_PHP` names. {@see longShareFolder()} fails a test
 * without it before any skip, so a missing group shows under every PHP.
 */
trait ReachesLongSharePaths
{
    public const string LONG_SHARE_PATH_GROUP = 'long-share-path';

    /** A folder name of `$length` characters, so two of them carry a path past MAX_PATH. */
    protected static function longFolderName(string $letter, int $length = 120): string
    {
        return str_repeat($letter, $length);
    }

    /**
     * The administrative-share spelling of a local folder, which the test skips without.
     *
     * The folder must exist. Its long descendants are made locally, where PHP opens a long
     * drive-letter path itself, and reached through the share.
     */
    protected function shareSpellingOf(string $localFolder): string
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            self::markTestSkipped('A share path past MAX_PATH is Windows behavior.');
        }
        $local = PathNormalizer::toUnix($localFolder);
        $share = '//localhost/' . strtoupper($local[0]) . '$' . substr($local, 2);
        if (!is_dir($share)) {
            self::markTestSkipped('This account cannot open the administrative share that stands in for a NAS.');
        }

        return $share;
    }

    /**
     * Makes `$relative` locally under `$localRoot` and returns its share spelling, skipping a
     * PHP build that cannot open it there.
     */
    protected function longShareFolder(string $localRoot, string $relative): string
    {
        $this->assertInLongSharePathGroup();
        $share = $this->shareSpellingOf($localRoot) . '/' . $relative;
        $local = PathNormalizer::toUnix($localRoot) . '/' . $relative;
        if (!is_dir($local)) {
            mkdir($local, 0777, true);
        }
        if (!is_dir(WindowsLongPath::forPhp($share))) {
            self::markTestSkipped('This PHP build opens no long device spelling.');
        }

        return $share;
    }

    /**
     * Fails a test that reaches a long share path without the group the gate runs under the
     * bundled PHP, because the development PHP skips it and nothing else would run it. It runs
     * before any skip, so the failure shows on every platform.
     */
    private function assertInLongSharePathGroup(): void
    {
        $method = new \ReflectionMethod($this, $this->name());
        $attributes = [...$method->getAttributes(Group::class), ...$method->getDeclaringClass()->getAttributes(Group::class)];
        foreach ($attributes as $attribute) {
            if ($attribute->newInstance()->name() === self::LONG_SHARE_PATH_GROUP) {
                return;
            }
        }

        self::fail(sprintf(
            "%s reaches a long share path, so it needs #[Group('%s')], which the gate runs under the bundled PHP.",
            $this->name(),
            self::LONG_SHARE_PATH_GROUP,
        ));
    }

    /** Skips a PHP build that opens no long device spelling, and leaves nothing behind. */
    protected function requireLongShareSpelling(string $localRoot): void
    {
        $probe = self::longFolderName('p') . '/' . self::longFolderName('q');
        $this->longShareFolder($localRoot, $probe);
        rmdir(PathNormalizer::toUnix($localRoot) . '/' . $probe);
        rmdir(PathNormalizer::toUnix($localRoot) . '/' . self::longFolderName('p'));
    }
}
