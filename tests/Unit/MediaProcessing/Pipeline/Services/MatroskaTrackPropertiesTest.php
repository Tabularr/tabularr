<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Pipeline\Services;

use App\Core\Models\FileStop;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Models\RunStop;
use App\Core\Models\WorkStops;
use App\Core\Process\CommandLine;
use App\Core\Process\CommandRunner;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Services\MatroskaTrackProperties;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Logging\SpyLogger;
use Tests\Support\MatroskaBytes as Mkv;
use Tests\Support\Temp\CreatesTemporaryDirectories;
use Tests\Support\ToolPaths;

/** What an FFmpeg copy of a Matroska file leaves out of its tracks is set again, and nothing else is touched. */
final class MatroskaTrackPropertiesTest extends TestCase
{
    use CreatesTemporaryDirectories;

    private const string NAME = "\x53\x6E";
    private const string LANGUAGE = "\x22\xB5\x9C";
    private const string REGION = "\x22\xB5\x9D";
    private const string ENABLED = "\xB9";

    private string $dir;
    private SpyLogger $logger;

    /** @var list<list<string>> */
    private array $ran = [];

    protected function setUp(): void
    {
        $this->dir = $this->createTemporaryDirectory('track-properties');
        $this->logger = new SpyLogger();
    }

    /** The region of a language and a track that is not enabled, which FFmpeg reads neither of, each on its own track. */
    public function testTheRegionAndTheFlagFfmpegLeavesOutAreSetAgainOnTheirTracks(): void
    {
        $source = $this->file('source.mkv', [
            [self::NAME => 'Picture', self::LANGUAGE => 'eng'],
            [self::NAME => 'Español', self::LANGUAGE => 'spa', self::REGION => 'es-419'],
            [self::NAME => 'Described', self::LANGUAGE => 'eng', self::ENABLED => "\0"],
        ]);
        $copy = $this->file('copy.mkv', [
            [self::NAME => 'Picture', self::LANGUAGE => 'eng'],
            [self::NAME => 'Español', self::LANGUAGE => 'spa'],
            [self::NAME => 'Described', self::LANGUAGE => 'eng'],
        ]);

        self::assertTrue($this->properties()->restore($source, $copy)->isSuccess());

        self::assertSame([['mkvpropedit', $copy, '--edit', 'track:2', '--set', 'language-ietf=es-419', '--edit', 'track:3', '--set', 'flag-enabled=0']], $this->ran);
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning));
    }

    /** @return iterable<string, array{array<string, string>, array<string, string>, list<string>}> */
    public static function lost(): iterable
    {
        yield 'a title' => [[self::NAME => 'Stereo'], [], ['name=Stereo']];
        yield 'a language' => [[self::LANGUAGE => 'fre'], [self::LANGUAGE => 'und'], ['language=fre']];
        yield 'a language with its region, whose region is set last' => [[self::LANGUAGE => 'por', self::REGION => 'pt-BR'], [self::LANGUAGE => 'und'], ['language=por', 'language-ietf=pt-BR']];
        yield 'a region that setting the language takes away' => [[self::LANGUAGE => 'por', self::REGION => 'pt-BR'], [self::LANGUAGE => 'und', self::REGION => 'pt-BR'], ['language=por', 'language-ietf=pt-BR']];
        yield 'default off, which Matroska takes as on unless said' => [["\x88" => "\0"], [], ['flag-default=0']];
        yield 'forced' => [["\x55\xAA" => "\1"], ["\x55\xAA" => "\0"], ['flag-forced=1']];
        yield 'hearing impaired' => [["\x55\xAB" => "\1"], [], ['flag-hearing-impaired=1']];
        yield 'visual impaired' => [["\x55\xAC" => "\1"], [], ['flag-visual-impaired=1']];
        yield 'text descriptions' => [["\x55\xAD" => "\1"], [], ['flag-text-descriptions=1']];
        yield 'original' => [["\x55\xAE" => "\1"], [], ['flag-original=1']];
        yield 'commentary' => [["\x55\xAF" => "\1"], [], ['flag-commentary=1']];
        yield 'a flag said as off is one not said' => [["\x55\xAE" => "\0", self::ENABLED => "\1"], [], []];
        yield 'a language not said is English' => [[], [self::LANGUAGE => 'eng'], []];
    }

    /**
     * @param array<string, string> $source
     * @param array<string, string> $copy
     * @param list<string> $set
     */
    #[DataProvider('lost')]
    public function testEachPropertyThatDiffersIsSetAndNoOther(array $source, array $copy, array $set): void
    {
        self::assertTrue($this->properties()->restore($this->file('source.mkv', [$source]), $this->file('copy.mkv', [$copy]))->isSuccess());

        $said = array_values(array_filter($this->ran[0] ?? [], static fn(string $argument): bool => str_contains($argument, '=')));
        self::assertSame($set, $said);
        self::assertCount($set === [] ? 0 : 1, $this->ran);
    }

    /** A machine without mkvpropedit keeps its copy, and the log says what the copy lacks. */
    public function testACopyThatCannotBeEditedIsKeptAndLogged(): void
    {
        $copy = $this->file('copy.mkv', [[]]);
        $result = $this->properties(Result::dependencyFailure('mkvpropedit was not found'))->restore($this->file('source.mkv', [[self::REGION => 'en-GB']]), $copy);

        self::assertTrue($result->isSuccess());
        self::assertFileExists($copy);
        self::assertCount(1, $this->logger->messagesAt(LogLevel::Warning));
        self::assertStringContainsString("the regions of its tracks' languages", $this->logger->messagesAt(LogLevel::Warning)[0]);
        self::assertStringContainsString('mkvpropedit was not found', $this->logger->messagesAt(LogLevel::Warning)[0]);
    }

    /**
     * A time limit or a Stop that ended the edit is the answer, whether or not the tracks are still
     * there, because the copy would otherwise be kept without what nobody finished setting again.
     */
    public function testAnEditATimeLimitOrAStopEndedIsAFailureWithThatAsItsCause(): void
    {
        $source = $this->file('source.mkv', [[self::REGION => 'en-GB'], []]);
        foreach ([RunStop::TimeLimit, RunStop::Stop, FileStop::TimeLimit] as $stop) {
            foreach ([[[], []], [[]]] as $left) {
                $copy = $this->file('copy.mkv', [[], []]);
                $result = $this->properties(Result::commandFailure('mkvpropedit was ended')->withFailureReason($stop), fn(): string => $this->file('copy.mkv', $left))->restore($source, $copy);

                self::assertTrue($result->isFailure());
                self::assertSame($stop, WorkStops::in($result));
            }
        }
        self::assertSame([], $this->logger->messagesAt(LogLevel::Warning), 'The run says what ended it, and nothing is kept that a warning could be about.');
    }

    /**
     * mkvpropedit takes the old list of tracks out before it writes the new one, so on a full disk it
     * left a copy with no track, which must not be kept in place of the original.
     */
    public function testACopyAFailedEditLeftWithoutItsTracksIsAFailure(): void
    {
        $source = $this->file('source.mkv', [[self::REGION => 'en-GB'], []]);
        foreach (['no list of tracks' => null, 'a track fewer' => [[]]] as $left) {
            $copy = $this->file('copy.mkv', [[], []]);
            $result = $this->properties(Result::commandFailure("Updating the 'Tracks' element failed"), function () use ($copy, $left): void {
                $left === null ? file_put_contents($copy, Mkv::file(Mkv::element(Mkv::INFO, ''), Mkv::cluster(0, 'sound'))) : $this->file('copy.mkv', $left);
            })->restore($source, $copy);

            self::assertTrue($result->isFailure());
            self::assertSame('mkvpropedit left a copy without its tracks', $result->getMessage());
        }
    }

    /** The tracks are compared by their places, so a copy with another number of them is not edited. */
    public function testACopyWithOtherTracksIsNotEdited(): void
    {
        self::assertTrue($this->properties()->restore($this->file('source.mkv', [[], [self::REGION => 'en-GB']]), $this->file('copy.mkv', [[]]))->isSuccess());

        self::assertSame([], $this->ran);
        self::assertStringContainsString('The copy has 1 track and the source 2 tracks', $this->logger->messagesAt(LogLevel::Warning)[0] ?? '');
    }

    /** @param Result<null>|null $answer */
    private function properties(?Result $answer = null, ?\Closure $leaves = null): MatroskaTrackProperties
    {
        $runner = self::createStub(CommandRunner::class);
        $runner->method('run')->willReturnCallback(function (CommandLine $command) use ($answer, $leaves): Result {
            $this->ran[] = $command->argv();
            ($leaves ?? static fn(): null => null)();

            return $answer ?? Result::success();
        });

        return new MatroskaTrackProperties($runner, ToolPaths::offPath(), new ResultHandler($this->logger), $this->logger);
    }

    /** @param list<array<string, string>> $tracks */
    private function file(string $name, array $tracks): string
    {
        $entries = '';
        foreach ($tracks as $position => $fields) {
            $entries .= Mkv::track($position + 1, 2, $fields);
        }
        $path = $this->dir . '/' . $name;
        file_put_contents($path, Mkv::file(Mkv::element(Mkv::INFO, ''), Mkv::element(Mkv::TRACKS, $entries), Mkv::cluster(0, 'sound')));

        return $path;
    }
}
