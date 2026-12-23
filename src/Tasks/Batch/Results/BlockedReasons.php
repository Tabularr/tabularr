<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Results;

use App\Core\Database\SqlFragment;
use App\Core\Database\SqlPlaceholderAllocator;
use App\Core\Files\WritePolicy;
use App\Core\Process\ToolAvailability;
use App\Core\Utils\NameMark;

/**
 * Whether the reason a run gave for leaving a file says that the task could not do its work on
 * it, such as a name that is taken, rather than that the file needed nothing.
 *
 * A run stores the reason as text, so the answer comes from the task's own declarations: a
 * constant whose {@see SkipReason} is `blocked`, with each placeholder standing for any text. A
 * second sentence is advice that names an option, so a run from before that option's rename is
 * matched by the first sentence alone, unless a reason of the task that is not blocked opens with
 * the same sentence, where only the whole text tells the two apart. A placeholder can stand for
 * another reason's words, so a text can match two reasons, and the one with more text of its own
 * decides, blocked or not.
 * The engine's own reasons and a read only refusal are the same for every task.
 */
final class BlockedReasons
{
    /** The engine's reasons that say a file was not worked on though it was asked for. */
    private const array ENGINE = [
        FileReport::REASON_NOT_FOUND,
        FileReport::REASON_OUTSIDE_LIBRARY,
        FileReport::REASON_GONE_BEFORE_CHANGE,
        FileReport::REASON_LEFT_FOLDERS,
        FileReport::REASON_LEFT_LIBRARIES,
        FileReport::REASON_NOW_READ_ONLY,
        FileReport::REASON_OTHER_KIND,
        FileReport::REASON_NOW_FILTERED,
        FileReport::REASON_REPLACED,
        WritePolicy::GLOBAL_READ_ONLY_MESSAGE,
    ];

    /** How the write refusals that name a folder start. */
    private const array ENGINE_STARTS = [WritePolicy::LIBRARY_READ_ONLY_START, WritePolicy::NOT_WRITABLE_START];

    /**
     * The engine's reasons for a file a tool it needs cannot run for, each with `%s` standing for
     * the tool's label. The file waits for the tool, as a file a model that is not installed left
     * waits for the model, so Retry Blocked runs it again once the tool runs.
     */
    private const array ENGINE_TOOL_SHAPES = [FileReport::REASON_TOOL_CANNOT_RUN, ToolAvailability::NOT_INSTALLED];

    /**
     * The words a run stored before a blocked reason was reworded, keyed by the reason now.
     * A run keeps the text it stored, so its blocked files still read as blocked. A placeholder
     * stands for any text in both.
     */
    private const array EARLIER = [
        WritePolicy::NOT_WRITABLE_START => 'The app cannot write to ',
        'Tabularr has no quality profile for this title' => 'The app has no quality profile for this title',
        "Allow Locking Metadata is off in Tabularr's {server} connection" => '{server} does not let Tabularr lock metadata',
        "Allow Writing Watch History is off in Tabularr's {server} connection" => '{server} does not let Tabularr write watch history',
        '{file} changed after *Edit Subtitles* read it, so it was left as it is. Open it in *Edit Subtitles* again' => 'Changed after its preview',
        'No Plex library holds the series or its folder' => 'No Plex library holds the series',
        'Tabularr does not know the quality profile of this title, so it has to be added in {manager} by hand' => 'No media manager held this title',
        'An MP4 cannot hold this edit, because it needs a *Default* {kind} track. Turn on *Convert Unsupported Videos to MKV* to edit it' => 'Track edits skip this file because MP4 requires a *Default* {kind} track. *Convert to MKV* first',
    ];

    /**
     * The blocked reasons no task gives any more. A run keeps the text it stored, so a file it left
     * for one of them still reads as blocked.
     */
    private const array NO_LONGER_GIVEN = [
        'The title is not shortened, because the folder name holds no ID a media server reads',
        'No picture subtitle track of the video can be converted',
        'Every undetermined subtitle track is a picture subtitle Tabularr cannot read',
        'A tool it needs cannot run',
        'The read of the audio was stopped',
        'No subtitle file beside the video can be embedded',
        'The check could not judge the language of any subtitle',
        'The file trades names in a circle with other files of this run',
        'Two files would trade names',
        'The file is not inside a title folder',
    ];

    /** The blocked reasons no task gives any more that name something, each with `%s` standing for it. */
    private const array NO_LONGER_GIVEN_SHAPES = ['No black screen or chapter mark near %s, so the file is not split'];

    /** @var array<string, list<array{parts: non-empty-list<string>, blocked: bool}>> each task's reasons as {@see declared()} orders them */
    private static array $declared = [];

    /**
     * The engine's reasons and the ones no task gives any more, each as a run stores it now, with
     * its names in their `NameMark`, and as a run stored it before the reason marked its names.
     *
     * @return list<string>
     */
    private static function engineReasons(): array
    {
        $reasons = [];
        foreach ([...self::ENGINE, ...self::NO_LONGER_GIVEN] as $reason) {
            $reasons[] = $reason;
            $reasons[] = NameMark::plain($reason);
        }

        return array_values(array_unique($reasons));
    }

    /** @param string $taskClass the run's task class, or empty for a task the registry no longer holds */
    public static function contain(string $taskClass, string $reason): bool
    {
        if (\in_array($reason, self::engineReasons(), true) || array_any(self::withEarlier(self::ENGINE_STARTS), static fn(string $start): bool => str_starts_with($reason, $start))) {
            return true;
        }
        foreach ([...self::ENGINE_TOOL_SHAPES, ...self::NO_LONGER_GIVEN_SHAPES] as $shape) {
            [$before, $after] = explode('%s', rtrim($shape, '.'), 2);
            if (\strlen($reason) > \strlen($before . $after) && str_starts_with($reason, $before) && str_ends_with($reason, $after)) {
                return true;
            }
        }
        // The first shape the text has decides, as the first arm of the CASE in condition() does.
        foreach (self::$declared[$taskClass] ??= self::declared($taskClass) as $shape) {
            if (preg_match('/\A' . implode('.+', array_map(static fn(string $part): string => preg_quote($part, '/'), $shape['parts'])) . '\z/s', $reason) === 1) {
                return $shape['blocked'];
            }
        }

        return false;
    }

    /**
     * {@see contain()} as a condition over a column of reasons, for a count or a page of files.
     *
     * @param string $column an identifier, never input
     */
    public static function condition(string $taskClass, string $column, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $declared = self::$declared[$taskClass] ??= self::declared($taskClass);
        $engine = SqlFragment::merge(
            ' OR ',
            SqlFragment::inList($column, self::engineReasons(), $allocator),
            self::anyGlob($column, [
                ...array_map(static fn(string $start): string => self::globText($start) . '*', self::withEarlier(self::ENGINE_STARTS)),
                ...array_map(static fn(string $shape): string => self::glob(explode('%s', rtrim($shape, '.'), 2)), [...self::ENGINE_TOOL_SHAPES, ...self::NO_LONGER_GIVEN_SHAPES]),
            ], $allocator),
        );
        if ($declared === []) {
            return SqlFragment::merge('', SqlFragment::raw('('), $engine, SqlFragment::raw(')'));
        }
        $arms = [];
        foreach ($declared as $shape) {
            $arms[] = SqlFragment::merge(
                '',
                SqlFragment::raw(' WHEN '),
                self::anyGlob($column, [self::glob($shape['parts'])], $allocator),
                SqlFragment::raw($shape['blocked'] ? ' THEN 1' : ' THEN 0'),
            );
        }

        return SqlFragment::merge('', SqlFragment::raw('('), $engine, SqlFragment::raw(' OR CASE'), ...[...$arms, SqlFragment::raw(' ELSE 0 END)')]);
    }

    /** @param list<string> $globs */
    private static function anyGlob(string $column, array $globs, SqlPlaceholderAllocator $allocator): SqlFragment
    {
        $tests = [];
        foreach ($globs as $glob) {
            $name = $allocator->next();
            $tests[] = new SqlFragment("{$column} GLOB {$name}", [$name => [$glob, SQLITE3_TEXT]]);
        }

        return SqlFragment::merge(' OR ', ...$tests);
    }

    /**
     * The shapes of the task's reasons, the one with the most text of its own first. A shape is the
     * reason's text parted at each placeholder, where any text stands.
     *
     * @return list<array{parts: non-empty-list<string>, blocked: bool}>
     */
    private static function declared(string $taskClass): array
    {
        $blocked = [];
        $neutral = [];
        // A parent's private constants are not its child's, so each class is asked in turn.
        for ($class = class_exists($taskClass) ? new \ReflectionClass($taskClass) : false; $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getReflectionConstants() as $constant) {
                $text = $constant->getValue();
                $declared = ($constant->getAttributes(SkipReason::class)[0] ?? null)?->newInstance();
                if ($declared === null || !is_string($text)) {
                    continue;
                }
                if ($declared->blocked) {
                    array_push($blocked, ...self::withEarlier([$text]));
                } else {
                    $neutral[] = $text;
                }
            }
        }

        $shapes = [];
        foreach ($blocked as $text) {
            foreach (self::markedAndPlain($text) as $spelling) {
                $shapes[] = ['parts' => self::parts($spelling), 'blocked' => true];
            }
        }
        $openings = array_map(self::opening(...), $neutral);
        foreach ($blocked as $text) {
            if (!str_contains($text, '. ') || \in_array(self::opening($text), $openings, true)) {
                continue;
            }
            // The advice after the first sentence may have been reworded since the run stored it.
            foreach (self::markedAndPlain($text) as $spelling) {
                $shapes[] = ['parts' => self::parts(explode('. ', $spelling, 2)[0] . '. {advice}'), 'blocked' => true];
            }
        }
        foreach ($neutral as $text) {
            foreach (self::markedAndPlain($text) as $spelling) {
                $shapes[] = ['parts' => self::parts($spelling), 'blocked' => false];
            }
        }
        usort($shapes, static fn(array $a, array $b): int => \strlen(implode('', $b['parts'])) <=> \strlen(implode('', $a['parts'])));

        return $shapes;
    }

    /** The first sentence of a declared text in its plain names, with its placeholders left out, to compare with another's. */
    private static function opening(string $text): string
    {
        return implode("\0", self::parts(explode('. ', NameMark::plain(NameMark::fromStars($text)), 2)[0]));
    }

    /**
     * The text parted at each placeholder.
     *
     * @return non-empty-list<string>
     */
    private static function parts(string $text): array
    {
        $parts = preg_split(TaskSkip::PLACEHOLDER, $text);

        return $parts === false || $parts === [] ? [$text] : $parts;
    }

    /**
     * The parts as a GLOB pattern, with some text between each two.
     *
     * @param list<string> $parts
     */
    private static function glob(array $parts): string
    {
        return implode('?*', array_map(self::globText(...), $parts));
    }

    /**
     * The declared text as a run stores it, with each name it writes between asterisks in its
     * {@see NameMark}, and as a run stored it before the text marked its names, so a file of an
     * earlier run reads the same.
     *
     * @return list<string>
     */
    private static function markedAndPlain(string $text): array
    {
        $marked = NameMark::fromStars($text);

        return array_values(array_unique([$marked, NameMark::plain($marked)]));
    }

    /**
     * The texts, each followed by the words a run stored before it, when it had others.
     *
     * @param list<string> $texts
     * @return list<string>
     */
    private static function withEarlier(array $texts): array
    {
        $spellings = [];
        foreach ($texts as $text) {
            $spellings[] = $text;
            if (isset(self::EARLIER[$text])) {
                $spellings[] = self::EARLIER[$text];
            }
        }

        return $spellings;
    }

    /** The text with the characters GLOB reads as wildcards taken literally. */
    private static function globText(string $text): string
    {
        return strtr($text, ['*' => '[*]', '?' => '[?]', '[' => '[[]']);
    }
}
