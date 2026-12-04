<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\MediaManager\MediaManagerPathContext;
use App\MediaManager\MediaManagerPathContextChain;
use App\MediaManager\MediaManagerPathContexts;
use PHPUnit\Framework\TestCase;

/** The chain answers with the first adapter that owns the path, in module order. */
final class MediaManagerPathContextChainTest extends TestCase
{
    public function testTheFirstAdapterThatOwnsThePathAnswers(): void
    {
        $servarr = new MediaManagerPathContext('sonarr', 'Main', notifiesOnChanges: true);
        $fake = new MediaManagerPathContext('fakemanager', 'Fake', notifiesOnChanges: false);
        $chain = new MediaManagerPathContextChain(
            $this->owning(['/series/show' => $servarr]),
            $this->owning(['/series/show' => $fake, '/books/one' => $fake]),
        );

        self::assertSame($servarr, $chain->contextFor('/series/show'));
        self::assertSame($fake, $chain->contextFor('/books/one'));
        self::assertNull($chain->contextFor('/nowhere'));
    }

    public function testAChainWithNoAdapterOwnsNothing(): void
    {
        self::assertNull((new MediaManagerPathContextChain())->contextFor('/series/show'));
    }

    public function testEveryAdaptersLibraryPathsOfATypeAreJoined(): void
    {
        $contexts = [];
        foreach ([['/series', '/anime'], ['/series', '/books']] as $paths) {
            $adapter = self::createStub(MediaManagerPathContexts::class);
            $adapter->method('libraryPathsOf')->willReturnCallback(static fn(string $type): array => $type === 'sonarr' ? $paths : []);
            $contexts[] = $adapter;
        }
        $chain = new MediaManagerPathContextChain(...$contexts);

        self::assertSame(['/series', '/anime', '/books'], $chain->libraryPathsOf('sonarr'));
        self::assertSame([], $chain->libraryPathsOf('lidarr'));
    }

    /** @param array<string, MediaManagerPathContext> $owned */
    private function owning(array $owned): MediaManagerPathContexts
    {
        $contexts = self::createStub(MediaManagerPathContexts::class);
        $contexts->method('contextFor')->willReturnCallback(
            static fn(string $path): ?MediaManagerPathContext => $owned[$path] ?? null,
        );

        return $contexts;
    }
}
