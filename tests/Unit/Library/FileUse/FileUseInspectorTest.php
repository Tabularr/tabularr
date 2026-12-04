<?php

declare(strict_types=1);

namespace Tests\Unit\Library\FileUse;

use App\Library\FileUse\FileUseInspector;
use App\Library\FileUse\FileUseProbe;
use App\Library\FileUse\FileUseState;
use App\Library\FileUse\FileUseVerdict;
use PHPUnit\Framework\TestCase;

/**
 * The composition rules that make the probe set safe to run per file:
 *
 *  - the FIRST InUse short-circuits, so an expensive probe is never paid for
 *    once a cheap one has already settled the question;
 *  - Unknown never outranks a definite answer, but does survive when nothing
 *    found a writer, that distinction is the whole point of the enum, and
 *    collapsing it back into Free is the fail-open bug this replaced.
 */
final class FileUseInspectorTest extends TestCase
{
    public function testFirstInUseWinsAndLaterProbesAreNeverConsulted(): void
    {
        $later = new RecordingProbe(FileUseVerdict::free('later'));

        $inspector = new FileUseInspector([
            new RecordingProbe(FileUseVerdict::free('first')),
            new RecordingProbe(FileUseVerdict::inUse('second', 'a writer has it')),
            $later,
        ]);

        $verdict = $inspector->inspect('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame('second', $verdict->source);
        self::assertSame(0, $later->calls, 'a settled question must not pay for the remaining probes');
    }

    public function testAnInUseFoundAfterAnUnknownStillWins(): void
    {
        $inspector = new FileUseInspector([
            new RecordingProbe(FileUseVerdict::unknown('tdarr', 'no answer')),
            new RecordingProbe(FileUseVerdict::inUse('mtime', 'modified 2s ago')),
        ]);

        $verdict = $inspector->inspect('/library/Film.mkv');

        self::assertSame(FileUseState::InUse, $verdict->state);
        self::assertSame('mtime', $verdict->source, 'a definite answer outranks a blind probe');
    }

    public function testAnUnknownSurvivesWhenNothingFoundAWriter(): void
    {
        $inspector = new FileUseInspector([
            new RecordingProbe(FileUseVerdict::free('mtime')),
            new RecordingProbe(FileUseVerdict::unknown('tdarr', 'Tdarr did not answer')),
        ]);

        $verdict = $inspector->inspect('/library/Film.mkv');

        self::assertSame(
            FileUseState::Unknown,
            $verdict->state,
            '"we could not check" must not be reported as "the file is free"',
        );
        self::assertSame('tdarr', $verdict->source);
    }

    public function testAllProbesFreeReadsAsFree(): void
    {
        $inspector = new FileUseInspector([
            new RecordingProbe(FileUseVerdict::free('mtime')),
            new RecordingProbe(FileUseVerdict::free('tdarr')),
        ]);

        self::assertSame(FileUseState::Free, $inspector->inspect('/library/Film.mkv')->state);
    }

    public function testNoProbesConfiguredReadsAsFree(): void
    {
        self::assertSame(FileUseState::Free, (new FileUseInspector([]))->inspect('/library/Film.mkv')->state);
    }

    public function testAnEmptyPathIsUnknownAndConsultsNoProbe(): void
    {
        $probe = new RecordingProbe(FileUseVerdict::free('mtime'));

        $verdict = (new FileUseInspector([$probe]))->inspect('');

        self::assertSame(FileUseState::Unknown, $verdict->state);
        self::assertSame(0, $probe->calls);
    }

    public function testDescribeCarriesBothReasonAndProvenanceForTheLogLine(): void
    {
        $verdict = FileUseVerdict::inUse('mtime', 'modified 4s ago');

        self::assertSame('modified 4s ago (mtime)', $verdict->describe());
    }
}

/** A probe that returns a fixed verdict and counts how often it was asked. */
final class RecordingProbe implements FileUseProbe
{
    public int $calls = 0;

    public function __construct(private readonly FileUseVerdict $verdict) {}

    #[\Override]
    public function probe(string $path): FileUseVerdict
    {
        $this->calls++;
        return $this->verdict;
    }
}
