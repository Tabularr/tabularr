<?php

declare(strict_types=1);

namespace Tests\PHPStan\Rules;

use PhpParser\Node;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Identifier;
use PHPStan\Analyser\Scope;
use PHPStan\Rules\Rule;
use PHPStan\Rules\RuleErrorBuilder;
use PHPStan\Type\ObjectType;

/**
 * Refuses a read that holds a whole result in memory at once in a schema step, and in every
 * class under `App\Core\Database\Migration` that a step calls, unless the statement is bounded by
 * a top-level `LIMIT` or a batch of ids, or the class has a reasoned entry in {@see ALLOWED}.
 *
 * An update runs under the package's memory limit of 128 MB, whatever the size of the library,
 * and a step that ends in a fatal error leaves the app unable to open until a person goes back to
 * the older version. The step that gave each file its own line of versions read every item with
 * more than one file in one `fetchAll()`, which took 466 MB on a library of four million files and
 * stopped every update of it, so a step reads a batch of rows at a time, keyed on the last id it
 * read, or streams them with `fetchUntil()` or a `fetchArray()` loop.
 *
 * The reads it refuses are `fetchAll()` and `fetchColumnList()` on the statement runner and
 * `fetchAll()` on a result set. The runner's statement is read the way
 * {@see BulkReadMustBeBoundedRule} reads it strictly, so a `LIMIT`, an `=` on a row-identifying
 * column with a value, or an `IN` over a list of values, such as `json_each(:ids)`, is a bound,
 * whatever table it reads. A result set carries no statement the rule can read, so its
 * `fetchAll()` is refused unless the class is allowed. A shipped step never changes, so each one
 * that reads a whole result has an entry here with what bounds the read, and a new step is
 * written in batches instead.
 *
 * @implements Rule<MethodCall>
 */
final class SchemaStepReadMustBeBoundedRule implements Rule
{
    public const string NAMESPACE = 'App\\Core\\Database\\Migration\\';

    public const string RUNNER_CLASS = 'App\\Core\\Database\\SqliteStatementRunner';

    public const string RESULT_SET_CLASS = 'App\\Core\\Database\\SqliteResultSet';

    /**
     * What keeps the rows of a step that reads only what a person makes small.
     */
    private const string ROWS_A_PERSON_MAKES = 'It reads only rows a person makes, such as settings, task presets, schedules, triggers, '
        . 'tags, and table presets, which stay in the hundreds whatever the size of the library.';

    /**
     * What keeps the rows of a step that rewrites the stored options of tasks small.
     */
    private const string OPTIONS_AND_KEPT_RUNS = 'It reads the stored options of task presets and schedules and of the runs the '
        . 'run history keeps, which JobsPruner prunes, so none of them grows with the library.';

    /**
     * The classes allowed to read a whole result, each with what keeps the result small. A
     * shipped step keeps its entry, because it never changes, and its reason names the tables it
     * reads and why their rows do not grow with the library.
     *
     * @var array<string, string>
     */
    public const array ALLOWED = [
        'App\\Core\\Database\\Migration\\RuntimeSteps\\R111KeptSpeechChecksMeetTheCrossingRule' => 'It reads the kept checks of a subtitle against the audio in more than one part, from cache_speech_checks in runtime.db, one short row for each such check, which a library of 699,287 files held 72 of, and it runs only on a runtime database older than v111, as 0.1.0-beta left one at v92.',
        'App\\Core\\Database\\Migration\\RuntimeSteps\\R114KeptSpeechChecksMeetTodaysRules' => 'It reads the distinct lists of speeds that the kept checks against the audio tried, from cache_speech_checks in runtime.db, which are a handful of values however many checks there are.',
        'App\\Core\\Database\\Migration\\OwedRefreshRecorder' => 'It reads the library folders in library_paths and the table names in sqlite_master, one row for each library folder.',
        'App\\Core\\Database\\Migration\\Steps\\V125EnrichDiscImages' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V127SeriesSearchType' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V133TaskKeys' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V148UniqueTaskPresetNames' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V159ApiTokenScopes' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V207LockedStylePreset' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V215MediaManagerCollection' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V232SearchFileType' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V235TaskLabels' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V244SevenTaskLabels' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V251TabularrDefaultLeavesFileTypeIcons' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V254TaskCatalogNames' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V256TabularrDefaultReadableColors' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V260TabularrDefaultStylesProviderFacts' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V262TagRowsThatAddNoGroups' => 'It reads the task presets and the schedules a person makes, and the saved options of the runs of one schedule or preset of the tag tasks, which JobsPruner prunes, so none of them grows with the library.',
        'App\\Core\\Database\\Migration\\Steps\\V263TabularrDefaultReadableMeters' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V265TabularrDefaultLeavesTvdbRatingTmdb' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V271LockTaskNames' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V273SourceNumbers' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V274TvdbTaskName' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V275ColumnTemplatesLeaveTitle' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V277TabularrDefaultBarsUnderNumber' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V281OtherNamesInTitleGroup' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V303RenameFilesTaskName' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V310EpisodeOrderGroupRules' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V313TemplateCopiesTakeTheirFixes' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V314TemplateCopiesTakeTheSecondFixes' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V315TemplateCopiesTakeTheThirdFixes' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V316TemporaryEpisodeTitlesTaskName' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V318MediaTracksCopiesShowFormats' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V321RatingColumnsSayTheyAreRatings' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V332ShortHeadersOverShortValues' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V333ColumnWidthsLeftToAuto' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V334TwoWideColumnsGetALimit' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V348GeneratedNamesAndOptionVersions' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V349TemplateCopiesFollowTheirTemplate' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V352TrackAndStarterCopiesFollowTheirTemplate' => self::ROWS_A_PERSON_MAKES,
        'App\\Core\\Database\\Migration\\Steps\\V200AskConnectionsToRescan' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V238TaskOptionKeys' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V302ShortenLongPaths' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V304ShortenTitleFloor' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V305SubtitleLanguagesKeepDefault' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V306AudioLanguagesKeepDefault' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V324EnglishDefaultsKeepEnm' => self::OPTIONS_AND_KEPT_RUNS,
        'App\\Core\\Database\\Migration\\Steps\\V99TitleTagSyncTables' => 'It reads the title ids one connection holds, one row for each title, and it runs only on a database older than schema v99, which no released version wrote, because the first release, 0.1.0-beta, shipped schema v288.',
        'App\\Core\\Database\\Migration\\Steps\\V123TrimmedPathRepair' => 'It reads only the files whose file name ends in white space, and the titles whose folder path one of their files continues with white space, which a scan never writes.',
        'App\\Core\\Database\\Migration\\Steps\\V144MediaTitleNames' => 'Its statement carries a LIMIT of PAGE_ROWS keyed on the last id it read, which the check cannot see through the result set.',
        'App\\Core\\Database\\Migration\\Steps\\V196MovedTitlePairs' => 'It reads the pairs of a title a move emptied and the title that took its files, which a move of one folder makes, not one per file.',
        'App\\Core\\Database\\Migration\\Steps\\V285ShownEpisodeIndexes' => 'It reads the names of the indexes in sqlite_master.',
    ];

    private readonly BulkReadMustBeBoundedRule $reader;

    /**
     * @param array<string, string> $allowed The classes allowed to read a whole result, with the
     *                                       reason; a test passes its own.
     */
    public function __construct(private readonly array $allowed = self::ALLOWED)
    {
        $this->reader = new BulkReadMustBeBoundedRule();
    }

    public function getNodeType(): string
    {
        return MethodCall::class;
    }

    public function processNode(Node $node, Scope $scope): array
    {
        if (!$node->name instanceof Identifier || !\str_starts_with($scope->getNamespace() . '\\', self::NAMESPACE)) {
            return [];
        }
        $class = $scope->getClassReflection()?->getName();
        if ($class !== null && isset($this->allowed[$class])) {
            return [];
        }
        $method = \strtolower($node->name->toString());
        $holder = $scope->getType($node->var);

        if ($method === 'fetchall' && (new ObjectType(self::RESULT_SET_CLASS))->isSuperTypeOf($holder)->yes()) {
            return [$this->error('SqliteResultSet::fetchAll()', 'the result set carries no statement this check can read', $node->getStartLine())];
        }
        if (($method !== 'fetchall' && $method !== 'fetchcolumnlist')
            || !(new ObjectType(self::RUNNER_CLASS))->isSuperTypeOf($holder)->yes()) {
            return [];
        }
        $texts = $this->reader->sqlTextsOf($node, $scope);
        if ($texts === []) {
            return [$this->error('SqliteStatementRunner::' . $node->name->toString() . '()', 'this check cannot read its statement', $node->getStartLine())];
        }
        foreach ($texts as $sql) {
            if (!BulkReadMustBeBoundedRule::isBoundedStatement($sql)) {
                return [$this->error('SqliteStatementRunner::' . $node->name->toString() . '()', 'nothing in its statement bounds how many rows come back', $node->getStartLine())];
            }
        }

        return [];
    }

    private function error(string $read, string $why, int $line): \PHPStan\Rules\IdentifierRuleError
    {
        return RuleErrorBuilder::message(\sprintf(
            '%s holds the whole result in memory in a schema step, and %s. An update runs under the '
            . 'package\'s memory limit of 128 MB on a library of any size, so read a batch of rows at a '
            . 'time with a LIMIT, keyed on the last id read, or with an IN over a batch of ids, or stream '
            . 'them with fetchUntil() or a fetchArray() loop. When the rows cannot grow with the library, '
            . 'add the class to SchemaStepReadMustBeBoundedRule::ALLOWED with what bounds them.',
            $read,
            $why,
        ))
            ->identifier('migration.unboundedRead')
            ->line($line)
            ->build();
    }
}
