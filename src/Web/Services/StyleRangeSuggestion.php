<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Fields\NumberColumns;
use App\Web\Http\Request;
use App\Web\Models\MediaQueryState;
use App\Web\Repositories\StyleRangeRepository;

/**
 * Answers the style builder's Suggest: a From and a To around the middle 90% of the values the
 * table's current library holds, written with the column's unit as a filter value is.
 */
class StyleRangeSuggestion
{
    /** The decimal units a size is written in, largest first. A filter reads them back. */
    private const array SIZES = ['TB' => 1e12, 'GB' => 1e9, 'MB' => 1e6, 'KB' => 1e3];
    private const array BITRATES = ['Gbps' => 1e9, 'Mbps' => 1e6, 'Kbps' => 1e3];

    public function __construct(
        private readonly StyleRangeRepository $ranges,
        private readonly LibraryRepository    $libraries,
        private readonly ResultHandler        $resultHandler,
    ) {}

    /**
     * @param list<string> $keys Column keys such as `file.file_size`, all of one unit.
     * @return Result<array{from: string, to: string, files: int}>
     */
    public function suggest(Request $request, array $keys): Result
    {
        $columns = [];
        $units = [];
        foreach ($keys as $key) {
            [$source, $field] = array_pad(explode('.', $key, 2), 2, '');
            $unit = NumberColumns::unit($source, $field);
            if ($unit === null) {
                return Result::invalidArgumentFailure('This column holds no number.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $columns[] = ['source' => $source, 'field' => $field];
            $units[$unit] = $unit;
        }
        if ($columns === [] || count($units) > 1) {
            return Result::invalidArgumentFailure('Suggest reads columns that share one unit.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $state = MediaQueryState::fromRequest($request);
        $workFolders = $this->libraries->listHiddenLibraryIds()->log($this->resultHandler, __METHOD__);
        if ($workFolders->isFailure()) {
            return $workFolders;
        }
        WorkFolderScope::apply($state, $workFolders->getValue());

        $read = $this->ranges->middleRange($state, $columns)->log($this->resultHandler, __METHOD__);
        if ($read->isFailure()) {
            return $read;
        }
        ['low' => $low, 'high' => $high, 'total' => $total] = $read->getValue();
        if ($low === null || $high === null) {
            return Result::invalidArgumentFailure('No file in this library has a value here.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $unit = Cast::toString(array_key_first($units));
        [$from, $to] = self::ends($low, $high, $unit);
        if ($low === $high || $from === $to) {
            return Result::invalidArgumentFailure('Nearly every file has the same value here, ' . $from . '.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return Result::successWithArray(['from' => $from, 'to' => $to, 'files' => $total], 'Suggested a range.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The two ends as a person types them in their unit, rounded outward to a tenth or a
     * hundredth of the span between them. The span sets the step rather than each end's own
     * size, so 1977 to 2024 stays itself.
     *
     * @return array{0: string, 1: string}
     */
    public static function ends(float $low, float $high, string $unit): array
    {
        $span = $high - $low;
        $step = $span > 0.0 ? 10 ** (floor(log10($span)) - 1) : 0.0;
        if ($unit === 'seconds' || $unit === 'minutes') {
            $scale = $unit === 'minutes' ? 60 : 1;
            // A filter reads no sign before a duration, and a whole second is too coarse for a
            // delay, so either is written as a bare number.
            if ($low >= 0.0 && $span * $scale >= 10) {
                $step = $span * $scale < 600 ? 1 : 60;

                return [self::duration($low * $scale, $step, false), self::duration($high * $scale, $step, true)];
            }
        }
        $step = $unit === 'integer' || $unit === 'bytes' || $unit === 'bitrate' ? max(1.0, $step) : $step;
        $units = match ($unit) {
            'bytes' => self::SIZES,
            'bitrate' => self::BITRATES,
            default => [],
        };

        return [self::withUnit(self::rounded($low, $step, false), $units), self::withUnit(self::rounded($high, $step, true), $units)];
    }

    /**
     * A number in the largest unit it reaches. A filter reads no sign before a unit, so a
     * negative number is written bare.
     *
     * @param array<string, float> $units
     */
    private static function withUnit(float $number, array $units): string
    {
        foreach ($units as $name => $size) {
            if ($number >= $size) {
                return self::plain($number / $size) . $name;
            }
        }

        return self::plain($number);
    }

    /** A duration in whole steps of seconds. */
    private static function duration(float $seconds, int $step, bool $up): string
    {
        $whole = (int) self::rounded($seconds, $step, $up);
        $text = '';
        foreach (['h' => 3600, 'm' => 60, 's' => 1] as $name => $size) {
            if ($whole >= $size) {
                $text .= intdiv($whole, $size) . $name;
                $whole %= $size;
            }
        }

        return $text === '' ? '0' : $text;
    }

    /** A number moved outward to a whole number of steps. A step of 0 leaves it as it is. */
    private static function rounded(float $number, float $step, bool $up): float
    {
        if ($step <= 0.0) {
            return $number;
        }
        $steps = round($number / $step, 6);

        return round(($up ? ceil($steps) : floor($steps)) * $step, 6);
    }

    private static function plain(float $number): string
    {
        $text = rtrim(rtrim(sprintf('%.6F', $number), '0'), '.');

        return $text === '-0' ? '0' : $text;
    }
}
