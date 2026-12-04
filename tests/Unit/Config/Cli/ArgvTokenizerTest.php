<?php

declare(strict_types=1);

namespace Tests\Unit\Config\Cli;

use App\Config\Cli\ArgvTokenizer;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * The one command-line grammar. CliArgsParserTest covers the same rules through the
 * validating parser, and these cases pin the tokens themselves.
 */
final class ArgvTokenizerTest extends TestCase
{
    /**
     * A path after `--file` is that option's value, and parsing goes on past it. The
     * getopt-style parse this replaced stopped there and hid the `--option` behind it.
     */
    public function testAnOptionAfterAPathValueIsStillRead(): void
    {
        $this->assertSame([
            ['key' => 'run', 'value' => TaskKeys::of(CleanSubtitleFiles::class)],
            ['key' => 'file', 'value' => 'C:/media/ep.en.srt'],
            ['key' => 'option', 'value' => 'dry_run=true'],
        ], ArgvTokenizer::tokenize(['run.php', '--run', TaskKeys::of(CleanSubtitleFiles::class), '--file', 'C:/media/ep.en.srt', '--option', 'dry_run=true']));
    }

    public function testEqualsSyntaxSplitsAtTheFirstEquals(): void
    {
        $this->assertSame(
            [['key' => 'option', 'value' => 'dry_run=true']],
            ArgvTokenizer::tokenize(['run.php', '--option=dry_run=true']),
        );
    }

    /** A token beginning with a dash is never a value, so the option before it is a flag. */
    public function testAnOptionFollowedByAnotherOptionIsAFlag(): void
    {
        $this->assertSame([
            ['key' => 'run', 'value' => true],
            ['key' => 'help', 'value' => true],
        ], ArgvTokenizer::tokenize(['run.php', '--run', '--help']));
    }

    public function testATrailingOptionIsAFlag(): void
    {
        $this->assertSame([['key' => 'dry-run', 'value' => true]], ArgvTokenizer::tokenize(['run.php', '--dry-run']));
    }

    /** A positional token is skipped and parsing continues past it. */
    public function testAPositionalTokenIsSkipped(): void
    {
        $this->assertSame([
            ['key' => 'dry-run', 'value' => true],
        ], ArgvTokenizer::tokenize(['run.php', 'stray', '--dry-run']));
    }

    public function testMatchingSurroundingQuotesAreStripped(): void
    {
        $this->assertSame([
            ['key' => 'a', 'value' => 'x y'],
            ['key' => 'b', 'value' => 'z'],
            ['key' => 'c', 'value' => '"unbalanced'],
        ], ArgvTokenizer::tokenize(['run.php', '--a', "'x y'", '--b="z"', '--c', '"unbalanced']));
    }

    /** An empty token after an option is its value, not a flag. */
    public function testAnEmptyTokenIsAValue(): void
    {
        $this->assertSame([['key' => 'run', 'value' => '']], ArgvTokenizer::tokenize(['run.php', '--run', '']));
    }

    public function testTheScriptNameIsNeverAnOption(): void
    {
        $this->assertSame([], ArgvTokenizer::tokenize(['--run']));
        $this->assertSame([], ArgvTokenizer::tokenize([]));
    }
}
