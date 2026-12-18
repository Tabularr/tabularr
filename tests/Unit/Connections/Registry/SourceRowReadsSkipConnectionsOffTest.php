<?php

declare(strict_types=1);

namespace Tests\Unit\Connections\Registry;

use App\Connections\Registry\ConnectionInUseSql;
use App\Library\EpisodeGuard\ShownEpisodeRepository;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Every read in `src/` of the rows a media manager or a media server holds about a title, a season,
 * an episode, or a file leaves out the rows of a connection that is off, so a connection that is turned
 * off gives the Media Table, a rename, the statistics, the episode guards, and matching nothing, as it
 * gives the merge nothing. See docs/METADATA_SOURCES.md "A connection that is off".
 *
 * The scan reads each PHP statement's string literals with the tokenizer and counts the reads of
 * `mediamanager_titles`, `mediamanager_volumes`, `mediamanager_entries`, `mediamanager_files`, and the
 * four `mediaserver_` tables of the same grains, in a `FROM`, a `JOIN`, or a literal that starts with
 * the table's name, which is how a query built in parts names its source. Each read needs one call of
 * the rule in the same statement: {@see ConnectionInUseSql::predicate()}, {@see ConnectionInUseSql::IN_USE_IDS},
 * `MediaServerWinningRow::inUsePredicate()`, `ShownEpisodeRepository::judged()`, or one of the winning
 * row builders, which leave out a connection that is off unless the call passes `everyConnection`, and
 * such a call is not counted. A table whose name is passed as a value, such as the argument of a helper
 * that builds the FROM, is out of the scan's sight, so the tests of each reader hold those.
 *
 * A statement that deletes, inserts, or updates writes those rows and is left out, and so are the
 * migration steps, which describe the database of their day. A file whose reads keep every
 * connection's rows on purpose names its reason below, with how many such statements it holds.
 */
final class SourceRowReadsSkipConnectionsOffTest extends TestCase
{
    /** A media manager's or a media server's own work, which reads and writes the rows of the one connection it serves. */
    private const string OWN_WORK = "It is a connection's own work, which reads and writes the rows of the connection it serves and runs only while that connection is in use.";

    /** The work that deletes a connection's rows. */
    private const string PURGE = "It deletes or counts a connection's rows, which a connection that is off still holds until they are deleted.";

    /** A tag link, which belongs to one connection. */
    private const string TAGS = 'It links a tag to the connection that holds it, or reads, compares, and sends for the one connection its caller names, and the tag sync passes over a connection that is off.';

    /** Writing back to a media server, which acts on one connection. */
    private const string WRITE_BACK = 'It finds the items of the media server connection that Tabularr writes to, and Tabularr writes only to a connection in use.';

    /** Keeping every connection's rows in step with the titles they belong to. */
    private const string KEEPS_ROWS = "It moves, owes, or counts the rows of every connection, so a connection that is turned on again finds its rows where they belong.";

    /** Evidence of a title's identity, which gives no value to the title. */
    private const string IDENTITY = 'It reads which media manager once held a title, or the TheTVDB and TMDB IDs it held the title by, as evidence of the title\'s identity, and gives the title no value.';

    /**
     * Reads of every connection's rows, on purpose, by file: how many statements, and why.
     *
     * @var array<string, array{0: int, 1: string}>
     */
    private const array READS_EVERY_CONNECTION = [
        'src/Config/Migration/LibraryMediaServersMigration.php' => [1, 'It moves an older config.json onto the libraries the stored media server rows name, whatever the connection is now.'],
        'src/Connections/Registry/ConnectionRepository.php' => [3, "It asks whether a connection holds rows, to tell that it answers as another server, which a connection that is off can be too."],
        'src/Library/Files/SampleVideoFacts.php' => [1, 'A video any connection lists, one that is off included, is no release sample to Remove Release Leftover Files or the duplicate finders, because that app still uses the file.'],
        'src/Library/EpisodeGuard/ShownEpisodeRepository.php' => [8, 'Its reads tie each row to a row whose connection judged() or the rule\'s own predicate keeps, built in another statement or on that row\'s own connection, as the name of the file a server plays for a row is, or serve the one connection their caller names.'],
        'src/Library/Identity/MediaIdentityRepository.php' => [3, self::IDENTITY],
        'src/Library/Identity/TitleMergeRepository.php' => [1, 'It keeps an episode or a season that any media server row names when Split Apart takes back what its merge made, because a connection that is off keeps its rows.'],
        'src/Library/Statistics/FileAddedDatesOwed.php' => [1, 'It picks the files of the connection that was turned off or on, which may be off, and dates them through CurrentSchema::fileServerAddedDatesSql(), which holds the rule.'],
        'src/Library/Identity/MusicTagIdentityRefiner.php' => [1, self::KEEPS_ROWS],
        'src/Library/Merge/MediaTitleOwedMergeRepository.php' => [1, 'It owes a merge of every title a toggled connection holds, which is how a connection that is turned off stops feeding them.'],
        'src/Library/TitleTags/Remote/TitleTagMappingScopeSql.php' => [1, self::TAGS],
        'src/Library/TitleTags/Remote/TitleTagRemoteMatches.php' => [1, self::TAGS],
        'src/Library/TitleTags/Remote/TitleTagSatelliteMirror.php' => [6, self::TAGS],
        'src/Library/TitleTags/State/TitleTagLinkMatch.php' => [1, self::TAGS],
        'src/Library/TitleTags/State/TitleTagReads.php' => [1, self::TAGS],
        'src/Library/TitleTags/State/TitleTagSends.php' => [2, self::TAGS],
        'src/Library/TitleTags/TitleAppTagEditService.php' => [1, 'It reads the albums of the artist a Lidarr connection answered for, after a write to that connection, which Edit Title Tags makes only to a connection in use.'],
        'src/MediaManager/MediaManagerUnlistedFileReason.php' => [1, 'It judges a file for the media manager connection its caller names, and the callers name a connection in use.'],
        'src/MediaManager/Repositories/MediaManagerConnectionPurge.php' => [1, self::PURGE],
        'src/MediaManager/Repositories/MediaManagerDataPurge.php' => [4, self::PURGE],
        'src/MediaManager/Repositories/MediaManagerLibraryFillRepository.php' => [1, self::OWN_WORK],
        'src/MediaManager/Repositories/MediaManagerOwedReadRepository.php' => [2, self::OWN_WORK],
        'src/MediaManager/Repositories/MediaManagerSatelliteRepository.php' => [13, self::OWN_WORK],
        'src/MediaManager/Repositories/MediaManagerTitleRepository.php' => [4, self::OWN_WORK],
        'src/MediaManager/Repositories/UpgradeReplacementRepository.php' => [1, "It follows the file a media manager's own webhook names, which only a connection in use sends."],
        'src/MediaProcessing/Subtitles/Downloads/SubtitleDownloadRepository.php' => [1, self::OWN_WORK],
        'src/MediaServer/EpisodeOrders/KeptOrderRepository.php' => [1, 'It reads when the one connection a card names last stored the series, to tell whether a kept read of Set Episode Order is newer, and the card asks only for a connection in use.'],
        'src/MediaServer/EpisodeOrders/OrderChangeRepository.php' => [1, self::WRITE_BACK],
        'src/MediaServer/EpisodeOrders/OrderTargetRepository.php' => [5, self::WRITE_BACK],
        'src/MediaServer/MetadataLocks/FieldLockRepository.php' => [2, self::WRITE_BACK],
        'src/MediaServer/MetadataLocks/LockTargetRepository.php' => [3, self::WRITE_BACK],
        'src/MediaServer/NfoReads/NfoReadServers.php' => [1, self::WRITE_BACK],
        'src/MediaServer/Plexmatch/PlexmatchNoLineRepository.php' => [1, 'It fingerprints the one Plex connection a remembered run without a line names, to tell whether that connection changed the series since the run.'],
        'src/MediaServer/Plexmatch/PlexmatchSeriesRepository.php' => [2, 'It reads only the one connection its caller names, a Plex server a run of Write .plexmatch Files asks about.'],
        'src/MediaServer/Repositories/MediaServerAnotherWorkRepository.php' => [1, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerDataPurge.php' => [8, self::PURGE],
        'src/MediaServer/Repositories/MediaServerEntryRepository.php' => [2, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerFileRepository.php' => [1, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerItemCopyRepository.php' => [1, self::KEEPS_ROWS],
        'src/MediaServer/Repositories/MediaServerOwedReadRepository.php' => [8, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerSweepRepository.php' => [1, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerTagRepository.php' => [2, self::TAGS],
        'src/MediaServer/Repositories/MediaServerTargetRepository.php' => [10, "It finds the items of the one media server connection that its own sync, the IDs of its albums that a read of changed music asks for, the check of its albums against the tracks it listed, its count check of each show, including the stamps of the episodes that check compares, or a write-back works on, and each runs only while that connection is in use."],
        'src/MediaServer/Repositories/MediaServerTitleAbsenceRepository.php' => [1, self::OWN_WORK],
        'src/MediaServer/Repositories/MediaServerTitleRepository.php' => [4, self::OWN_WORK],
        'src/MediaServer/Support/MediaServerAnotherWork.php' => [1, "It asks whether the items of the one connection and library its caller names set a title aside, for that connection's own walk and for the judge of its rows, which run only while that connection is in use."],
        'src/MediaServer/WatchHistory/WatchFileRepository.php' => [1, self::OWN_WORK],
        'src/MetadataProvider/Repositories/MetadataProviderSourceIdRepository.php' => [2, "It reads the ids that anchor a title's provider match, which a title would lose to a search by its name if a media manager that is off gave none."],
        'src/Nfo/OtherWriters/NfoOtherWriterScope.php' => [1, 'Sonarr and Radarr write their own NFO files whether or not Tabularr uses their connection, so a connection that is off still names the files it writes.'],
        'src/Web/Query/StyleWhenQueryBuilder.php' => [1, "It copies the page's rows of mediaserver_titles under the same name for the query that follows, whose joins leave out a connection that is off."],
        'src/Web/Query/TitleAppTagEditorQuery.php' => [2, self::TAGS],
    ];

    /** The names of the rule on the classes that apply it. */
    private const array RULE_NAMES = [
        'ConnectionInUseSql' => ['predicate', 'IN_USE_IDS', 'row', 'canBeAskedRow'],
        'MediaServerWinningRow' => ['inUsePredicate', 'titleWinningIdSubquery', 'titleWinningColumnSubquery', 'subRowWinningIdSubquery', 'linkedPredicate', 'titleLibrariesSubquery', 'fileLibrariesSubquery'],
        'MediaManagerWinningRow' => ['titleWinningIdSubquery', 'volumeWinningIdSubquery', 'entryWinningIdSubquery'],
        'ShownEpisodeRepository' => ['judged'],
    ];

    /** The argument that makes a winning row builder read every connection. */
    private const string EVERY_CONNECTION = 'everyConnection';

    /** A read of a source's rows, in a `FROM`, a `JOIN`, or a literal that starts with the table name and an alias. */
    private const string READ = '/(?:\b(?:FROM|JOIN)\s+|\x00\s*)"?(?:mediamanager|mediaserver)_(?:titles|volumes|entries|files)"?(?=\s)/i';

    /** A statement that writes rows, which reads them only to write. */
    private const string WRITE = '/^\s*(?:DELETE|INSERT|UPDATE|REPLACE)\b/i';

    /** The fewest PHP files the scan must read, so a wrong root cannot pass by reading nothing. */
    private const int FEWEST_FILES = 1500;

    public function testEveryReadOfASourcesRowsSkipsConnectionsThatAreOff(): void
    {
        $root = dirname(__DIR__, 4);
        $files = 0;
        $unruled = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }
            $relative = 'src/' . ltrim(str_replace('\\', '/', substr($file->getPathname(), strlen($root . '/src'))), '/');
            if (str_starts_with($relative, 'src/Core/Database/Migration/')) {
                continue;
            }
            $files++;
            foreach (self::statements((string) file_get_contents($file->getPathname())) as $statement) {
                $reads = preg_match_all(self::READ, $statement['sql']);
                if ($reads === 0 || preg_match(self::WRITE, $statement['first']) === 1 || $statement['rule_calls'] >= $reads) {
                    continue;
                }
                $unruled[$relative][] = 'line ' . $statement['line'];
            }
        }

        self::assertGreaterThanOrEqual(self::FEWEST_FILES, $files, 'The scan read too few files to be reading src/.');
        $offenders = [];
        foreach ($unruled as $relative => $lines) {
            if (count($lines) === (self::READS_EVERY_CONNECTION[$relative][0] ?? 0)) {
                continue;
            }
            $offenders[] = $relative . ' (' . implode(', ', $lines) . ')';
        }
        self::assertSame([], $offenders, "These reads of a media manager's or a media server's rows take the rows of a connection that is off. "
            . 'Apply ConnectionInUseSql::predicate() or a winning row builder without everyConnection, or add the file to READS_EVERY_CONNECTION with a reason when it keeps every connection\'s rows on purpose.');
        foreach (self::READS_EVERY_CONNECTION as $relative => [$count]) {
            self::assertSame($count, count($unruled[$relative] ?? []), $relative . ' no longer holds the reads it is excused for, so its entry changes.');
        }
    }

    /** `ShownEpisodeRepository::judged()` counts as the rule, so it must hold the rule's condition on its connection. */
    public function testJudgedHoldsTheRule(): void
    {
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Library/EpisodeGuard/ShownEpisodeRepository.php');

        self::assertMatchesRegularExpression('/function judged\(\): string\s*\{\s*return ConnectionInUseSql::row\(\'c\'\)/', $source);
    }

    /** The scan finds a read, passes one that names the rule once for each read, and leaves a write out. */
    public function testTheScanFindsAReadAndPassesTheRule(): void
    {
        $source = <<<'PHP'
            <?php
            $a = $r->fetchAll('SELECT st.title FROM mediamanager_titles st WHERE st.media_title_id = :id');
            $b = $r->fetchAll('SELECT st.title FROM media_titles mt JOIN mediamanager_titles st ON st.id = ' . MediaManagerWinningRow::titleWinningIdSubquery('mt.id'));
            $c = $r->fetchAll('SELECT p.title FROM mediaserver_titles p WHERE p.id = ' . MediaServerWinningRow::titleWinningIdSubquery('1', $s, everyConnection: true));
            $d = $r->execute('DELETE FROM mediaserver_files WHERE id IN (SELECT f.id FROM mediaserver_files f WHERE f.connection_id = :c)');
            $e = new ChildScopedPredicate('id', 'mediaserver_files _pf', ' AND ' . ConnectionInUseSql::predicate('_pf.connection_id'));
            $f = $r->fetchAll('SELECT 1 FROM mediaserver_entries e JOIN mediaserver_titles t ON t.id = e.id WHERE ' . ConnectionInUseSql::predicate('e.connection_id'));
            PHP;
        $found = array_map(static fn(array $statement): array => [
            preg_match_all(self::READ, $statement['sql']),
            preg_match(self::WRITE, $statement['first']),
            $statement['rule_calls'],
        ], self::statements($source));

        self::assertSame([[1, 0, 0], [1, 0, 1], [1, 0, 0], [2, 1, 0], [1, 0, 1], [2, 0, 1]], $found);
    }

    /**
     * The statements of a PHP source, each with the text of its string literals, its first literal,
     * the line it starts on, and how many calls of the rule it holds, less those that read every connection.
     *
     * @return list<array{sql: string, first: string, line: int, rule_calls: int}>
     */
    private static function statements(string $source): array
    {
        $statements = [];
        $sql = '';
        $first = null;
        $line = 0;
        $calls = 0;
        $tokens = token_get_all($source);
        $selfClass = preg_match('/^(?:final\s+|readonly\s+)*class\s+(\w+)/m', $source, $match) === 1 ? $match[1] : '';
        foreach ($tokens as $index => $token) {
            if ($token === ';') {
                $statements[] = ['sql' => $sql, 'first' => $first ?? '', 'line' => $line, 'rule_calls' => $calls];
                $sql = '';
                $first = null;
                $line = 0;
                $calls = 0;
                continue;
            }
            if (!is_array($token)) {
                continue;
            }
            $line = $line === 0 ? $token[2] : $line;
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING || $token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? substr($token[1], 1, -1) : $token[1];
                $first ??= $text;
                $sql .= "\x00" . $text;
            } elseif ($token[0] === T_STRING && $token[1] === self::EVERY_CONNECTION) {
                $calls--;
            } elseif ($token[0] === T_STRING && self::namedOnTheRule($tokens, $index, $selfClass)) {
                $calls++;
            }
        }

        return $statements;
    }

    /**
     * Whether the name at `$index` is one of the rule's names on its class, as `Class::name`, or as
     * `self::name` inside that class, whose name is `$selfClass`.
     *
     * @param list<mixed> $tokens
     */
    private static function namedOnTheRule(array $tokens, int $index, string $selfClass): bool
    {
        $name = $tokens[$index];
        $colon = $tokens[$index - 1] ?? null;
        $class = $tokens[$index - 2] ?? null;
        if (!is_array($name) || !is_array($colon) || $colon[0] !== T_DOUBLE_COLON || !is_array($class)
            || !in_array($class[0], [T_STRING, T_NAME_FULLY_QUALIFIED, T_NAME_QUALIFIED, T_STATIC], true)) {
            return false;
        }
        foreach (self::RULE_NAMES as $owner => $names) {
            $classNamed = is_string($class[1])
                && (str_ends_with($class[1], $owner) || (in_array(strtolower($class[1]), ['self', 'static'], true) && $selfClass === $owner));
            if ($classNamed && in_array($name[1], $names, true)) {
                return true;
            }
        }

        return false;
    }
}
