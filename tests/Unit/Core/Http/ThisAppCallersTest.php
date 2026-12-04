<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Http;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Only the app's own probe of its workers may pass `this_app` to {@see \App\Core\Http\HttpClient}.
 *
 * The option lets a request reach this app's own port, which the destination policy refuses
 * for every target and connection. A second caller is a decision, so the tree is walked.
 */
final class ThisAppCallersTest extends TestCase
{
    /** @var list<string> */
    private const array ENTITLED = [
        'src/Scheduling/IdleMemoryReleaser.php',
        'src/Web/Setup/AppReachCheck.php',
    ];

    public function testOnlyTheEntitledCallersPassThisApp(): void
    {
        self::assertSame(self::ENTITLED, self::filesThatSetTheOption());
    }

    public function testTheTransportStillReadsTheOptionByThatName(): void
    {
        $client = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Core/Http/HttpClient.php');

        self::assertStringContainsString("\$options['this_app']", $client);
    }

    /** @return list<string> */
    private static function filesThatSetTheOption(): array
    {
        $root = dirname(__DIR__, 4) . '/src';
        $found = [];

        /** @var iterable<SplFileInfo> $files */
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }
            if (preg_match("/'this_app'\\s*=>/", (string) file_get_contents($file->getPathname())) !== 1) {
                continue;
            }
            $found[] = 'src/' . str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
        }
        sort($found);

        return $found;
    }
}
