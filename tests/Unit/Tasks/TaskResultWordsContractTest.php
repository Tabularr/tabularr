<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Tasks\Contracts\Task;
use App\Tasks\Execution\Models\TaskResultProfile;
use App\Tasks\Execution\Models\TaskResultWording;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\User\Find\FindUntrackedEpisodeFiles;
use PHPUnit\Framework\TestCase;
use Tests\Support\Tasks\TaskKeys;

/**
 * A Finder task names its results with `resultWords` and never with `changeVerb`, and no
 * other profile declares result words. The match word is the finder's change verb, so a
 * Finder that declared both would carry two answers to one question.
 */
final class TaskResultWordsContractTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    private const array WORD_KEYS = [TaskResultWording::WORD_MATCH, TaskResultWording::WORD_RELATED, TaskResultWording::WORD_NOT_MATCH, TaskResultWording::WORD_NONE, TaskResultWording::WORD_NOUN, TaskResultWording::WORD_NOUNS, TaskResultWording::WORD_ROW, TaskResultWording::WORD_ROWS, TaskResultWording::WORD_BLOCKED];

    /** Every registered finder declares a match word, including tasks hidden from the picker. */
    public function testEveryRegisteredFinderDeclaresAMatchWord(): void
    {
        $scanner = new TaskClassScanner();
        $finders = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            if ($definition->getResultProfile() !== TaskResultProfile::Finder) {
                continue;
            }
            $class = $definition->getClassName();
            $attribute = $scanner->getAttribute($class);
            self::assertInstanceOf(Task::class, $attribute, $class);
            $finders[$class] = $attribute;
        }
        self::assertGreaterThanOrEqual(20, count($finders), 'The registry must include visible and hidden finders.');

        $key = TaskKeys::of(FindUntrackedEpisodeFiles::class);
        self::assertSame(['missing', 'blank'], self::withoutMatchWord([
            'missing' => new Task(key: $key, label: 'Missing', writesFiles: false, resultProfile: TaskResultProfile::Finder),
            'blank' => new Task(key: $key, label: 'Blank', writesFiles: false, resultProfile: TaskResultProfile::Finder, resultWords: ['match' => ' ']),
        ]));
        self::assertSame([], self::withoutMatchWord($finders), 'Every registered Finder declares its own match word.');
    }

    /**
     * @param array<string, Task> $finders
     * @return list<string>
     */
    private static function withoutMatchWord(array $finders): array
    {
        $offenders = [];
        foreach ($finders as $class => $attribute) {
            if (trim($attribute->resultWords[TaskResultWording::WORD_MATCH] ?? '') === '') {
                $offenders[] = $class;
            }
        }
        return $offenders;
    }

    public function testAFinderDeclaresNoChangeVerb(): void
    {
        $offenders = [];
        foreach ($this->attributes() as $class => $attribute) {
            if ($attribute->resultProfile === TaskResultProfile::Finder && trim($attribute->changeVerb) !== '') {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders, 'A Finder task names its match in resultWords, not changeVerb.');
    }

    public function testOnlyAFinderDeclaresResultWords(): void
    {
        $offenders = [];
        foreach ($this->attributes() as $class => $attribute) {
            $words = $attribute->resultWords;
            unset($words[TaskResultWording::WORD_NOUN], $words[TaskResultWording::WORD_NOUNS], $words[TaskResultWording::WORD_ROW], $words[TaskResultWording::WORD_ROWS], $words[TaskResultWording::WORD_BLOCKED]);
            if ($attribute->resultProfile !== TaskResultProfile::Finder && $words !== []) {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders, 'Only a Finder task shows a Result column, so only it declares resultWords other than noun, nouns, row, rows, and blocked.');
    }

    public function testDeclaredWordsAreKnownKeysWithText(): void
    {
        $problems = [];
        foreach ($this->attributes() as $class => $attribute) {
            foreach ($attribute->resultWords as $key => $word) {
                if (!in_array($key, self::WORD_KEYS, true) || trim($word) === '') {
                    $problems[] = $class . ' ' . $key;
                }
            }
        }

        self::assertSame([], $problems, 'resultWords takes match, related, not_match, none, noun, nouns, row, rows, and blocked, each with a word.');
    }

    /**
     * A run that found nothing reads "None untracked" when the match word is an adjective, so a
     * finder whose match word is a noun declares its own words, because "None skips" is not
     * English.
     */
    public function testAFinderWhoseMatchWordIsANounNamesARunThatFoundNone(): void
    {
        $expected = [
            \App\Tasks\User\Check\CheckBrowserStreamSkips::class => 'no skips',
            \App\Tasks\User\Check\CheckKeyframeGaps::class => 'no long gaps',
            \App\Tasks\User\Find\FindTracksLongerThanVideo::class => 'no long tracks',
            \App\Tasks\User\Find\FindAudioStartOffsets::class => 'no offsets',
            \App\Tasks\User\Find\FindVideoStartOffsets::class => 'no offsets',
            \App\Tasks\User\Find\FindUntrackedEpisodeFiles::class => 'none untracked',
        ];
        $actual = [];
        foreach (array_keys($expected) as $class) {
            $attribute = $this->attributes()[$class];
            $actual[$class] = TaskResultWording::forProfile($attribute->resultProfile, resultWords: $attribute->resultWords)->none;
        }
        self::assertSame($expected, $actual);
    }

    /**
     * A task that counts in a noun declares its singular and its plural, because a count reads "1
     * skip" and "3 skips", and no rule makes one from the other. A finder whose match word is a
     * noun, which it shows by declaring how a run that found none reads, counts in a noun too,
     * because "1 skips" and "3 long track" are not English. A declaration with no plural fails.
     */
    public function testATaskThatCountsInANounDeclaresItsSingularAndItsPlural(): void
    {
        $key = TaskKeys::of(FindUntrackedEpisodeFiles::class);
        self::assertSame(['no plural', 'no singular', 'a noun finder with no noun'], self::withoutPlural([
            'no plural' => new Task(key: $key, label: 'A', writesFiles: false, resultProfile: TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'none' => 'No skips', 'noun' => 'skip']),
            'no singular' => new Task(key: $key, label: 'B', writesFiles: true, resultWords: ['nouns' => 'title folders']),
            'a noun finder with no noun' => new Task(key: $key, label: 'C', writesFiles: false, resultProfile: TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'none' => 'No skips']),
            'both' => new Task(key: $key, label: 'D', writesFiles: false, resultProfile: TaskResultProfile::Finder, resultWords: ['match' => 'Skips', 'none' => 'No skips', 'noun' => 'skip', 'nouns' => 'skips']),
            'an adjective' => new Task(key: $key, label: 'E', writesFiles: false, resultProfile: TaskResultProfile::Finder, resultWords: ['match' => 'Untracked']),
        ]));
        self::assertSame([], self::withoutPlural($this->attributes()));
    }

    /**
     * @param array<string, Task> $tasks
     * @return list<string>
     */
    private static function withoutPlural(array $tasks): array
    {
        $offenders = [];
        foreach ($tasks as $name => $attribute) {
            $noun = trim($attribute->resultWords[TaskResultWording::WORD_NOUN] ?? '');
            $nouns = trim($attribute->resultWords[TaskResultWording::WORD_NOUNS] ?? '');
            $countsANoun = $attribute->resultProfile === TaskResultProfile::Finder && trim($attribute->resultWords[TaskResultWording::WORD_NONE] ?? '') !== '';
            if (($noun === '') !== ($nouns === '') || ($countsANoun && $noun === '')) {
                $offenders[] = $name;
            }
        }

        return $offenders;
    }

    /** Each task that counts in a noun reads its own singular and plural. */
    public function testEachTaskThatCountsInANounReadsItsOwnWords(): void
    {
        $expected = [
            \App\Tasks\User\Check\CheckBrowserStreamSkips::class => ['skip', 'skips'],
            \App\Tasks\User\Check\CheckKeyframeGaps::class => ['long gap', 'long gaps'],
            \App\Tasks\User\Find\FindTracksLongerThanVideo::class => ['long track', 'long tracks'],
            \App\Tasks\User\Find\FindAudioStartOffsets::class => ['offset', 'offsets'],
            \App\Tasks\User\Find\FindVideoStartOffsets::class => ['offset', 'offsets'],
            \App\Tasks\User\Rename\SyncTitleFolderName::class => ['title folder', 'title folders'],
            \App\Tasks\User\Rename\TitleFolderReport::class => ['differing folder', 'differing folders'],
        ];
        $actual = [];
        foreach (array_keys($expected) as $class) {
            $attribute = $this->attributes()[$class];
            $wording = TaskResultWording::forProfile($attribute->resultProfile, $attribute->changeVerb, resultWords: $attribute->resultWords);
            $actual[$class] = [$wording->noun, $wording->nouns];
        }
        self::assertSame($expected, $actual);
    }

    /**
     * A task's words for what happened to the rows it left alone follow both "1 was" and "961
     * were" in its closing line, so they hold no word that agrees with one count only, as "left as
     * they were" does in "1 was left as they were".
     */
    public function testWhatHappenedToALeftRowReadsForOneRowAndForMany(): void
    {
        $agreeing = [];
        foreach ($this->attributes() as $class => $attribute) {
            $blocked = (string) ($attribute->resultWords[TaskResultWording::WORD_BLOCKED] ?? '');
            if (preg_match('/\b(they|them|their|it|its|was|were|is|are)\b/i', $blocked) === 1) {
                $agreeing[$class] = $blocked;
            }
        }

        self::assertSame([], $agreeing);
    }

    public function testFindUntrackedEpisodeFilesNamesItsResults(): void
    {
        $wording = (new TaskRegistry())->get(TaskKeys::of(FindUntrackedEpisodeFiles::class))?->getResultWording();

        self::assertSame(
            [TaskResultWording::WORD_MATCH => 'Untracked', TaskResultWording::WORD_RELATED => 'Related', TaskResultWording::WORD_NOT_MATCH => 'Tracked'],
            $wording?->resultWords(),
        );
        self::assertSame('untracked', $wording->changed);
    }

    /** @return array<string, Task> */
    private function attributes(): array
    {
        $scanner = new TaskClassScanner();
        $attributes = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute !== null) {
                $attributes[$class] = $attribute;
            }
        }
        self::assertNotEmpty($attributes, 'the task scan must find the user tasks');

        return $attributes;
    }
}
