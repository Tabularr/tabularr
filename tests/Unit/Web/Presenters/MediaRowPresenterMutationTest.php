<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Core\Utils\ByteFormatter;
use App\Core\Utils\LanguageUtils;
use App\Web\Presenters\MediaRowPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Cell formatting preserves boundary values, Unicode text and incomplete dimensions. */
final class MediaRowPresenterMutationTest extends TestCase
{
    /** Cell formats preserve numeric boundaries and Unicode character limits. */
    #[DataProvider('formats')]
    public function testFormatsPreserveBoundaryValues(mixed $value, string $type, string $style, string $expected): void
    {
        self::assertSame($expected, $this->presenter()->formatByDisplay($value, $type, $style));
    }

    /** @return iterable<string, array{mixed, string, string, string}> */
    public static function formats(): iterable
    {
        foreach ([999 => '999', 1000 => '1.0K', 999999 => '1,000.0K', 1000000 => '1.0M', 999999999 => '1,000.0M', 1000000000 => '1.0B'] as $n => $expected) {
            yield 'compact ' . $n => [$n, 'integer', 'compact', $expected];
        }
        foreach ([999 => '999 bps', 1000 => '1 Kbps', 999999 => '1,000 Kbps', 1000000 => '1.0 Mbps', 999999999 => '1,000.0 Mbps', 1000000000 => '1.0 Gbps'] as $n => $expected) {
            yield 'bitrate ' . $n => [$n, 'bitrate', 'auto_scale', $expected];
        }
        yield 'seconds across an hour' => [3661.6, 'seconds', 'hms', '01:01:01'];
        yield 'seconds milliseconds' => [1.234, 'seconds', 'ms', '1,234 ms'];
        yield 'minutes seconds remainder' => [61.026, 'minutes', 'hms', '01:01:02'];
        yield 'hours seconds remainder' => [1.034, 'hours', 'hms', '01:02:02'];
        yield 'minutes milliseconds' => [1.234, 'minutes', 'ms', '74,040 ms'];
        yield 'zero timestamp' => [0, 'unix_timestamp', 'auto', '-'];
        yield 'one timestamp' => [1, 'unix_timestamp', 'auto', '1'];
        yield 'noninteger timestamp' => ['12.5', 'unix_timestamp', 'auto', '12'];
        yield 'boolean two' => [2, 'boolean', 'true_false', 'False'];
        yield 'boolean nonnumeric' => ['yes', 'boolean', 'auto', 'yes'];
        yield 'specials ordinal' => [2, 'volume_plus_entry', 'auto', 'S00E02'];
        yield 'volume without entry' => [1000, 'volume_plus_entry', 'auto', 'S01E00'];
        yield 'empty ordinal' => [0, 'volume_plus_entry', 'auto', '-'];
        yield 'ratio zero numerator' => ['0:3', 'ratio', 'proportional', '0:3'];
        yield 'ratio zero denominator' => ['3:0', 'ratio', 'proportional', '3:0'];
        yield 'ratio whitespace' => ['  1920 / 1080  ', 'ratio', 'proportional', '16:9'];
        yield 'ratio custom' => [2.123, 'ratio', 'proportional', '2123:1000'];
        yield 'tiny positive ratio' => [0.0001, 'ratio', 'proportional', '0.000'];
        yield 'nonpositive ratio' => [-1, 'ratio', 'proportional', '-1'];
        yield 'ratio prefix junk' => ['x16:9', 'ratio', 'proportional', 'x16:9'];
        yield 'ratio suffix junk' => ['16:9x', 'ratio', 'proportional', '16:9x'];
        yield 'square ratio' => [1, 'ratio', 'proportional', '1:1'];
        yield 'five four ratio' => [1.25, 'ratio', 'proportional', '5:4'];
        yield 'four three ratio' => [4 / 3, 'ratio', 'proportional', '4:3'];
        yield 'three two ratio' => [1.5, 'ratio', 'proportional', '3:2'];
        yield 'sixteen ten ratio' => [1.6, 'ratio', 'proportional', '16:10'];
        yield 'five three ratio' => [5 / 3, 'ratio', 'proportional', '5:3'];
        yield 'seventeen nine ratio' => [17 / 9, 'ratio', 'proportional', '17:9'];
        yield 'twenty one nine ratio' => [21 / 9, 'ratio', 'proportional', '21:9'];
        yield 'thirty two nine ratio' => [32 / 9, 'ratio', 'proportional', '32:9'];
        yield 'missing resolution height' => ['1080p:1920', 'resolution', 'dimensions', '1080p'];
        yield 'zero resolution width' => ['1080p:0:1080', 'resolution', 'dimensions', '1080p'];
        yield 'zero resolution height' => ['1080p:1920:0', 'resolution', 'dimensions', '1080p'];
        yield 'lowercase resolution label' => ['HD:1920:1080', 'resolution', 'lowercase', 'hd'];
        yield 'nonnumeric dimensions' => ['HD:x:y', 'resolution', 'dimensions', 'HD'];
        yield 'multi values trim and drop blanks' => ['  A  |   |  B  ', 'text', 'auto', 'A | B'];
        yield 'empty multi values' => [' | ', 'text', 'auto', '-'];
        yield 'Unicode uppercase' => ['élève', 'text', 'uppercase', 'ÉLÈVE'];
        yield 'Unicode lowercase' => ['ÉLÈVE', 'text', 'lowercase', 'élève'];
        yield 'Unicode titlecase' => ['élève français', 'text', 'titlecase', 'Élève Français'];
        yield 'Unicode initials' => [' élève  français ', 'text', 'initials', 'éf'];
        yield 'first word limit' => ['one two three', 'text', 'first_word', 'one'];
        yield 'empty last word' => ['!!!', 'text', 'last_word', '!!!'];
        foreach (['mid_sm' => [8, 8], 'mid_md' => [16, 16], 'mid_lg' => [32, 32], 'path_sm' => [32, 16], 'path_lg' => [64, 32]] as $style => [$head, $tail]) {
            foreach ([0, 1, 2] as $extra) {
                $length = $head + $tail + $extra;
                $value = str_repeat('é', $length);
                $expected = $extra <= 1 ? $value : str_repeat('é', $head) . '…' . str_repeat('é', $tail);
                yield $style . ' boundary ' . $extra => [$value, 'text', $style, $expected];
            }
        }
    }

    /** A missing or stale file keeps its type icon, because the status lane carries those states. */
    public function testMissingAndStaleFilesKeepTheirTypeIcon(): void
    {
        $p = $this->presenter();
        foreach ([['exists' => false, 'stale' => true], ['stale' => true], []] as $case) {
            $html = $p->renderCellFromMetadata('file.filename', ['id' => 1, 'filename' => 'a.mkv', 'file_extension' => ' MKV '] + $case, [], []);
            self::assertStringContainsString('fa-solid fa-film', $html);
        }
    }

    /** A placeholder's filename cell holds its name alone, and the lane says it awaits a scan. */
    public function testAPlaceholderDrawsNoBadgeInItsFilename(): void
    {
        $html = $this->presenter()->renderCellFromMetadata(
            'file.filename',
            ['id' => 0, 'filename' => 'a.mkv', 'file_extension' => 'mkv', 'task_status' => 'scanning'],
            [],
            [],
        );

        self::assertStringNotContainsString('row-task', $html);
        self::assertStringNotContainsString('SCANNING', $html);
    }

    /** A Bitrate cell whose figure is not MediaInfo's own carries the sentence that says where it comes from. */
    public function testABitrateCellCarriesWhereItsFigureComesFrom(): void
    {
        $meta = ['video.bit_rate' => ['row_key' => 'col_video_bit_rate', 'display' => ['type' => 'bitrate']]];
        $html = $this->presenter()->renderCellFromMetadata('video.bit_rate', ['id' => 1, 'col_video_bit_rate' => '2117488', 'col_video_bit_rate_why' => "The file's overall bitrate less its audio."], $meta, []);
        $plain = $this->presenter()->renderCellFromMetadata('video.bit_rate', ['id' => 1, 'col_video_bit_rate' => '2117488'], $meta, []);

        self::assertStringStartsWith('<span data-tooltip="The file&#039;s overall bitrate less its audio.">', $html);
        self::assertStringEndsWith($plain . '</span>', $html);
        self::assertStringNotContainsString('data-tooltip', $plain);
    }

    /** Presenter fixtures isolate environment services and pin formatting collaborators. */
    private function presenter(): MediaRowPresenter
    {
        return new MediaRowPresenter(['mkv' => 'fa-film'], null, null, new LanguageUtils(), new ByteFormatter());
    }
}
