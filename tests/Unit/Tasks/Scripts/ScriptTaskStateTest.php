<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Scripts;

use App\Tasks\Scripts\ScriptTaskState;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Where a script task file stands after a probe answers for it. */
final class ScriptTaskStateTest extends TestCase
{
    /** @return iterable<string, array{ScriptTaskState|null, string|null, string|null, bool, ScriptTaskState}> */
    public static function probes(): iterable
    {
        yield 'a new file accepted' => [null, null, 'aa', true, ScriptTaskState::New];
        yield 'a new file refused' => [null, null, 'aa', false, ScriptTaskState::Failed];
        yield 'an On file unchanged' => [ScriptTaskState::On, 'aa', 'aa', true, ScriptTaskState::On];
        yield 'an On file unchanged but now refused' => [ScriptTaskState::On, 'aa', 'aa', false, ScriptTaskState::Failed];
        yield 'an On file changed and accepted' => [ScriptTaskState::On, 'aa', 'bb', true, ScriptTaskState::Changed];
        yield 'an On file changed and refused' => [ScriptTaskState::On, 'aa', 'bb', false, ScriptTaskState::Changed];
        yield 'an On file the app cannot read' => [ScriptTaskState::On, 'aa', null, false, ScriptTaskState::Failed];
        yield 'an Off file' => [ScriptTaskState::Off, 'aa', 'bb', true, ScriptTaskState::Off];
        yield 'a Changed file' => [ScriptTaskState::Changed, 'aa', 'cc', true, ScriptTaskState::Changed];
        yield 'a Failed file fixed' => [ScriptTaskState::Failed, null, 'bb', true, ScriptTaskState::New];
        yield 'a New file now refused' => [ScriptTaskState::New, null, 'bb', false, ScriptTaskState::Failed];
        yield 'a Missing file back' => [ScriptTaskState::Missing, 'aa', 'aa', true, ScriptTaskState::New];
    }

    #[DataProvider('probes')]
    public function testAProbeMovesTheState(?ScriptTaskState $current, ?string $approved, ?string $sha256, bool $accepted, ScriptTaskState $expected): void
    {
        self::assertSame($expected, ScriptTaskState::afterProbe($current, $approved, $sha256, $accepted));
    }
}
