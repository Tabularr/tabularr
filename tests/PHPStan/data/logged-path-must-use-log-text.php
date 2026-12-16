<?php

declare(strict_types=1);

namespace Tests\PHPStan\data;

use App\Core\Logging\BootError;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

final class PlainPathMessages
{
    private string $lockDirectory = '';

    public function __construct(private readonly LoggerInterface $logger) {}

    public function concatenated(string $path): void
    {
        $this->logger->warning('Could not read ' . $path, LogCategory::forClass(self::class));
    }

    public function throughSprintf(string $titleFolder): void
    {
        $this->logger->info(\sprintf('Moved %s.', $titleFolder));
    }

    public function interpolated(string $directory): void
    {
        $this->logger->notice("Skipped $directory");
    }

    public function aProperty(): Result
    {
        return Result::fileSystemFailure('Locked under ' . $this->lockDirectory);
    }

    public function dirnameOfAnything(string $destination): Result
    {
        return Result::fileSystemFailure('Could not create ' . \dirname($destination));
    }

    /** @param list<string> $folders */
    public function aJoinedList(array $folders): void
    {
        $this->logger->debug('Searching ' . \implode(', ', $folders));
    }

    /** @param array{path: string} $row */
    public function anArrayKey(array $row): Result
    {
        return Result::success('Read ' . $row['path'], LogLevel::Debug);
    }

    public function aSuccessMessageAfterItsValue(string $file_path): Result
    {
        return Result::successWithInt(1, 'Wrote ' . \rtrim($file_path, '/'));
    }

    public function aGetter(\SplFileInfo $file): void
    {
        $this->logger->error('Unreadable: ' . $file->getPathname());
    }

    public function forDisplayAlone(string $path): void
    {
        $this->logger->info('Shown as ' . PathNormalizer::forDisplay($path));
    }

    public function namedMessageArgument(string $path): void
    {
        $this->logger->info(category: 'x', message: 'At ' . $path);
    }

    public function oneOfTwoPaths(string $sourcePath, string $targetPath): void
    {
        $this->logger->info('Moved ' . LogText::path($sourcePath) . ' to ' . $targetPath);
    }

    public function aStartLog(string $path): void
    {
        BootError::log($path . ' did not answer.', 'index', 'WARNING');
    }
}

final class PathMessagesThatPass
{
    public function __construct(private readonly LoggerInterface $logger) {}

    public function throughLogText(string $path, string $titleFolder): void
    {
        $this->logger->warning(\sprintf('Moved %s to %s.', LogText::path($path), LogText::path(\dirname($titleFolder))));
    }

    /** @param list<string> $folders */
    public function aJoinedListThroughLogText(array $folders): void
    {
        $this->logger->debug('Searching ' . \implode(', ', \array_map(LogText::path(...), $folders)));
    }

    /** A name is not a path, and a count named for paths is a number. */
    public function namesAndCounts(string $path, int $removedDirs): Result
    {
        return Result::success(LogText::name(\basename($path)) . ' and ' . $removedDirs . ' folders', LogLevel::Debug);
    }

    /** The value of a Result is not its message. */
    public function aValueThatIsAPath(string $path): Result
    {
        return Result::successWithString($path, 'Found it.');
    }

    /** A logger's category or a call that is no log is not read. */
    public function notAMessage(string $path): string
    {
        $this->logger->info('Done.', LogCategory::forClass(self::class));

        return 'At ' . $path;
    }

    public function anXpathIsNoPath(string $xpath): void
    {
        $this->logger->debug('Query ' . $xpath);
    }
}
