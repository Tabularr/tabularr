<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Core\Utils\Cast;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Track Flag Marks, and the packs that carry it, mark both answers of the Default and Forced flags of
 * audio and subtitle tracks: Yes with a colored check, and No with a gray X, which is quieter, because
 * most tracks are neither default nor forced and a loud mark on the usual answer draws the eye away
 * from the checks.
 */
final class TrackFlagMarksTemplateTest extends TestCase
{
    private const string DIR = __DIR__ . '/../../../../web/assets/templates/style/';

    /** @return iterable<string, array{string}> */
    public static function templates(): iterable
    {
        foreach (['track-flag-marks', 'audio-and-subtitles', 'tabularr-default'] as $template) {
            yield $template => [$template];
        }
    }

    #[DataProvider('templates')]
    public function testItMarksYesWithACheckAndNoWithAMutedX(string $template): void
    {
        $styles = Cast::toList(Cast::toStringKeyedArray(Cast::toStringKeyedArray(json_decode((string) file_get_contents(self::DIR . $template . '.json'), true, flags: JSON_THROW_ON_ERROR))['config'] ?? null)['styles'] ?? null);
        $marks = [];
        foreach ($styles as $style) {
            $style = Cast::toStringKeyedArray($style);
            $columns = Cast::toList($style['columns'] ?? null);
            $column = Cast::toStringKeyedArray($columns[0] ?? null);
            $field = Cast::toString($column['field'] ?? '');
            if (count($columns) !== 1 || !in_array($field, ['default', 'forced'], true) || ($style['operator'] ?? null) !== 'eq') {
                continue;
            }
            $decoration = Cast::toStringKeyedArray($style['decoration'] ?? null);
            $marks[Cast::toString($column['source'] ?? '') . '.' . $field . '=' . implode(',', array_map(Cast::toString(...), Cast::toList($style['values'] ?? null)))]
                = Cast::toString($decoration['icon'] ?? '') . ' ' . Cast::toString($decoration['iconColor'] ?? '') . (($decoration['iconOnly'] ?? false) === true ? ' only' : '');
        }
        ksort($marks);

        self::assertSame([
            'audio.default=0' => 'fa-xmark text-muted only',
            'audio.default=1' => 'fa-check style-green only',
            'audio.forced=0'  => 'fa-xmark text-muted only',
            'audio.forced=1'  => 'fa-check warning-icon only',
            'text.default=0'  => 'fa-xmark text-muted only',
            'text.default=1'  => 'fa-check style-green only',
            'text.forced=0'   => 'fa-xmark text-muted only',
            'text.forced=1'   => 'fa-check warning-icon only',
        ], $marks);
    }
}
