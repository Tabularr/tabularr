<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services;

use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ResultHandler;
use App\Library\Libraries\LibraryRepository;
use App\MediaTable\Fields\FilterValueParser;
use App\Web\Controllers\StyleRangeController;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Models\MediaQueryState;
use App\Web\Query\FilterValueConditions;
use App\Web\Repositories\StyleRangeRepository;
use App\Web\Services\StyleRangeSuggestion;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** What Suggest answers, through its route's controller. */
final class StyleRangeSuggestionTest extends TestCase
{
    private ?MediaQueryState $readState = null;

    /** @return array<string, array{0: float, 1: float, 2: string, 3: string, 4: string}> */
    public static function endsProvider(): array
    {
        return [
            'sizes' => [3_220_854.0, 1_472_241_674.0, 'bytes', '0', '1.5GB'],
            'sizes of one magnitude' => [3_220_854.0, 9_100_000.0, 'bytes', '3.2MB', '9.1MB'],
            'a size that rounds up a unit' => [600_000_000.0, 999_900_000.0, 'bytes', '600MB', '1GB'],
            'bitrates' => [245_533.0, 3_538_236.0, 'bitrate', '200Kbps', '3.6Mbps'],
            'short durations' => [141.4, 421.2, 'seconds', '2m21s', '7m2s'],
            'durations' => [141.4, 5_009.7, 'seconds', '2m', '1h24m'],
            'a field stored in minutes' => [20.0, 90.0, 'minutes', '20m', '1h30m'],
            'ratings' => [5.2, 8.64, 'decimal', '5.2', '8.7'],
            'years keep themselves' => [1977.0, 2024.0, 'integer', '1977', '2024'],
            'counts keep whole numbers' => [1.0, 4.0, 'integer', '1', '4'],
            'negative ends round outward too' => [-49.57, 42.88, 'decimal', '-50', '43'],
            'scores' => [0.0, 90_099.0, 'integer', '0', '91000'],
            'frame rates' => [23.976, 30.0, 'fps', '23.9', '30'],
            'one value' => [7.0, 7.0, 'decimal', '7', '7'],
            'a negative size is bare' => [-2_400_000.0, 91_000_000.0, 'bytes', '-3000000', '91MB'],
            'a negative delay keeps its sign' => [-3.0, 12.0, 'seconds', '-3', '12'],
            'a short delay keeps its fraction' => [0.021, 0.083, 'seconds', '0.021', '0.083'],
        ];
    }

    #[DataProvider('endsProvider')]
    public function testTheEndsAreWrittenAsAFilterReadsThem(float $low, float $high, string $unit, string $from, string $to): void
    {
        self::assertSame([$from, $to], StyleRangeSuggestion::ends($low, $high, $unit));
    }

    /** A filter on the same column reads the text back as the number it was rounded to. */
    public function testTheTextParsesAsAFilterValue(): void
    {
        foreach ([
            ['file', 'file_size', 'bytes', 3_220_854.0, 1_472_241_674.0, [0.0, 1.5e9]],
            ['calc_general', 'container_overhead_bytes', 'bytes', -2_400_000.0, 91_000_000.0, [-3e6, 9.1e7]],
            ['audio', 'delay', 'seconds', -3.0, 12.0, [-3.0, 12.0]],
            ['audio', 'delay', 'seconds', 0.021, 0.083, [0.021, 0.083]],
            ['general', 'duration', 'seconds', 141.4, 5_009.7, [120.0, 5040.0]],
            ['audio', 'bit_rate', 'bitrate', 96_000.0, 640_000.0, [90_000.0, 640_000.0]],
        ] as [$source, $field, $unit, $low, $high, $expected]) {
            $read = FilterValueParser::normalizeValuesForField(
                StyleRangeSuggestion::ends($low, $high, $unit),
                FilterValueConditions::resolveFilterFieldMeta($source, $field),
                true,
            );
            self::assertSame($expected, array_map(floatval(...), $read), $source . '.' . $field);
        }
    }

    public function testItAnswersTheRangeOfTheTablesLibrary(): void
    {
        $response = $this->ask(['columns' => 'file.file_size', 'library_ids' => '3,9'], Result::successWithArray(['low' => 3_220_854.0, 'high' => 1_472_241_674.0, 'total' => 137_864]));

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(['ok' => true, 'data' => ['from' => '0', 'to' => '1.5GB', 'files' => 137_864]], json_decode($response->getBody(), true));
        self::assertSame([3], $this->readState?->activeLibraryIds, 'A work folder is no library.');
        self::assertSame([9], $this->readState->hiddenLibraryIds);
    }

    /** The scope is the table's own, so a results view hides no work folder and a stale one is dropped. */
    public function testTheScopeFollowsTheTables(): void
    {
        $range = Result::successWithArray(['low' => 1.0, 'high' => 2.0, 'total' => 5]);
        $this->ask(['columns' => 'title.rating_imdb', 'task_result_job_id' => '4'], $range);
        self::assertSame([], $this->readState?->hiddenLibraryIds);
        $this->ask(['columns' => 'title.rating_imdb', 'work_folder_id' => '3'], $range);
        self::assertNull($this->readState->workFolderId);
        $this->ask(['columns' => 'title.rating_imdb', 'work_folder_id' => '9'], $range);
        self::assertSame(9, $this->readState->workFolderId);
    }

    /** @return array<string, array{0: array<string, string>, 1: array{low: float|null, high: float|null, total: int}, 2: string}> */
    public static function refusalProvider(): array
    {
        $range = ['low' => 1.0, 'high' => 2.0, 'total' => 5];

        return [
            'no column' => [[], $range, 'Suggest reads columns that share one unit.'],
            'a column that holds no number' => [['columns' => 'file.filename'], $range, 'This column holds no number.'],
            'an unknown column' => [['columns' => 'file.file_size; DROP TABLE media_files'], $range, 'This column holds no number.'],
            'two units' => [['columns' => 'file.file_size,general.duration'], $range, 'Suggest reads columns that share one unit.'],
            'no value' => [['columns' => 'file.file_size'], ['low' => null, 'high' => null, 'total' => 0], 'No file in this library has a value here.'],
            'one value' => [['columns' => 'title.rating_imdb'], ['low' => 7.0, 'high' => 7.0, 'total' => 5], 'Nearly every file has the same value here, 7.'],
            'one fractional duration' => [['columns' => 'general.duration'], ['low' => 5400.5, 'high' => 5400.5, 'total' => 5], 'Nearly every file has the same value here, 5400.5.'],
        ];
    }

    /**
     * @param array<string, string> $query
     * @param array{low: float|null, high: float|null, total: int} $range
     */
    #[DataProvider('refusalProvider')]
    public function testItSaysWhyItSuggestsNothing(array $query, array $range, string $message): void
    {
        $response = $this->ask($query, Result::successWithArray($range));

        self::assertSame(422, $response->getStatusCode());
        self::assertStringContainsString($message, $response->getBody());
    }

    public function testAFailedReadIsAnError(): void
    {
        $response = $this->ask(['columns' => 'file.file_size'], Result::databaseFailure('locked'));

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('locked', $response->getBody());
    }

    /**
     * @param array<string, string> $query
     * @param Result<array{low: float|null, high: float|null, total: int}> $range
     */
    private function ask(array $query, Result $range): Response
    {
        $ranges = self::createStub(StyleRangeRepository::class);
        $ranges->method('middleRange')->willReturnCallback(function (MediaQueryState $state) use ($range): Result {
            $this->readState = $state;

            return $range;
        });
        $libraries = self::createStub(LibraryRepository::class);
        $libraries->method('listHiddenLibraryIds')->willReturn(Result::successWithArray([9]));
        $logger = self::createStub(LoggerInterface::class);
        $handler = new ResultHandler($logger);

        return (new StyleRangeController(new StyleRangeSuggestion($ranges, $libraries, $handler), $handler, $logger))
            ->suggest(new Request('GET', '/ui/media/style-range', $query));
    }
}
