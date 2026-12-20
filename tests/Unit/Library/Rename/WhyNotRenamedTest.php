<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Core\Files\WritePolicy;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;
use App\Library\Rename\WhyNotRenamed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The causes a person can do something about have a sentence of their own, and another keeps the system's answer. */
final class WhyNotRenamedTest extends TestCase
{
    private const string PATH = '/nowhere/Show/a.mkv';

    #[DataProvider('answers')]
    public function testTheCauseIsNamedInWords(string $answer, string $expected): void
    {
        $failure = Result::fileSystemFailure('rename: rename failed on one filesystem: ' . self::PATH . ' to /nowhere/Show/b.mkv (rename(): ' . $answer . ').');

        self::assertSame(sprintf($expected, PathNormalizer::forDisplay(dirname(self::PATH))), WhyNotRenamed::of(self::PATH, $failure));
    }

    /** Tabularr's own refusal keeps its sentence, without the label of the move before it. */
    #[DataProvider('refusals')]
    public function testARefusalOfTabularrIsItsOwnSentence(string $refusal, string $expected): void
    {
        self::assertSame($expected, WhyNotRenamed::of(self::PATH, Result::fileSystemFailure('rename: ' . $refusal)));
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function refusals(): iterable
    {
        yield 'every library is read only' => [WritePolicy::GLOBAL_READ_ONLY_MESSAGE, WritePolicy::GLOBAL_READ_ONLY_MESSAGE];
        yield 'one library is read only' => [WritePolicy::LIBRARY_READ_ONLY_START . '/nowhere.', 'this library is read only: /nowhere.'];
        yield 'a library Tabularr cannot write' => [WritePolicy::NOT_WRITABLE_START . '/nowhere.', 'Tabularr cannot write to /nowhere.'];
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function answers(): iterable
    {
        yield 'no permission' => ['Permission denied', 'Tabularr has no permission to rename files in the folder %s'];
        yield 'no permission on Windows' => ['Access is denied (code: 5)', 'Tabularr has no permission to rename files in the folder %s'];
        yield 'a disk that became read only' => ['Read-only file system', 'the disk that holds the folder %s can only be read now'];
        yield 'a file another program holds open' => [
            'The process cannot access the file because it is being used by another process (code: 32)',
            'another program holds ' . PathNormalizer::forDisplay(self::PATH) . ' open',
        ];
        yield 'anything else' => [
            'Input/output error',
            PathNormalizer::forDisplay(self::PATH) . ' could not be renamed now. rename: rename failed on one filesystem: ' . self::PATH . ' to /nowhere/Show/b.mkv (rename(): Input/output error).',
        ];
    }
}
