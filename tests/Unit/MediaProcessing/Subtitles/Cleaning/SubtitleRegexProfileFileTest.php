<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Subtitles\Cleaning;

use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexKind;
use App\MediaProcessing\Subtitles\Cleaning\SubtitleRegexProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Temp\CreatesTemporaryDirectories;

/**
 * Covers {@see SubtitleRegexProfile::fromFile()} and the shipped profile it reads.
 *
 * A profile that cannot be read is a failure rather than an empty profile, because an
 * empty profile cleans nothing and reports every subtitle as already clean.
 */
final class SubtitleRegexProfileFileTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string SHIPPED = __DIR__ . '/../../../../../' . SubtitleRegexProfile::SHIPPED;

    public function testTheShippedProfileLoads(): void
    {
        $profile = SubtitleRegexProfile::fromFile(self::SHIPPED);

        self::assertTrue($profile->isSuccess(), $profile->getMessage());
        self::assertSame([], $profile->getValue()->unknownSections);
        foreach (SubtitleRegexKind::cases() as $kind) {
            self::assertNotSame([], $profile->getValue()->patterns($kind), $kind->value);
        }
    }

    /**
     * Every shipped pattern reads UTF-8 and ignores case. Without `u`, a `♪`, a `©` or an `é`
     * is read as separate bytes, and a pattern holding one matches something else.
     */
    public function testEveryShippedPatternCarriesTheUnicodeAndCaseFlags(): void
    {
        $profile = SubtitleRegexProfile::fromFile(self::SHIPPED)->getValue();
        $missing = [];
        foreach ($profile->categories as $category) {
            foreach ($category->patterns as $key => $pattern) {
                $flags = substr($pattern, (int) strrpos($pattern, $pattern[0]) + 1);
                if (!str_contains($flags, 'u') || !str_contains($flags, 'i')) {
                    $missing[] = $category->section . '.' . $key;
                }
            }
        }

        self::assertSame([], $missing);
    }

    /** The file's own values, in file order, as the cleaner reads them. */
    public function testAProfileKeepsItsSectionsKeysAndValues(): void
    {
        $path = $this->write("<?php\n\nreturn [\n    'META' => ['language_codes' => ''],\n    'PURGE_REGEX_NAMES' => ['Regex1' => '/\\\\\\\\(?!n)/ui', 'Regex2' => '/shouldn\\'t/ui'],\n    'WARNING_REGEX' => [],\n];\n");

        $profile = SubtitleRegexProfile::fromFile($path);

        self::assertTrue($profile->isSuccess(), $profile->getMessage());
        self::assertSame(['PURGE_REGEX_NAMES', 'WARNING_REGEX'], array_map(static fn($category): string => $category->section, $profile->getValue()->categories));
        self::assertSame(['Regex1' => '/\\\\(?!n)/ui', 'Regex2' => '/shouldn\'t/ui'], $profile->getValue()->categories[0]->patterns);
    }

    #[DataProvider('unreadableProvider')]
    public function testAnUnreadableProfileIsAFailure(string $contents, string $message): void
    {
        $profile = SubtitleRegexProfile::fromFile($this->write($contents));

        self::assertTrue($profile->isFailure());
        self::assertStringContainsString($message, $profile->getMessage());
    }

    /** @return array<string, array{string, string}> */
    public static function unreadableProvider(): array
    {
        return [
            'a syntax error' => ["<?php\n\nreturn ['PURGE_REGEX' => [\n", 'does not parse'],
            'no array' => ["<?php\n\nreturn 'PURGE_REGEX';\n", 'returns no sections'],
            'a section that is not an array' => ["<?php\n\nreturn ['PURGE_REGEX' => 'marzipan'];\n", 'not a named section'],
            'an unnamed section' => ["<?php\n\nreturn [['regex1' => 'marzipan']];\n", 'not a named section'],
            'a pattern that is not a string' => ["<?php\n\nreturn ['PURGE_REGEX' => ['regex1' => 3]];\n", 'not a named string'],
            'an unnamed pattern' => ["<?php\n\nreturn ['PURGE_REGEX' => ['/marzipan/ui']];\n", 'not a named string'],
            'a pattern with no delimiter' => ["<?php\n\nreturn ['PURGE_REGEX_NAMES' => ['Regex1' => 'marzipan']];\n", 'PURGE_REGEX_NAMES.Regex1 does not compile'],
            'an unbalanced parenthesis' => ["<?php\n\nreturn ['PURGE_REGEX_NAMES' => ['Regex1' => '/(marzipan/ui']];\n", 'PURGE_REGEX_NAMES.Regex1 does not compile'],
            'an unescaped delimiter' => ["<?php\n\nreturn ['PURGE_REGEX_NAMES' => ['Regex1' => '/Q/C/ui']];\n", 'PURGE_REGEX_NAMES.Regex1 does not compile'],
        ];
    }

    public function testAMissingProfileIsAFailure(): void
    {
        $profile = SubtitleRegexProfile::fromFile($this->createTemporaryDirectory('regex-profile') . '/absent.php');

        self::assertTrue($profile->isFailure());
        self::assertStringContainsString('No regex profile at', $profile->getMessage());
    }

    private function write(string $contents): string
    {
        $path = $this->createTemporaryDirectory('regex-profile') . '/profile-' . uniqid('', true) . '.php';
        file_put_contents($path, $contents);

        return $path;
    }
}
