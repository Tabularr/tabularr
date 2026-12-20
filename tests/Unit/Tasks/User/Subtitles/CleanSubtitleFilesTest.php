<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\User\Subtitles;

use App\Config\Config;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Models\ResultSubtype;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\MediaProcessing\Pipeline\Factories\TaskRunFileFactory;
use App\MediaProcessing\Pipeline\Models\TaskRunFile;
use App\MediaProcessing\Subtitles\SubtitleFile;
use App\MediaProcessing\Subtitles\SubtitlesWorkflow;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\ItemResolution;
use App\Tasks\Batch\Results\ProcessOutcome;
use App\Tasks\Execution\TaskRunOptions;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use DI\DependencyException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Subtitles\SubtitleFilePlanAdmissionFactory;

/**
 * CleanSubtitleFiles delegates the actual cleaning to SubtitlesWorkflow and translates the
 * outcome. CleanSubtitleFilesOptionsTest pins that the run's options reach the cleaner; this
 * mirror pins the translation: a clean is a "changed" outcome, a workflow failure
 * becomes a commandFailure, a workflow NO-OP is handed up untouched (an already-clean
 * subtitle is not an error), and a factory dependency error becomes a dependencyFailure.
 */
final class CleanSubtitleFilesTest extends TestCase
{
    /** A successful clean is reported as an evaluated + changed ProcessOutcome. */
    public function testCleanedSubtitleReportsChangedOutcome(): void
    {
        $result = $this->runWith(Result::success());

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isEvaluated());
        self::assertTrue($outcome->changed);
        self::assertTrue($outcome->needsUpdate, 'A changed sidecar asks for the update ticks of the run.');
    }

    /** A workflow failure is translated to a commandFailure. The task does not leak the subtype. */
    public function testWorkflowFailureBecomesCommandFailure(): void
    {
        $result = $this->runWith(Result::commandFailure('cleaning blew up'));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isCommandFailure());
        // The generic message keeps the subtype off the wire; the cause keeps the detail.
        $cause = $result->getCause();
        self::assertNotNull($cause);
        self::assertSame('cleaning blew up', $cause->getMessage());
    }

    /**
 * An already-clean subtitle is a no-op, and the no-op reaches processBatch intact.
 * It books that as `evaluated`. Reported as a failure (the old behavior), every run
 * over a clean library finished `completed_with_errors` with one bogus
 * "Subtitle cleaning failed." per file.
 */
    public function testWorkflowNoOpIsPassedThroughNotFailed(): void
    {
        $result = $this->runWith(Result::noOp('Subtitle is already clean.'));

        // isNoOp(), not assertFalse(isFailure()): the statuses are exclusive, and
        // isFailure()'s assert-if-true narrowing crashes phpstan's
        // ImpossibleCheckTypeMethodCallRule when it is the only status check here.
        self::assertTrue($result->isSuccess());
        self::assertInstanceOf(ProcessOutcome::class, $result->getValue());
        self::assertFalse($result->getValue()->changed);
        self::assertFalse($result->getValue()->wouldChange);
        self::assertSame('Subtitle is already clean.', $result->getMessage());
    }

    /**
     * A dry run that found work to do is a would-change outcome with a report of what a real
     * run would remove. Flattening it to a plain no-op would report it as "nothing to do".
     */
    public function testADryRunThatWouldCleanIsAWouldChangeOutcomeWithAReport(): void
    {
        $result = $this->runWith(Result::dryRunNoOp('Dry-run! Subtitle will be cleaned.'));

        self::assertTrue($result->isSuccess());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->wouldChange);
        self::assertFalse($outcome->changed);
        self::assertSame('Would clean the subtitle', $outcome->report?->summary);
    }

    /** A DI failure building the subtitle file surfaces as a dependencyFailure, never a bare crash. */
    public function testFactoryDependencyExceptionBecomesDependencyFailure(): void
    {
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createSubtitleFile')->willThrowException(new DependencyException('no service'));

        $result = $this->task($factory, self::createStub(SubtitlesWorkflow::class))
            ->processItem(new TaskRunFile('/library/Show/S01E01.en.srt'));

        self::assertTrue($result->isFailure());
        self::assertTrue($result->isSubtype(ResultSubtype::DependencyFailure));
    }

    /** @return iterable<string, array{string}> */
    public static function filesWithoutSubtitles(): iterable
    {
        yield 'no bytes' => [''];
        yield 'a byte order mark alone' => ["\xEF\xBB\xBF"];
        yield 'text with no cue' => ["held by another show\n"];
        yield 'an ASS file with no line of dialogue' => ["[Script Info]\nScriptType: v4.00+\n\n[Events]\nFormat: Layer, Start, End, Text\n"];
    }

    /**
     * A file that holds no cue has nothing to clean, so it is skipped with that reason before
     * the cleaner reads it, where the cleaner reported it as an error.
     */
    #[DataProvider('filesWithoutSubtitles')]
    public function testAFileThatHoldsNoSubtitlesIsSkipped(string $text): void
    {
        $path = sys_get_temp_dir() . '/clean-empty-' . bin2hex(random_bytes(4)) . '.en.srt';
        file_put_contents($path, $text);
        $workflow = self::createMock(SubtitlesWorkflow::class);
        $workflow->expects(self::never())->method('cleanSubtitle');
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createSubtitleFile')->willReturn(self::createStub(SubtitleFile::class));

        try {
            $result = $this->task($factory, $workflow)->processItem(new TaskRunFile($path));
        } finally {
            unlink($path);
        }

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertTrue($outcome->isSkipped());
        self::assertSame('The file holds no subtitles', $outcome->report?->summary);
    }

    // helpers

    /**
 * Runs the task over one subtitle with a workflow that returns $cleanResult.
 *
 * @param Result<mixed> $cleanResult
 * @return Result<mixed>
 */
    private function runWith(Result $cleanResult): Result
    {
        $workflow = self::createStub(SubtitlesWorkflow::class);
        // Result is final: the stub MUST return one, or the real ->log()/isFailureOrNoOp()
        // chain inside the task throws and masquerades as a plain failure.
        $workflow->method('cleanSubtitle')->willReturn($cleanResult);

        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createSubtitleFile')->willReturn(self::createStub(SubtitleFile::class));

        return $this->task($factory, $workflow)
            ->processItem(new TaskRunFile('/library/Show/S01E01.en.srt'));
    }

    /** @param array<string, mixed> $options */
    private function task(TaskRunFileFactory $factory, SubtitlesWorkflow $workflow, array $options = []): CleanSubtitleFiles
    {
        $runOptions = new TaskRunOptions();
        $runOptions->initialize($options);

        return new CleanSubtitleFiles(
            self::createStub(Config::class),
            self::createStub(LoggerInterface::class),
            self::createStub(ResultHandler::class),
            $factory,
            $workflow,
            $runOptions,
            SubtitleFilePlanAdmissionFactory::withoutPlan(),
            new \App\Core\Utils\SubtitleLanguageFromName(new \App\Core\Utils\LanguageUtils(), new \App\Core\Utils\LanguageMatcher(new \App\Core\Utils\LanguageUtils())),
            self::createStub(\App\Core\Files\OutputTempPathProvider::class),
            self::createStub(\App\MediaProcessing\Pipeline\Services\FileInstaller::class),
        );
    }

    public function testAMiddleEnglishSubtitleOutsideTheListIsNamedMiddleEnglish(): void
    {
        $factory = self::createStub(TaskRunFileFactory::class);
        $factory->method('createSubtitleFile')->willReturn(new SubtitleFile('/library/Episode.enm.srt', new \App\MediaProcessing\Subtitles\SubtitleCleanerFileData()));
        $workflow = self::createStub(SubtitlesWorkflow::class);
        $workflow->method('cleanSubtitle')->willReturn(Result::noOp('The filename language is outside the selection'));
        $task = $this->task($factory, $workflow, ['cleaning_languages' => ['en', 'und']]);

        $result = $task->processItem(new TaskRunFile('/library/Episode.enm.srt'));

        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(NameMark::fromStars('Middle English is outside *Subtitle Languages to Clean*'), $outcome->report?->summary);
    }

    /** @return iterable<string, array{string, string, bool, bool, bool}> */
    public static function reportPaths(): iterable
    {
        yield 'language' => ['language', NameMark::fromStars('French is outside *Subtitle Languages to Clean*'), false, false, false];
        yield 'clean' => ['clean', 'The subtitle is already clean', false, false, false];
        yield 'changed' => ['changed', 'Cleaned the subtitle', true, false, false];
        yield 'dry' => ['dry', 'Would clean the subtitle', false, true, false];
        yield 'factory' => ['factory', 'Could not read the subtitle', false, false, true];
        yield 'cleaner' => ['failure', 'Could not clean the subtitle', false, false, true];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('reportPaths')]
    public function testEachResultCarriesItsReport(string $path, string $summary, bool $changed, bool $dry, bool $failure): void
    {
        if ($path === 'language') {
            $factory = self::createStub(TaskRunFileFactory::class);
            $factory->method('createSubtitleFile')->willReturn(new SubtitleFile('/library/Episode.fr.srt', new \App\MediaProcessing\Subtitles\SubtitleCleanerFileData()));
            $workflow = self::createStub(SubtitlesWorkflow::class);
            $workflow->method('cleanSubtitle')->willReturn(Result::noOp('The filename language is outside the selection'));
            $result = $this->task($factory, $workflow)->processItem(new TaskRunFile('/library/Episode.fr.srt'));
        } elseif ($path === 'factory') {
            $factory = self::createStub(TaskRunFileFactory::class);
            $factory->method('createSubtitleFile')->willThrowException(new DependencyException('/private/input tool detail'));
            $result = $this->task($factory, self::createStub(SubtitlesWorkflow::class))->processItem(new TaskRunFile('/private/input.srt'));
        } else {
            $result = $this->runWith(match ($path) {
                'clean' => Result::noOp('already clean'),
                'dry' => Result::dryRunNoOp('would clean'),
                'failure' => Result::commandFailure('/private/input tool detail'),
                default => Result::success(),
            });
        }
        $tags = [];

        if ($failure) {
            self::assertTrue($result->isFailure());
            $report = FileReport::failure($result);
            self::assertSame($summary, $report->summary);
            self::assertStringNotContainsString('/private/', $report->summary);
            self::assertStringNotContainsString('tool detail', $report->summary);
            self::assertStringContainsString('tool detail', $report->details[0]->text);
            return;
        }
        self::assertTrue($result->isSuccess(), $result->getMessage());
        $outcome = $result->getValue();
        self::assertInstanceOf(ProcessOutcome::class, $outcome);
        self::assertSame(ItemResolution::Evaluated, $outcome->resolution);
        self::assertSame($changed, $outcome->changed);
        self::assertSame($dry, $outcome->wouldChange);
        self::assertFalse($outcome->matched);
        self::assertNotNull($outcome->report);
        self::assertSame($summary, $outcome->report->summary);
        $actual = [];
        foreach ($outcome->report->details as $detail) {
            if ($detail->kind === 'tags') {
                $actual[] = [$detail->label, $detail->tone];
                self::assertNotEmpty($detail->items);
            }
        }
        self::assertSame($tags, $actual);
    }

}
