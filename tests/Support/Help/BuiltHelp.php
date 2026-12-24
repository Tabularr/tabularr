<?php

declare(strict_types=1);

namespace Tests\Support\Help;

use PHPUnit\Framework\Assert;
use Tests\Support\Temp\TemporaryDirectory;

require_once dirname(__DIR__, 3) . '/tools/build-help-core.php';

/**
 * The help pages built from the website's sources, once in a process.
 *
 * The build reads and checks every page, which takes seconds, and a test that only opens a page
 * leaves the build as it was. A test that writes into it asks for a build of its own by a name.
 */
final class BuiltHelp
{
    private const string SITE = __DIR__ . '/../../../site';

    /** @var array<string, string> the folder of each build, by who asked for it */
    private static array $folders = [];

    public static function folder(string $for = 'reading'): string
    {
        if (!isset(self::$folders[$for])) {
            $folder = TemporaryDirectory::create('built-help');
            Assert::assertSame([], \HelpBuild::build(self::SITE, $folder)['problems']);
            self::$folders[$for] = $folder;
        }

        return self::$folders[$for];
    }
}
