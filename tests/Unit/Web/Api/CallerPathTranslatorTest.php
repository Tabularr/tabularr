<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Api;

use App\Auth\ApiToken;
use App\Config\Config;
use App\Config\Model\ClientFilesystem;
use App\Config\Model\MountMap;
use App\Core\Models\LogLevel;
use App\Core\Utils\MountMapResolver;
use App\Web\Api\CallerPathTranslator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;

/**
 * A token caller's paths reach the task engine as server paths: the token's own rules first,
 * then the install's Path Translation table, the conversion `CliArgsParser` applies to
 * `--file` and `--dir`. A path no rule covers passes through, so an install with no rows
 * translates nothing.
 */
final class CallerPathTranslatorTest extends TestCase
{
    /** @return iterable<string, array{array<string, string>, ClientFilesystem, list<array{remote: string, local: string}>, string, string}> */
    public static function translations(): iterable
    {
        yield 'a mapped client root' => [['/data/media' => '/srv/library/media'], ClientFilesystem::Posix, [], '/data/media/Show/S01E01.en.srt', '/srv/library/media/Show/S01E01.en.srt'];
        yield 'a path under no root' => [['/data/media' => '/srv/library/media'], ClientFilesystem::Posix, [], '/elsewhere/Show.mkv', '/elsewhere/Show.mkv'];
        yield 'no rows at all' => [[], ClientFilesystem::Posix, [], '/media/Show/S01E01.mkv', '/media/Show/S01E01.mkv'];
        yield 'a Windows client root' => [['Z:' => '/srv/library/media'], ClientFilesystem::Windows, [], 'Z:\\Movies\\Movie.mkv', '/srv/library/media/Movies/Movie.mkv'];
        yield 'the token alone' => [[], ClientFilesystem::Posix, [['remote' => '/data/media', 'local' => '/srv/library/media']], '/data/media/Show.mkv', '/srv/library/media/Show.mkv'];
        yield 'the token before the table' => [['Z:' => '/srv/library/media'], ClientFilesystem::Windows, [['remote' => '/data/media', 'local' => 'Z:']], '/data/media/Movies/Movie.mkv', '/srv/library/media/Movies/Movie.mkv'];
        yield 'a path the token leaves to the table' => [['/data/media' => '/srv/library/media'], ClientFilesystem::Posix, [['remote' => '/bazarr', 'local' => '/data/media']], '/data/media/Show.mkv', '/srv/library/media/Show.mkv'];
    }

    /**
     * @param array<string, string> $mounts
     * @param list<array{remote: string, local: string}> $tokenRules
     */
    #[DataProvider('translations')]
    public function testACallersPathBecomesTheServers(array $mounts, ClientFilesystem $filesystem, array $tokenRules, string $sent, string $expected): void
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($mounts, $filesystem));
        $token = new ApiToken(1, 'Bazarr', 'tbr_paths', ['tasks:run'], null, null, '', '', $tokenRules);

        $translated = (new CallerPathTranslator(new MountMapResolver($config, new SpyLogger()), new \App\Core\Utils\ResultHandler(new SpyLogger())))->toServer([$sent], $token);

        self::assertSame([$expected], $translated);
    }

    /** @return iterable<string, array{mixed, list<string>|null}> */
    public static function namedPaths(): iterable
    {
        yield 'absent' => [null, []];
        yield 'one field' => [' /a', ['/a']];
        yield 'a list, deduplicated' => [[' /a', '/a', '/b', 12], ['/a', '/b', '12']];
        yield 'a name that ends in a space' => [['/tv/Show ', '/tv/Show'], ['/tv/Show ', '/tv/Show']];
        yield 'a line of a script' => ["/tv/Show/a.mkv\r\n", ['/tv/Show/a.mkv']];
        yield 'an empty list' => [[], null];
        yield 'a blank field' => ['  ', null];
        yield 'a list of blanks and junk' => [['', ' ', false, null, []], null];
        yield 'false' => [false, null];
    }

    /**
     * An absent field is the whole scope, and a field that names no path is null, so an empty
     * placeholder never starts a whole-library run.
     *
     * @param list<string>|null $expected
     */
    #[DataProvider('namedPaths')]
    public function testTheNamedPathsOfATargetPathsValue(mixed $raw, ?array $expected): void
    {
        self::assertSame($expected, CallerPathTranslator::namedPaths($raw));
    }

    /** @return iterable<string, array{list<string>, string|null}> */
    public static function placeholders(): iterable
    {
        yield 'Bazarr placeholder' => [['{{subtitles}}'], '{{subtitles}}'];
        yield 'double quoted' => [['"{{path}}"'], '{{path}}'];
        yield 'single quoted, padded' => [["  '{{ path }}' "], '{{ path }}'];
        yield 'after a real path' => [['/media/A.srt', '{{path}}'], '{{path}}'];
        yield 'real paths' => [['/media/A.srt', 'C:\Media\B.srt'], null];
        yield 'braces inside a real path' => [['/media/{{a}}/B.srt'], null];
        yield 'mismatched quotes' => [['"{{path}}\''], null];
        yield 'no paths' => [[], null];
        yield 'empty braces' => [['{{}}'], null];
        yield 'a line break inside the braces' => [["{{sub\ntitles}}"], null];
        yield 'a name of 64 characters' => [['{{' . str_repeat('a', 64) . '}}'], '{{' . str_repeat('a', 64) . '}}'];
        yield 'a name of 65 characters' => [['{{' . str_repeat('a', 65) . '}}'], null];
    }

    /**
     * A placeholder is a whole value in double braces, in one matching pair of quotes or none,
     * and a real path carrying braces stays a path.
     *
     * @param list<string> $paths
     */
    #[DataProvider('placeholders')]
    public function testAPlaceholderLeftInPlaceIsFound(array $paths, ?string $expected): void
    {
        self::assertSame($expected, CallerPathTranslator::unreplacedPlaceholder($paths));
    }

    public function testAnAnswerPathGoesBackThroughTheSameRulesInReverse(): void
    {
        $translator = self::translator(['Z:' => '/media'], ClientFilesystem::Windows);
        $token = new ApiToken(1, 'Bazarr', 'tbr_b', ['library:read'], null, null, '', '', [['remote' => '/data', 'local' => 'Z:/']]);

        self::assertSame(['/media/TV/Show/S01E01.mkv'], $translator->toServer(['/data/TV/Show/S01E01.mkv'], $token));
        self::assertSame('/data/TV/Show/S01E01.mkv', $translator->toCaller($token)('/media/TV/Show/S01E01.mkv'));
    }

    public function testTheSessionReadsAnswerPathsThroughTheInstallTableAlone(): void
    {
        self::assertSame('Z:\\TV\\Show.mkv', self::translator(['Z:' => '/media'], ClientFilesystem::Windows)->toCaller(null)('/media/TV/Show.mkv'));
    }

    public function testAnAnswerPathNoRuleCoversIsUnchanged(): void
    {
        $token = new ApiToken(1, 'Script', 'tbr_s', ['library:read'], null, null, '', '', [['remote' => '/data', 'local' => '/media']]);

        self::assertSame('/elsewhere/file.mkv', self::translator([], ClientFilesystem::Posix)->toCaller($token)('/elsewhere/file.mkv'));
    }

    /**
     * A path a caller sends with a NUL byte names no file, so it becomes a blank path and the
     * refusal is logged once at Warning, however often the caller sends it.
     */
    public function testACallerPathWithANulByteBecomesBlankAndIsLoggedOnce(): void
    {
        $refusals = new SpyLogger();
        $token = new ApiToken(1, 'Script', 'tbr_s', ['library:read'], null, null, '', '', [['remote' => '/data', 'local' => '/media']]);

        $translated = self::translator([], ClientFilesystem::Posix, $refusals)->toServer(["/data/a\0b.mkv", "/data/a\0b.mkv", '/data/c.mkv'], $token);

        self::assertSame(['', '', '/media/c.mkv'], $translated);
        $warnings = $refusals->messagesAt(LogLevel::Warning);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('/data/a\0b.mkv, holds a NUL byte', $warnings[0]);
    }

    /** @param array<string, string> $mounts */
    private static function translator(array $mounts, ClientFilesystem $filesystem, SpyLogger $refusals = new SpyLogger()): CallerPathTranslator
    {
        $config = self::createStub(Config::class);
        $config->method('getMountMap')->willReturn(new MountMap($mounts, $filesystem));

        return new CallerPathTranslator(new MountMapResolver($config, new SpyLogger()), new \App\Core\Utils\ResultHandler($refusals));
    }
}
