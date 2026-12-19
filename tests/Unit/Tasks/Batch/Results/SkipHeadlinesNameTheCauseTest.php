<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Batch\Results;

use App\Tasks\Batch\Results\SkipReason;
use App\Tasks\Batch\Results\TaskSkip;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A file's highlighted line is the reason the task gave for it, and it names the cause the person
 * needs. A task that leaves parts of a file, such as its tracks, for causes it names in a line for
 * each part gathers them with {@see TaskSkip::fromNotes()}, which makes the cause the reason where
 * every part gives the same one. A general reason, such as "No track of the video can be
 * converted", stands only where the parts give different causes, and then says how many parts were
 * left and for how many causes.
 *
 * Run #9915 left 2,660 files under "No picture subtitle track of the video can be converted", with
 * the missing English model that was the cause of each in the gray line below it, which is the
 * fault this test keeps out of every task.
 */
final class SkipHeadlinesNameTheCauseTest extends TestCase
{
    /**
     * The functions that add lines to a declared reason in a loop where the reason already names
     * the cause, so the lines are facts about it rather than causes of their own, keyed by the
     * source file and the function, with why.
     */
    private const array FACT_LINES = [
        'src/Tasks/TrackRemoval/AbstractTrackRemovalTask.php::withDetails' => 'The refusal names its cause, and the lines list the tracks the file keeps and why the selection took them.',
        'src/Tasks/TrackSelection/SubtitleTrackSelection.php::skip' => 'The task\'s reason names its cause, and the lines say how the run chose the source tracks.',
        'src/Tasks/User/Check/CheckBrowserStreamSkips.php::processItem' => 'The file is within the limit, which the reason says, and the lines are what the check measured.',
        'src/Tasks/User/Check/CheckKeyframeGaps.php::processItem' => 'The file is within the limit, which the reason says, and the lines are what the check measured.',
        'src/Tasks/User/Check/CheckSubtitleLanguages.php::unflagged' => 'The reason says every subtitle is blank, and each line names one of them.',
        'src/Tasks/User/Find/AbstractDuplicateVideoFinder.php::processItem' => 'The reason says whether the other copies are versions or could not be compared, and the lines name the copies.',
        'src/Tasks/User/Find/FindMixedAudioLanguage.php::withTags' => 'The lines are the values the finder read, as tags.',
        'src/Tasks/User/Find/FindMixedReleaseGroups.php::withTags' => 'The lines are the values the finder read, as tags.',
        'src/Tasks/User/Find/FindMixedResolution.php::withResolutionTags' => 'The lines are the values the finder read, as tags.',
        'src/Tasks/User/Find/FindMixedStreamingPlatforms.php::withTags' => 'The lines are the values the finder read, as tags.',
        'src/Tasks/User/Find/FindMixedVideoQuality.php::withTags' => 'The lines are the values the finder read, as tags.',
        'src/Tasks/User/Manage/SplitMultiEpisodeFile.php::processItem' => 'The reason names the cut nothing confirms, and the lines are the notes of the search for it.',
        'src/Tasks/User/Metadata/AbstractMetadataLockTask.php::refused' => 'Each refusal names its own cause, and the lines are what the server answered.',
        'src/Tasks/User/Metadata/AbstractPlexmatchTask.php::refused' => 'Each refusal names its own cause, and the lines are what the server answered.',
        'src/Tasks/User/Subtitles/CleanEmbeddedSubtitles.php::nothingCleaned' => 'The reason names the cause of the tracks left, the first in the report\'s order where they differ, and each line names a track under its own cause.',
        'src/Tasks/User/Subtitles/EmbedSubtitles.php::processItem' => 'The reason says the video carries every subtitle already, and the lines name the files left out and why they stay.',
        'src/Tasks/User/Subtitles/FixEmbeddedSubtitles.php::nothingFixed' => 'The reason says the tracks need no fix, and the lines name what each kept.',
        'src/Tasks/User/Subtitles/SkipsVideosTheConversionLeft.php::nothingConverted' => 'The reason names the cause of the tracks left, the first in the report\'s order where they differ, and each line names a track under its own cause.',
        'src/Tasks/User/Subtitles/SyncEmbeddedSubtitles.php::processItem' => 'The reason names the cause of the tracks left, the first in the report\'s order where they differ, and each line names a track under its own cause.',
        'src/Tasks/User/Subtitles/TrimSubtitlesToVideoDuration.php::nothingTrimmed' => 'The reason names the cause of the tracks left, the first in the report\'s order where they differ, and each line names a track under its own cause.',
    ];

    /**
     * The words of a general reason that leaves its cause to the lines below it. Such a reason is
     * built with {@see TaskSkip::fromNotes()} and says how many parts were left and for how many
     * causes instead.
     */
    private const string LEAVES_THE_CAUSE_BELOW = '/\bfor the reasons? (?:the report gives|each line gives|given below)\b|\bcan be converted\b|\bcan be read\b(?=$)/i';

    /**
     * Every loop that adds a line to a declared reason is either a gathering of notes, which goes
     * through {@see TaskSkip::fromNotes()}, or listed in {@see FACT_LINES} with why the reason
     * already names the cause.
     */
    public function testNoTaskHangsTheCausesOfItsPartsUnderAReasonOfItsOwn(): void
    {
        $found = [];
        foreach (self::taskSources() as $path => $source) {
            foreach (self::linesAddedInALoop($source) as $function) {
                $key = $path . '::' . $function;
                if (!isset(self::FACT_LINES[$key])) {
                    $found[] = $key;
                }
            }
        }

        self::assertSame([], $found, 'These add a line for each part under a declared reason. Gather the parts with TaskSkip::fromNotes(), so a cause every part shares heads the report, or list the function in FACT_LINES with why its reason names the cause already.');
    }

    /** Each listed function still adds lines in a loop, so the list holds no function that is gone. */
    public function testEveryListedFunctionStillAddsLinesInALoop(): void
    {
        $present = [];
        foreach (self::taskSources() as $path => $source) {
            foreach (self::linesAddedInALoop($source) as $function) {
                $present[] = $path . '::' . $function;
            }
        }

        self::assertSame([], array_values(array_diff(array_keys(self::FACT_LINES), $present)));
    }

    /**
     * Every declared reason of every task is read: one worded to leave its cause to the lines below
     * it is a general reason of {@see TaskSkip::fromNotes()}, never built on its own, and every general
     * reason says how many parts were left and for how many causes.
     */
    public function testEveryGeneralReasonStandsOnlyWhereThePartsGiveDifferentCauses(): void
    {
        $sources = self::taskSources();
        $faults = [];
        foreach (self::declaredReasons() as $label => [$name, $text, $path]) {
            $source = $sources[$path] ?? '';
            $general = preg_match('/TaskSkip::fromNotes\(\s*(?:self|static|parent)::' . $name . '\b/', $source) === 1;
            if ($general && preg_match('/TaskSkip::of\(\s*(?:self|static|parent)::' . $name . '\b/', $source) === 1) {
                $faults[] = $label . ' is a general reason of TaskSkip::fromNotes() and is also built on its own, where it would stand over a cause.';
            }
            if ($general && array_diff(['count', 'reasons'], TaskSkip::placeholders($text)) !== []) {
                $faults[] = $label . ' is a general reason, so it says how many parts were left and for how many causes with {count} and {reasons}.';
            }
            if (!$general && preg_match(self::LEAVES_THE_CAUSE_BELOW, $text) === 1) {
                $faults[] = $label . ' leaves its cause to the lines below it: "' . $text . '". Gather the parts with TaskSkip::fromNotes().';
            }
        }

        self::assertSame([], $faults);
    }

    /**
     * The source of every PHP file under src/Tasks, keyed by its path from the repository root, which
     * holds every task, its parents, and the traits it uses.
     *
     * @return array<string, string>
     */
    private static function taskSources(): array
    {
        $root = dirname(__DIR__, 5);
        $sources = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/src/Tasks', \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            if ($file instanceof \SplFileInfo && $file->getExtension() === 'php') {
                $path = str_replace('\\', '/', substr($file->getPathname(), strlen($root) + 1));
                $sources[$path] = (string) file_get_contents($file->getPathname());
            }
        }
        ksort($sources);

        return $sources;
    }

    /**
     * The functions of `$source` that add a line to a declared reason in a loop: a variable that
     * holds a {@see TaskSkip}, given a detail for each item of a list.
     *
     * @return list<string>
     */
    private static function linesAddedInALoop(string $source): array
    {
        preg_match_all('/foreach\s*\([^{]*\)\s*\{\s*\$(\w+)\s*=\s*\$\1->withDetail\(/', $source, $loops, PREG_OFFSET_CAPTURE);
        $functions = [];
        foreach ($loops[0] as $index => [, $offset]) {
            $variable = $loops[1][$index][0];
            $before = substr($source, 0, $offset);
            if (preg_match_all('/function\s+(\w+)\s*\(/', $before, $named, PREG_OFFSET_CAPTURE) === 0) {
                continue;
            }
            $last = \count($named[0]) - 1;
            $body = substr($before, $named[0][$last][1]);
            $name = [1 => $named[1][$last][0]];
            $holdsASkip = preg_match('/\$' . $variable . '\s*=\s*[^;]*?TaskSkip::(?:of|fromNotes)\(/s', $body) === 1
                || preg_match('/TaskSkip\s+\$' . $variable . '\b/', $body) === 1;
            if ($holdsASkip) {
                $functions[] = $name[1] ?? '';
            }
        }

        return array_values(array_unique($functions));
    }

    /**
     * Every reason every built-in task declares, with its parents', keyed by its class and name,
     * each with its name, its text, and the path of the file that declares it.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private static function declaredReasons(): array
    {
        $root = str_replace('\\', '/', dirname(__DIR__, 5));
        $reasons = [];
        foreach ((new TaskRegistry())->builtIn() as $definition) {
            $class = $definition->getClassName();
            for ($reflection = class_exists($class) ? new \ReflectionClass($class) : false; $reflection !== false; $reflection = $reflection->getParentClass()) {
                foreach ([$reflection, ...array_values($reflection->getTraits())] as $declaring) {
                    foreach ($declaring->getReflectionConstants() as $constant) {
                        $text = $constant->getValue();
                        if (!\is_string($text) || $constant->getAttributes(SkipReason::class) === [] || $constant->getDeclaringClass()->getName() !== $declaring->getName()) {
                            continue;
                        }
                        $file = str_replace('\\', '/', (string) $declaring->getFileName());
                        $reasons[$declaring->getName() . '::' . $constant->getName()] = [$constant->getName(), $text, ltrim(substr($file, strlen($root)), '/')];
                    }
                }
            }
        }
        ksort($reasons);

        return $reasons;
    }
}
