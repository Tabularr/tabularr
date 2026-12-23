<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Servarr\Sync;

use App\Config\SettingsRegistry;
use App\Connections\Servarr\Sync\ServarrFilesOnDisk;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Utils\Cast;
use PHPUnit\Framework\TestCase;

/** What the disk says of files that matched nothing, and how few of them it is asked about. */
final class ServarrFilesOnDiskTest extends TestCase
{
    /** @var list<string> */
    private array $asked = [];

    public function testTheFirstFileFoundAnswersForAll(): void
    {
        $files = array_map(static fn(int $n): array => ['/tv/' . $n . '.mkv', '/other/' . $n . '.mkv'], range(1, 5000));

        self::assertTrue($this->check(static fn(string $path): bool => $path === '/other/2.mkv')->anyIsThere($files));
        self::assertCount(50, $this->asked, 'one small question, of 5,000 files');
    }

    public function testNoneThereAsksAboutNoMoreFilesThanTheLimit(): void
    {
        $files = array_map(static fn(int $n): array => ['/tv/' . $n . '.mkv'], range(1, SettingsRegistry::SERVARR_DISK_CHECK_FILES + 500));

        self::assertFalse($this->check(static fn(): bool => false)->anyIsThere($files));
        self::assertCount(SettingsRegistry::SERVARR_DISK_CHECK_FILES, $this->asked);
        self::assertFalse($this->check(static fn(): bool => false)->anyIsThere([]));
    }

    /** A disk that does not answer about one file says nothing of the mapping, unless another file is found. */
    public function testAFileTheDiskGaveNoAnswerForIsNamed(): void
    {
        $silent = static fn(string $path): ?bool => $path === '/tv/a.mkv' ? null : false;
        self::assertSame('/tv/a.mkv', $this->check($silent)->anyIsThere([['/tv/x.mkv'], ['/tv/a.mkv']]));
        self::assertTrue($this->check(static fn(string $path): ?bool => $path === '/tv/a.mkv' ? null : true)->anyIsThere([['/tv/a.mkv'], ['/tv/b.mkv']]));
    }

    /** @param \Closure(string): ?bool $answer null for no answer */
    private function check(\Closure $answer): ServarrFilesOnDisk
    {
        $this->asked = [];
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('ask')->willReturnCallback(function (array $questions) use ($answer): array {
            $paths = array_map(Cast::toString(...), array_column($questions, 1));
            array_push($this->asked, ...$paths);

            return array_filter(array_map($answer, $paths), static fn(?bool $said): bool => $said !== null);
        });

        return new ServarrFilesOnDisk($guard);
    }
}
