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
 * matched by the first sentence alone.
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
        'No subtitle file beside the video can be embedded',
        'The check could not judge the language of any subtitle',
    ];

    /** @var array<string, array{pattern: string, globs: list<string>, neutral: list<string>}> each task's blocked reasons and its other texts */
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
        foreach (self::ENGINE_TOOL_SHAPES as $shape) {
            [$before, $after] = explode('%s', rtrim($shape, '.'), 2);
            if (\strlen($reason) > \strlen($before . $after) && str_starts_with($reason, $before) && str_ends_with($reason, $after)) {
                return true;
            }
        }
        $declared = self::$declared[$taskClass] ??= self::declared($taskClass);

        // A placeholder can stand for another reason's words, so a text declared as it is wins.
        return $declared['pattern'] !== '' && !\in_array($reason, $declared['neutral'], true) && preg_match($declared['pattern'], $reason) === 1;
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
                ...array_map(static fn(string $shape): string => implode('?*', array_map(self::globText(...), explode('%s', rtrim($shape, '.'), 2))), self::ENGINE_TOOL_SHAPES),
            ], $allocator),
        );
        if ($declared['globs'] === []) {
            return SqlFragment::merge('', SqlFragment::raw('('), $engine, SqlFragment::raw(')'));
        }

        return SqlFragment::merge(
            '',
            SqlFragment::raw('('),
            $engine,
            SqlFragment::raw(' OR (('),
            self::anyGlob($column, $declared['globs'], $allocator),
            SqlFragment::raw(') AND NOT '),
            SqlFragment::inList($column, $declared['neutral'], $allocator),
            SqlFragment::raw('))'),
        );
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

    /** @return array{pattern: string, globs: list<string>, neutral: list<string>} */
    private static function declared(string $taskClass): array
    {
        if (!class_exists($taskClass)) {
            return ['pattern' => '', 'globs' => [], 'neutral' => []];
        }
        $reasons = [];
        $globs = [];
        $neutral = [];
        // A parent's private constants are not its child's, so each class is asked in turn.
        for ($class = new \ReflectionClass($taskClass); $class !== false; $class = $class->getParentClass()) {
            foreach ($class->getReflectionConstants() as $constant) {
                $text = $constant->getValue();
                $declared = ($constant->getAttributes(SkipReason::class)[0] ?? null)?->newInstance();
                if ($declared === null || !is_string($text)) {
                    continue;
                }
                if ($declared->blocked) {
                    foreach (self::withEarlier([$text]) as $earlier) {
                        foreach (self::markedAndPlain($earlier) as $spelling) {
                            $reasons[$spelling] = self::reasonShape($spelling, static fn(string $part): string => preg_quote($part, '/'), '.+');
                            $globs[$spelling] = self::reasonShape($spelling, self::globText(...), '?*');
                        }
                    }
                } else {
                    array_push($neutral, ...self::markedAndPlain($text));
                }
            }
        }

        return ['pattern' => $reasons === [] ? '' : '/\A(?:' . implode('|', $reasons) . ')\z/us', 'globs' => array_values($globs), 'neutral' => $neutral];
    }

    /**
     * The declared text's first sentence, with each placeholder standing for any text, and any
     * advice after it.
     *
     * @param \Closure(string): string $quote
     */
    private static function reasonShape(string $text, \Closure $quote, string $anyText): string
    {
        $sentences = explode('. ', $text, 2);
        $parts = preg_split(TaskSkip::PLACEHOLDER, $sentences[0]);
        $shape = implode($anyText, array_map($quote, $parts === false ? [$sentences[0]] : $parts));

        return count($sentences) > 1 ? $shape . $quote('. ') . $anyText : $shape;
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
