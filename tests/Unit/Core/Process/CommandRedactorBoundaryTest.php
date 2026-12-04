<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Process;

use App\Core\Process\CommandLine;
use App\Core\Process\CommandRedactor;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CommandRedactorBoundaryTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function scripts(): iterable
    {
        yield 'empty quoted argument before a separator' => [
            "printf '';MERCURE_PUBLISHER_JWT_KEY=secret exec worker",
            "printf '';MERCURE_PUBLISHER_JWT_KEY=[redacted] exec worker",
        ];
        yield 'double quoted argument before a separator' => [
            'printf "";MERCURE_PUBLISHER_JWT_KEY=secret exec worker',
            'printf "";MERCURE_PUBLISHER_JWT_KEY=[redacted] exec worker',
        ];
        yield 'escaped character before a separator' => [
            'printf \\x;MERCURE_PUBLISHER_JWT_KEY=secret exec worker',
            'printf \\x;MERCURE_PUBLISHER_JWT_KEY=[redacted] exec worker',
        ];
        yield 'escaped separator belongs to an argument' => [
            'printf \\;MERCURE_PUBLISHER_JWT_KEY=argument;MERCURE_PUBLISHER_JWT_KEY=secret exec worker',
            'printf \\;MERCURE_PUBLISHER_JWT_KEY=argument;MERCURE_PUBLISHER_JWT_KEY=[redacted] exec worker',
        ];
        yield 'trailing escaped character' => [
            'MERCURE_PUBLISHER_JWT_KEY=secret exec worker \\x',
            'MERCURE_PUBLISHER_JWT_KEY=[redacted] exec worker \\x',
        ];
    }

    #[DataProvider('scripts')]
    public function testWrappedScriptsKeepArgumentsAndRedactEveryCommandPrefix(string $script, string $expected): void
    {
        self::assertSame(
            'bash -c ' . CommandLine::quoteFor($expected, false),
            CommandRedactor::redact('bash -c ' . CommandLine::quoteFor($script, false)),
        );
    }

    public function testAQuotedScriptWordCanEndWithAnEscapedUnquotedCharacter(): void
    {
        self::assertSame(
            'bash -c ' . CommandLine::quoteFor('MERCURE_PUBLISHER_JWT_KEY=[redacted] exec run', false),
            CommandRedactor::redact("bash -c 'MERCURE_PUBLISHER_JWT_KEY=secret exec ru'\\n"),
        );
    }
}
