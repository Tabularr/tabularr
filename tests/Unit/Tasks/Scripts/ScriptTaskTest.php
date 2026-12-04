<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Tasks\Scripts\ScriptTask;
use App\Tasks\Scripts\ScriptTaskState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Whether a row's latest answer describes its file as the file reads now. */
final class ScriptTaskTest extends TestCase
{
    /** @return iterable<string, array{ScriptTaskState, string|null, string|null, string|null, bool}> */
    public static function answers(): iterable
    {
        yield 'the fingerprint it was checked at' => [ScriptTaskState::New, 'aa', null, 'aa', true];
        yield 'another fingerprint' => [ScriptTaskState::On, 'aa', null, 'bb', false];
        yield 'unreadable, answered as unreadable' => [ScriptTaskState::Failed, null, 'Could not read it.', null, true];
        yield 'unreadable, answered while readable' => [ScriptTaskState::New, 'aa', null, null, false];
        yield 'readable again after an unreadable answer' => [ScriptTaskState::Failed, null, 'Could not read it.', 'aa', false];
        yield 'a Missing row whose file is back' => [ScriptTaskState::Missing, 'aa', null, 'aa', false];
        yield 'no answer at all' => [ScriptTaskState::New, null, null, null, false];
    }

    #[DataProvider('answers')]
    public function testAnswers(ScriptTaskState $state, ?string $probeSha256, ?string $probeError, ?string $sha256, bool $expected): void
    {
        $row = new ScriptTask(
            id: 1,
            fileName: 'FindSampleFiles.php',
            taskKey: '5d117bce',
            state: $state,
            approvedSha256: null,
            approvedDefinition: null,
            approvedAt: null,
            probeSha256: $probeSha256,
            probeDefinition: null,
            probeError: $probeError,
            probedAt: '2026-11-03 10:00:00',
            stateBeforeMissing: null,
            stateChangedAt: '2026-11-03 10:00:00',
            createdAt: '2026-11-03 10:00:00',
        );

        self::assertSame($expected, $row->answers($sha256));
    }
}
