<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Web\Presenters\LibraryVocabulary;
use App\Web\Services\ConditionSentence;
use App\Web\Services\FilterRuleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * An Auto Tagging rule's conditions as a person says them. On develop 528e928e9 the rule editor,
 * the rule's Preview dialog, and Preview Matches read "Video Same track Width ≥ “3840” and Video
 * Same track Format ≠ “PNG”, “V_MJPEG”, “JPEG”" and "Subtitle No track Language Normalized =
 * “EN” and Subtitle No track Forced ≠ “Yes”".
 */
final class ConditionSentenceTest extends TestCase
{
    /** The conditions of one track read as one track with what it is. */
    public function testSameTrackConditionsReadAsOneTrack(): void
    {
        self::assertSame(
            'it has a video track whose Width is 3840 or more and whose Format is not PNG, V_MJPEG, or JPEG',
            self::sentence([
                self::rule('video', 'width', 'gte', ['3840'], 'same'),
                self::rule('video', 'format', 'neq', ['PNG', 'V_MJPEG', 'JPEG'], 'same'),
            ]),
        );
    }

    /** No track conditions read as no track of which all of them hold, and a field of the file reads by its name. */
    public function testNoTrackConditionsReadAsNoTrackOfWhichAllHold(): void
    {
        self::assertSame(
            'Container Video Count is 1 or more and it has no subtitle track in English that is not forced',
            self::sentence([
                self::rule('general', 'video_count', 'gte', ['1']),
                self::rule('text', 'language_normalized', 'eq', ['EN'], 'none'),
                self::rule('text', 'forced', 'neq', ['1'], 'none'),
            ]),
        );
    }

    /** Each track choice reads in words, never as "Same track", "No track", or "Track 2" before a field. */
    public function testEveryTrackChoiceReadsInWords(): void
    {
        $english = static fn(?string $track): string => self::sentence([self::rule('audio', 'language_normalized', 'eq', ['EN'], $track)]);

        self::assertSame('it has an audio track in English', $english(null));
        self::assertSame('it has an audio track in English', $english('same'));
        self::assertSame('it has no audio track in English', $english('none'));
        self::assertSame('its second audio track is one in English', $english('2'));
        self::assertSame('its last audio track is one in English', $english('last'));
        self::assertSame('its audio track 12 is one in English', $english('12'));
        self::assertSame(
            'its first audio track is one that is forced and that has replay gain',
            self::sentence([self::rule('audio', 'forced', 'eq', ['1'], '1'), self::rule('audio', 'has_replay_gain', 'eq', ['1'], '1')]),
        );
    }

    /** Or ends a run of conditions, so a comma comes before it. */
    public function testOrEndsARunOfConditions(): void
    {
        self::assertSame(
            'Title Kind is Movie, or File Filename contains “2160p”',
            self::sentence([['connector' => 'or'] + self::rule('title', 'kind', 'eq', ['movie']), self::rule('file', 'filename', 'contains', ['2160p'])]),
        );
    }

    /**
     * Every operator reads in words, with no symbol between a field and its value.
     *
     * @return iterable<string, array{string}>
     */
    public static function operators(): iterable
    {
        foreach (array_keys(FilterRuleText::OPERATORS) as $operator) {
            yield $operator => [$operator];
        }
    }

    #[DataProvider('operators')]
    public function testEveryOperatorReadsInWords(string $operator): void
    {
        foreach ([self::rule('video', 'width', $operator, ['1920'], 'same'), self::rule('file', 'filename', $operator, ['2160p']), self::rule('file', 'file_mtime', $operator, ['2026-01-01'])] as $rule) {
            $sentence = self::sentence([$rule]);

            self::assertNotSame('', $sentence);
            self::assertDoesNotMatchRegularExpression('/[=≠<>≤≥]/u', $sentence, $sentence);
        }
    }

    /** The words of each comparison, for a number, a text, and a date. */
    public function testTheWordsOfEachComparison(): void
    {
        $width = static fn(string $operator, string ...$values): string => self::sentence([self::rule('video', 'width', $operator, array_values($values ?: ['1920']), 'same')]);

        self::assertSame('it has a video track whose Width is more than 1920', $width('gt'));
        self::assertSame('it has a video track whose Width is less than 1920', $width('lt'));
        self::assertSame('it has a video track whose Width is 1920 or less', $width('lte'));
        self::assertSame('it has a video track whose Width is 1920 or 3840', $width('eq', '1920', '3840'));
        self::assertSame('it has a video track whose Width is empty', $width('is_null'));
        self::assertSame('File Filename does not contain “2160p” or “4K”', self::sentence([self::rule('file', 'filename', 'not_contains', ['2160p', '4K'])]));
        self::assertSame('File Filename starts with “The”', self::sentence([self::rule('file', 'filename', 'starts_with', ['The'])]));
        self::assertSame('File Modified is newer than 2026-01-01', self::sentence([self::rule('file', 'file_mtime', 'gt', ['2026-01-01'])]));
        self::assertSame('File Modified is 2026-01-01 or older', self::sentence([self::rule('file', 'file_mtime', 'lte', ['2026-01-01'])]));
    }

    /**
     * @param list<array<string, mixed>> $conditions
     */
    private static function sentence(array $conditions): string
    {
        return ConditionSentence::of($conditions, new LibraryVocabulary(true));
    }

    /**
     * @param list<string> $values
     * @return array<string, mixed>
     */
    private static function rule(string $source, string $field, string $operator, array $values, ?string $track = null): array
    {
        return ['source' => $source, 'field' => $field, 'operator' => $operator, 'values' => $values] + ($track === null ? [] : ['track' => $track]);
    }
}
