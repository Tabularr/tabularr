<?php

declare(strict_types=1);

namespace Tests\Unit\MediaInfo\Worker;

use App\MediaInfo\Worker\MediaInfoReadCommand;
use FilesystemIterator;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/** Every class that builds a mediainfo command asks first whether the file is one to give it. */
final class MediaInfoRefusalCoverageTest extends TestCase
{
    /** Builds the command the pool runs, and the pool asks. */
    private const array ASKED_BY_THE_POOL = [MediaInfoReadCommand::class];

    public function testEveryClassThatBuildsAMediaInfoCommandAsksFirst(): void
    {
        $source = dirname(__DIR__, 4) . '/src';
        $builders = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS)) as $file) {
            self::assertInstanceOf(SplFileInfo::class, $file);
            $path = str_replace('\\', '/', $file->getPathname());
            $code = str_ends_with($path, '.php') ? (string) file_get_contents($path) : '';
            if (preg_match('/->(?:path|command|commandLine)\(ExternalTool::MediaInfo\)/', $code) !== 1) {
                continue;
            }
            $class = 'App\\' . str_replace('/', '\\', substr($path, strlen(str_replace('\\', '/', $source)) + 1, -4));
            $builders[] = $class;
            if (!in_array($class, self::ASKED_BY_THE_POOL, true)) {
                self::assertMatchesRegularExpression(
                    '/MediaFileReferences::reasonOn\(|->refusal\(/',
                    $code,
                    $class . ' runs mediainfo without asking MediaFileReferences whether the file names others.',
                );
            }
        }

        self::assertContains(MediaInfoReadCommand::class, $builders, 'The search found no command, so it proves nothing.');
        self::assertGreaterThan(3, count($builders));
    }
}
