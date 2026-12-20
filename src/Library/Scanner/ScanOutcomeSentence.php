<?php

declare(strict_types=1);

namespace App\Library\Scanner;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\DurationFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\NameMark;
use App\Core\Utils\PathReachability;
use App\Core\Utils\SettingsPath;
use App\Library\Models\EnrichmentOutcome;
use App\Library\Models\ScanStats;
use App\Library\ValueObjects\LostRootReason;
use App\Library\ValueObjects\ScanPhase;
use App\Library\ValueObjects\UnreachableDirectory;

/**
 * The one sentence a finished scan owes the user beyond saying it is done.
 *
 * A scan reports its numbers into the job row, and a user reads one line, the closing message
 * on the task's history entry. Anything the run needs to say about an outcome that looks like
 * success is said there or it is not said at all.
 *
 * Five things qualify, and they share a shape. Each is a way for a run to be arithmetically
 * identical to a healthy one while something consequential happened, usually work dropped with
 * no symptom and once, for the deleted folder below, work done with no symptom.
 *
 *  - Files no configured library owned, which the pipeline refused. See
 *    {@see ScannedFilePipeline}. It is otherwise invisible, because /media renders its ordinary
 *    pre-first-scan empty state and the per-file warnings reach only someone already reading the
 *    log. One VM install walked 942 files, indexed none and reported a clean success.
 *  - Configured roots that could not be opened, which the pre-flight in
 *    {@see ScanScopeResolver} drops so their indexed rows are never mistaken for deleted files.
 *    That safety is what hides it, because an offline mount, or a path only the user's own login
 *    session can see, produces a successful run over what remains. A library saved through the
 *    settings dialog's "Add anyway" lands here by design.
 *  - Scoped folders that had been deleted, whose files this run marked missing. It is the other
 *    side of the same classification in {@see ScanScopeResolver} and the inverse of the case
 *    above: nothing was skipped, something was reconciled, and the run still closes on
 *    `Scanned=0` with every counter at zero, because a folder that is gone contributes no files
 *    to walk.
 *  - Directories inside a healthy root that could not be opened, met mid-walk and stepped over
 *    by {@see \App\Library\Scanner\FileSearch}, so one share with the wrong group cannot end the
 *    scan of every other. Stepping over them is what hides them, because the run finishes and
 *    reports the count it honestly found. A TrueNAS install whose whole library root was mode
 *    0750 under another uid was told no files were found in the selected location.
 *  - Files the walk found but could not stat, classified by {@see FileChangeClassifier}, which
 *    almost always means a path past Windows' 260-character limit. The same VM install walked
 *    942 files, could not open 37 of them for that reason alone, and reported 905 changed of
 *    942 as a success.
 *
 * The sentence is shared because there are two ways to finish a scan and they must not drift:
 * the task engine in {@see \App\Tasks\System\LibraryScanSystemTask}, and the CLI's
 * own owned job in {@see \App\Tasks\Cli\LibraryScanCliRunner} for `bin/library-scan.php` run directly. The CLI
 * path would otherwise finalize as completed with a null message and never consult the stats, so
 * a direct run that refused every file closed bare, which is the silence the counting exists to
 * break.
 *
 * A run that walked no files, which is every force-populate preset, always gets a sentence. Its
 * file counters are zero by construction, so the counts wording would say no files were found,
 * and the sentence opens with what its enrichment phases refreshed instead.
 *
 * The sentence carries no `[Task]` prefix, because each caller wears its own. It is also the
 * Events row and the notification, so each list names its first three and counts the rest, and
 * the scan logs every item at notice.
 */
final class ScanOutcomeSentence
{
    /**
     * The closing sentence for this run, or null when it has nothing to add beyond completing.
     * Null is the ordinary case for a run that walked files, and it is null rather than a
     * cheerful string nobody needs to read.
     *
     * Several things can be worth saying and any of them can be true at once, so each is built
     * independently and they share one "Completed, but" opening.
     */
    public static function forStats(ScanStats $stats): ?string
    {
        $clauses = array_values(array_filter([
            // First, because it is the only clause about work this run refused to do to the
            // library rather than work it could not do or did without a symptom. Nothing else
            // here changes what the user should do next as much.
            self::refusedMissingClause($stats),
            // Roots come first, because never having looked there outranks anything about what
            // was found.
            self::skippedRootsClause($stats),
            // Then its opposite number, for the same reason. Both are about the scope itself
            // rather than about files, and a user reading one wants to know which of the two
            // happened before hearing any counts.
            self::vanishedRootsClause($stats),
            // A root that went away mid-scan is about the scope too, and says why the counts
            // below are short.
            self::lostRootsClause($stats),
            // A share that was silent as the scan began, or stopped answering while the walk was
            // in it, held the scan without a word, so how long it waited is said with the other
            // things about the scope, the wait at the start first.
            self::startWaitsClause($stats),
            self::walkWaitsClause($stats),
            // A collision comes ahead of the permissions clause, because it is the more
            // specific reading of the same fact and the reader needs the right one first.
            self::collidedDirectoriesClause($stats),
            // A folder macOS refused comes before the permissions clause for the same reason:
            // its fix is a switch in System Settings, and the mode bits are already right.
            self::privacyRefusedDirectoriesClause($stats),
            // A path past what Linux opens, for the same reason: its fix is a shorter name.
            self::pathTooLongDirectoriesClause($stats),
            // Then the same question one level down, for folders inside a root that opened.
            // It comes ahead of every file clause because it is the only one that says the run
            // did not see its whole scope, where the counts below describe what it did see.
            self::unreadableDirectoriesClause($stats),
            // A media server that left a page unanswered left its library unread in part too,
            // and its rows as they were, so it is said with the folders the walk could not enter.
            self::unreadServerPagesClause($stats),
            // A media manager that has none of the titles it was asked about, or none of a library
            // folder's, is nearly always a wrong path mapping, so it is said with its fix beside
            // what the run could not read.
            self::pathMappingClause($stats),
            self::unownedFilesClause($stats),
            self::unreadableFilesClause($stats),
            // Last, because it is the least severe. Where the clause above names files that
            // are absent, these files are in the library and only thinner than they should
            // be.
            self::mediaInfoFailureClause($stats),
            // Files replaced while the scan ran are not failures, so they follow the failures
            // and say what became of the new copies.
            self::mediaInfoGoneClause($stats),
            // Files still being written are no failure either, and say which scan reads them.
            self::leftFoldersClause($stats),
            self::stillWrittenClause($stats),
            // Albums with no media manager match yet are a gap the run leaves, with its fix.
            self::unplacedAlbumsClause($stats),
            // After every clause about work the run could not do, because this one is about
            // work it did correctly and a consequence of that work nobody asked for. The titles a
            // move emptied and those a relink left with no file row share it, because Remove
            // Empty Titles takes both and is named once.
            self::emptyTitlesClause($stats),
        ]));
        // Each clause after the first starts a sentence of its own, and a clause that opens with a
        // word rather than a count, such as the one about empty titles, then needs its capital.
        foreach ($clauses as $index => $clause) {
            $clauses[$index] = $index === 0 ? $clause : ucfirst($clause);
        }

        // A run that walked no files has no file counts to report, so the counts wording would
        // say no files were found. It opens with what its enrichment phases did instead.
        if ($stats->isEnrichmentOnly()) {
            return self::opened($stats->getNfoRead() === null
                ? self::enrichmentSummary($stats->getEnrichmentOutcomes(), $stats->getPhasesLeftOut(), $stats->getMissingApiKeys())
                : self::nfoSummary($stats->getNfoRead()), $clauses);
        }

        // A recheck says what each source checked and corrected, so a clean library is seen to
        // come back clean rather than to have said nothing. The sentence replaces the counts a
        // walk closes with, so it says first what the walk found on disk.
        if ($stats->isRecheck()) {
            return self::opened(implode('; ', array_filter([self::walkSummary($stats), self::recheckSummary($stats->getEnrichmentOutcomes())], static fn(string $part): bool => $part !== '')), $clauses);
        }

        return $clauses === [] ? null : self::opened('', $clauses);
    }

    /**
     * The sentence of a run that did `$did`, '' where the clauses say all there is, with the clauses
     * after it. It names no "Completed", because the run's status says so beside it.
     *
     * @param list<string> $clauses
     */
    private static function opened(string $did, array $clauses): string
    {
        if ($did === '') {
            return ucfirst(implode(' ', $clauses));
        }

        return ucfirst($did) . ($clauses === [] ? '.' : ', but ' . implode(' ', $clauses));
    }

    /**
     * What each source of a recheck checked and corrected, such as "120 titles checked against
     * Sonarr, none corrected; 48 files checked against NFO files, 1 corrected". MediaInfo is left
     * out, because a recheck reads only the files that lack it, as Scan & Update does. It is ''
     * where {@see pathMappingClause()} says all there is.
     *
     * @param list<EnrichmentOutcome> $outcomes
     */
    private static function recheckSummary(array $outcomes): string
    {
        $parts = [];
        foreach ($outcomes as $outcome) {
            // A source with nothing in the scope, such as a Lidarr that serves no library of the
            // scan, is left out, because "0 titles checked" reads as a check that failed. A
            // provider that stopped before its first answer is not such a source.
            $nothing = $outcome->refreshed === 0 && $outcome->changed === 0 && $outcome->failed === 0 && $outcome->endedBy === null;
            if ($outcome->phase === ScanPhase::mediaInfo() || $outcome->changed === null || $nothing) {
                array_push($parts, ...self::notListedParts($outcome));
                continue;
            }
            $unit = $outcome->phase === ScanPhase::nfo() ? ['file', 'files'] : ['title', 'titles'];
            if ($outcome->refreshed === 0 && $outcome->failed === 0 && $outcome->endedBy !== null) {
                $parts[] = sprintf('no %s checked against %s%s', $unit[0], $outcome->phase->shortLabel(), self::endedEarly($outcome, 'its ' . $unit[1]));
                continue;
            }
            // A source that checked none says so in words, because "0 titles checked, none
            // corrected" counts corrections of nothing.
            $part = $outcome->refreshed === 0
                ? sprintf('no %s checked against %s', $unit[0], $outcome->phase->shortLabel())
                : sprintf(
                    '%s checked against %s, %s corrected',
                    CountFormatter::withNoun($outcome->refreshed, $unit[0], $unit[1]),
                    $outcome->phase->shortLabel(),
                    $outcome->changed === 0 ? 'none' : CountFormatter::format($outcome->changed),
                );
            if ($outcome->failed > 0) {
                $part .= sprintf(', %s could not be checked', CountFormatter::format($outcome->failed));
            }
            if ($outcome->endedBy !== null) {
                $part .= ', and the rest were not checked' . self::endedEarly($outcome, 'them');
            }
            array_push($parts, $part, ...self::notListedParts($outcome));
        }

        return match (true) {
            $parts !== []                        => implode('; ', $parts),
            self::hintsAtAPathMapping($outcomes) => '',
            default                              => 'no source had anything to check',
        };
    }

    /** @param list<EnrichmentOutcome> $outcomes */
    private static function hintsAtAPathMapping(array $outcomes): bool
    {
        return array_any($outcomes, static fn(EnrichmentOutcome $outcome): bool => $outcome->unlisted->hintsAtAPathMapping());
    }

    /**
     * How many titles each media manager answered that it does not have, such as "3 titles are not
     * in Sonarr". Each is named by its connection, because another Sonarr may have the title. The
     * titles {@see pathMappingClause()} counts are left out, so no title is counted twice, and the
     * ones beside a library folder it names are said to be in other folders.
     *
     * @return list<string>
     */
    private static function notListedParts(EnrichmentOutcome $outcome): array
    {
        $named = $outcome->unlisted->foldersWithoutAny();
        $parts = [];
        foreach ($outcome->unlisted->others() as $connection => $count) {
            $parts[] = sprintf(
                '%s not in %s',
                isset($named[$connection])
                    ? CountFormatter::withNoun($count, 'title in another folder is', 'titles in other folders are')
                    : CountFormatter::withNoun($count, 'title is', 'titles are'),
                $connection,
            );
        }

        return $parts;
    }

    /**
     * Why a provider of a recheck stopped before it had asked about every title, and that the next
     * Deep Scan & Update asks about the titles it did not reach, because no other scan rechecks a
     * title that already holds an answer.
     */
    private static function endedEarly(EnrichmentOutcome $outcome, string $what): string
    {
        return ', because ' . $outcome->endedBy?->reason($outcome->phase->shortLabel()) . NameMark::fromStars(', so the next *Deep Scan & Update* checks ') . $what;
    }

    /**
     * What a recheck's walk found on disk, such as "4 files checked on disk, 1 changed", or
     * nothing when it walked no file.
     */
    private static function walkSummary(ScanStats $stats): string
    {
        $walked = $stats->getTotalScanned();
        if ($walked === 0) {
            return '';
        }
        $changed = $stats->getNewFiles() + $stats->getRenamed() + $stats->getMoved()
            + $stats->getRelinked() + $stats->getChanged() + $stats->getMissing();

        return sprintf(
            '%s checked on disk, %s changed',
            CountFormatter::withNoun($walked, 'file', 'files'),
            $changed === 0 ? 'none' : CountFormatter::format($changed),
        );
    }

    /** What a run that read the NFO files again did. */
    private static function nfoSummary(int $files): string
    {
        return $files === 0
            ? 'no NFO file was found in a library path that reads them'
            : CountFormatter::withNoun($files, 'NFO file was', 'NFO files were') . ' read';
    }

    /**
     * What the enrichment phases of a run that walked no files did, such as
     * "1 title refreshed from Sonarr, none changed".
     *
     * A phase that touched nothing is left out when another phase touched something, because a
     * Radarr pass over a TV folder is expected to find nothing there. It is '' where
     * {@see pathMappingClause()} says all there is.
     *
     * @param list<EnrichmentOutcome> $outcomes
     * @param list<ScanPhase> $leftOut
     */
    private static function enrichmentSummary(array $outcomes, array $leftOut, string $missingApiKeys): string
    {
        if ($outcomes === []) {
            $reasons = $leftOut === [] ? [] : [sprintf(
                'no %s connection serves the selected location',
                ListWords::joined(array_map(static fn(ScanPhase $phase): string => $phase->shortLabel(), $leftOut), 'or'),
            )];
            if ($missingApiKeys !== '') {
                $reasons[] = $missingApiKeys;
            }

            return 'nothing was refreshed, because '
                . ($reasons === [] ? 'no connection that this task reads is enabled' : ListWords::joined($reasons));
        }

        $parts = [];
        foreach ($outcomes as $outcome) {
            if (!$outcome->touchedAnything()) {
                continue;
            }

            $unit = $outcome->phase === ScanPhase::mediaInfo() ? ['file', 'files'] : ['title', 'titles'];
            $source = $outcome->phase->shortLabel();
            if ($outcome->refreshed === 0) {
                if ($outcome->failed > 0 || $outcome->unlisted->total() === 0) {
                    $parts[] = sprintf('%s could not be refreshed from %s', CountFormatter::withNoun($outcome->failed, $unit[0], $unit[1]), $source);
                }
                array_push($parts, ...self::notListedParts($outcome));
                continue;
            }

            $part = sprintf('%s refreshed from %s', CountFormatter::withNoun($outcome->refreshed, $unit[0], $unit[1]), $source);
            if ($outcome->changed !== null) {
                $part .= $outcome->changed === 0 ? ', none changed' : sprintf(', %s changed', CountFormatter::format($outcome->changed));
            }
            if ($outcome->failed > 0) {
                $part .= sprintf(', %s could not be refreshed', CountFormatter::format($outcome->failed));
            }
            array_push($parts, $part, ...self::notListedParts($outcome));
        }

        if ($parts !== [] || self::hintsAtAPathMapping($outcomes)) {
            return implode('; ', $parts);
        }

        $sources = array_map(
            static fn(EnrichmentOutcome $outcome): string => $outcome->phase->shortLabel(),
            $outcomes,
        );

        return sprintf('nothing in the selected location was refreshed from %s', ListWords::joined($sources, 'or'));
    }

    /**
     * Titles this run's moves left holding nothing, and titles its relinks left with no file row.
     *
     * It is the one clause here about a correct run. The files went where the user put them,
     * every counter is right, and the names they left behind stay because identity is durable
     * and a scan may not remove it. That is the design working, and it is also invisible: a
     * run that consolidates ten folders into one reports ten moves and says nothing about the
     * ten empty names now in the library.
     *
     * The count is of this run's own doing, not of the library, so a later scan that relocates
     * nothing says nothing, however many empty names are still there. Both kinds share one
     * clause, because Remove Empty Titles takes both, so its advice is said once.
     */
    private static function emptyTitlesClause(ScanStats $stats): ?string
    {
        $moved = $stats->getTitlesEmptiedByMoves();
        $relinked = $stats->getTitlesLeftWithoutFiles();
        $causes = array_values(array_filter([
            $moved > 0 ? sprintf('moving those files left %s holding no files at all', CountFormatter::withNoun($moved, 'title', 'titles')) : null,
            $relinked > 0 ? self::titlesLeftWithoutFilesClause($relinked) : null,
        ]));
        if ($causes === []) {
            return null;
        }

        return implode(', and ', $causes) . '. Nothing was removed, because '
            . ($moved > 0 ? 'a title and its episode numbering outlive the files that arrive and leave' : 'a title outlives the files that leave it')
            . NameMark::fromStars('. *Remove Empty Titles* in ') . NameMark::of(SettingsPath::Database->value) . ' lists them before it removes anything.';
    }

    /**
     * The titles this run left with no file row at all, because it placed their files in another
     * title, as a side file of a film joins the film's title or a fixed title depth moves files
     * to the title of another folder. The counts say only how many files were relinked, so a
     * person would otherwise find the empty titles only by looking for them.
     */
    private static function titlesLeftWithoutFilesClause(int $titles): string
    {
        return sprintf('the files this scan placed in another title left %s with no file at all', CountFormatter::withNoun($titles, 'title', 'titles'));
    }

    /**
     * A missing-file reconcile that stopped rather than take too much of the library.
     *
     * The counters cannot say this and neither can their absence, because the run walked its
     * scope, found what it found and closed with `Missing=0`, which is the number a healthy run
     * reports. Every other clause here describes something the scan could not see. This one
     * describes something it saw, believed and declined to act on, so it is stated as a decision
     * with a number rather than as a warning.
     */
    private static function refusedMissingClause(ScanStats $stats): ?string
    {
        $refused = $stats->getRefusedMissing();
        if ($refused <= 0) {
            return null;
        }

        // A live total of 0 is the unmeasured refusal, where the guard could not read the
        // count it sizes the deletion against, so the share it would quote does not exist.
        $liveTotal = $stats->getRefusedMissingLiveTotal();
        if ($liveTotal <= 0) {
            return sprintf(
                'this scan stopped before marking %s as missing, because the indexed-file count'
                . ' could not be read and the size of the deletion could not be checked. Nothing'
                . ' was marked and nothing was deleted. The database read failure is in the log.',
                CountFormatter::format($refused),
            );
        }

        $earlier = $stats->getRefusedMissingEarlier();
        if ($earlier > 0) {
            return sprintf(
                'this scan stopped before marking %s as missing. Automatic scans marked %s more'
                . ' missing in the last 24 hours, and together that is %.1f%% of the %s indexed'
                . ' files, more than automatic scans may remove. Nothing was marked and nothing was'
                . ' deleted. Check that every library path is mounted and spelled as this machine'
                . ' sees it; if the files really are gone, scan the libraries yourself to confirm it.',
                CountFormatter::withNoun($refused, 'file', 'files'),
                CountFormatter::format($earlier),
                ($refused + $earlier) * 100 / ($liveTotal + $earlier),
                CountFormatter::format($liveTotal + $earlier),
            );
        }

        return sprintf(
            'this scan stopped before marking %s of %s indexed files (%.1f%%) as missing,'
            . ' because that is more of the library than one unattended pass may remove.'
            . ' Nothing was marked and nothing was deleted. Check that every library path is'
            . ' mounted and spelled as this machine sees it. If the files really are gone,'
            . NameMark::fromStars(' raise *Bulk Delete Guard* in ') . NameMark::of(SettingsPath::Scanning->value) . ' and scan again.',
            CountFormatter::format($refused),
            CountFormatter::format($liveTotal),
            $refused * 100 / $liveTotal,
        );
    }

    /**
     * Configured paths the scan could not open, and therefore never walked.
     *
     * The reassurance is not padding. The safe behavior here, leaving the indexed rows of an
     * unreachable root alone rather than reconciling them as deleted, is what makes the
     * situation invisible, and a user told only that a path was skipped has every reason to fear
     * the library lost those files. Saying both makes the sentence actionable rather than
     * alarming.
     */
    private static function skippedRootsClause(ScanStats $stats): ?string
    {
        $roots = $stats->getSkippedRoots();
        if ($roots === []) {
            return null;
        }

        $clause = sprintf(
            '%s skipped because this machine cannot open %s: %s. Anything already indexed there was left'
            . ' untouched, not removed.',
            CountFormatter::withNoun(count($roots), 'configured path was', 'configured paths were'),
            count($roots) === 1 ? 'it' : 'them',
            ListWords::firstAndMore(UnreachableDirectory::paths($roots)),
        );

        // Each distinct reason is stated once. Six library paths on one dead mount share one
        // explanation, and repeating it six times turns the one sentence anybody reads into a
        // wall nobody does.
        $reasons = UnreachableDirectory::reasons($roots);

        return $reasons === [] ? $clause : $clause . ' ' . implode(' ', $reasons);
    }

    /**
     * Scope directories that had been deleted, and whose files this run therefore
     * reconciled as missing.
     *
     * It says what was done, where {@see skippedRootsClause()} says what was left alone, and
     * both exist because the run's own numbers cannot. A scan of a folder that is gone walks no
     * files, so it closes on `Scanned=0` with every counter at zero whether it marked six
     * hundred files missing or did nothing at all.
     *
     * The reassurance is the same kind as the one above and is there for the same reason.
     * Telling a user their files were marked missing reads as data loss to anyone who does not
     * already know that a soft-delete keeps identity, history and the row id, and that putting
     * the folder back restores every one of them.
     */
    private static function vanishedRootsClause(ScanStats $stats): ?string
    {
        $roots = $stats->getVanishedRootsThatHeldFiles();
        if ($roots === []) {
            return null;
        }

        // A scan the Bulk Delete Guard stopped marked nothing at all, so the folders it found
        // gone keep their files, and saying they were marked would contradict the clause before.
        if ($stats->getRefusedMissing() > 0) {
            return sprintf(
                '%s no longer on disk: %s. %s files are still in the library, because this scan stopped before marking them missing.',
                CountFormatter::withNoun(count($roots), 'scanned folder is', 'scanned folders are'),
                ListWords::firstAndMore($roots),
                count($roots) === 1 ? 'Its' : 'Their',
            );
        }

        return sprintf(
            '%s no longer on disk: %s. The files indexed under %s were marked missing rather than left behind.'
            . ' Identity and history are kept, so putting %s back restores them on the next scan.',
            CountFormatter::withNoun(count($roots), 'scanned folder is', 'scanned folders are'),
            ListWords::firstAndMore($roots),
            count($roots) === 1 ? 'it' : 'them',
            count($roots) === 1 ? 'it' : 'them',
        );
    }

    /**
     * Directories the walk met and could not open, so it never looked inside them.
     *
     * The walk survives an unreadable directory rather than dying on it, in
     * {@see \App\Library\Scanner\FileSearch}, which is necessary because mixed ownership is the
     * normal state of a NAS. Surviving is what makes it invisible, because the run finishes,
     * indexes what it could reach and reports the count it honestly found. On the TrueNAS
     * install that found this, the count was zero and the sentence said no files were found in
     * the selected location, for a library that was entirely there and entirely unreadable.
     *
     * The clause names ownership and permissions rather than a cause, because the app cannot
     * tell the two apart from here and both fixes live in the same place: the directory's mode
     * bits, or the account the app runs as. The container case of `--group-add` and the
     * bare-metal case of `chmod g+rx` are the same instruction to look there.
     *
     * The path list names three and counts the rest. One dead share can contribute hundreds
     * of directories, and the sentence a user reads must not become a wall they do not.
     */
    private static function unreadableDirectoriesClause(ScanStats $stats): ?string
    {
        // A collided spelling is in this list too, because the scope was not fully seen either
        // way, and it has already been named with its own reason. Leaving it here as well would
        // send someone to check the mode bits of a folder that reads perfectly.
        $directories = array_values(array_diff(
            $stats->getUnreadableDirectories(),
            array_keys($stats->getCollidedDirectories()),
            $stats->getPrivacyRefusedDirectories(),
            $stats->getPathTooLongDirectories(),
        ));
        if ($directories === []) {
            return null;
        }

        $count = count($directories);
        $list = ListWords::firstAndMore($directories);

        return sprintf(
            '%s could not be read (check ownership/permissions): %s. Nothing inside %s was indexed this run; rows'
            . ' already indexed there were kept, not deleted.',
            CountFormatter::withNoun($count, 'folder', 'folders'),
            $list,
            $count === 1 ? 'it' : 'them',
        );
    }

    /**
     * Roots that stopped answering, emptied, or have a share that is not mounted, each with why.
     * Their rows were kept, which the reader needs to hear, because the scan did not see them.
     */
    private static function lostRootsClause(ScanStats $stats): ?string
    {
        $roots = $stats->getRootsLostDuringScan();
        if ($roots === []) {
            return null;
        }

        return sprintf(
            '%s, so %s indexed there %s kept and none marked missing. Scan again once %s back.',
            LostRootReason::describe($roots, $stats->getLostRootReasons()),
            CountFormatter::withNoun($stats->getKeptWithLostRoots(), 'file', 'files'),
            $stats->getKeptWithLostRoots() === 1 ? 'was' : 'were',
            count($roots) === 1 ? 'it is' : 'they are',
        );
    }

    /**
     * The library paths that did not answer as the scan began, each with how long the scan
     * waited before it went on. A scan that waited 45 s for an NFS share on a lab guest closed
     * with a bare "Completed.", so this says it as {@see walkWaitsClause()} does for the walk.
     */
    private static function startWaitsClause(ScanStats $stats): ?string
    {
        $parts = [];
        foreach ($stats->getStartWaits() as $path => $seconds) {
            $parts[] = sprintf(
                '%s did not answer for %s when the scan began, so the scan waited and went on once it answered.',
                $path,
                DurationFormatter::words((int) round($seconds)),
            );
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * The library paths that did not answer while the walk was in them, each with how long the
     * scan waited. The walk waits in a kernel call for as long as a share's server is cut, and the
     * task log said only "Completed." after a wait of 254 s on a lab guest, so this says it.
     */
    private static function walkWaitsClause(ScanStats $stats): ?string
    {
        $parts = [];
        foreach ($stats->getWalkWaits() as $path => $seconds) {
            $parts[] = sprintf(
                '%s did not answer for %s while the walk was in it, so the scan waited and went on once it answered.',
                $path,
                DurationFormatter::words((int) round($seconds)),
            );
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * Directories whose path is longer than Linux opens, which the walk could not open whatever
     * their mode bits. Rows already indexed there were kept.
     */
    private static function pathTooLongDirectoriesClause(ScanStats $stats): ?string
    {
        $directories = $stats->getPathTooLongDirectories();
        if ($directories === []) {
            return null;
        }
        $count = count($directories);

        return sprintf(
            '%s could not be read because %s path is %s bytes or longer, the most Linux opens: %s. Shorten the folder names.'
            . ' Nothing inside %s was indexed this run; rows already indexed there were kept, not deleted.',
            CountFormatter::withNoun($count, 'folder', 'folders'),
            $count === 1 ? 'its' : 'their',
            CountFormatter::format(FileChangeClassifier::LINUX_PATH_MAX),
            ListWords::firstAndMore($directories),
            $count === 1 ? 'it' : 'them',
        );
    }

    /**
     * Directories macOS refused because the person has not allowed the app there under
     * Privacy & Security, measured on macOS 27 with a network share declined at its prompt.
     * The mode bits allow the read, so the ownership clause would send the reader to the
     * wrong place.
     */
    private static function privacyRefusedDirectoriesClause(ScanStats $stats): ?string
    {
        $directories = $stats->getPrivacyRefusedDirectories();
        if ($directories === []) {
            return null;
        }

        $count = count($directories);

        return sprintf(
            '%s could not be read: %s. %s Nothing inside %s was indexed this run; rows already indexed'
            . ' there were kept, not deleted.',
            CountFormatter::withNoun($count, 'folder', 'folders'),
            ListWords::firstAndMore($directories),
            PathReachability::privacyAdvice($directories[0], $count),
            $count === 1 ? 'it' : 'them',
        );
    }

    /**
     * Directory spellings the filesystem showed twice, which the walk indexed once.
     *
     * It is a different finding from the clause above and needs its own words. A folder in a
     * collided pair is perfectly readable: what is wrong is that the mount answers to two
     * spellings of one name, so the walk met the same directory twice and would otherwise have
     * indexed its files under two titles while the other folder's files stayed unreachable
     * under any name. Sending a reader to check ownership and permissions there teaches them
     * nothing, and the fix is to rename one of the two.
     *
     * Both names are given, because "one of these two" is not actionable and the pair is.
     */
    private static function collidedDirectoriesClause(ScanStats $stats): ?string
    {
        $collided = $stats->getCollidedDirectories();
        if ($collided === []) {
            return null;
        }

        $pairs = [];
        foreach ($collided as $skipped => $indexed) {
            $pairs[] = sprintf('"%s" and "%s"', $indexed, $skipped);
        }
        $list = ListWords::firstAndMore($pairs);

        return sprintf(
            'this filesystem lists %s under two spellings that differ only in capitalization,'
            . ' so each pair is one folder shown twice: %s. Each was indexed once, under the'
            . ' first spelling, and the second was counted as unreadable. Rename one of each'
            . ' pair if they are meant to be two folders.',
            CountFormatter::withNoun(count($collided), 'folder', 'folders'),
            $list,
        );
    }

    /**
     * Files the walk found and the pipeline refused because no configured library owns
     * their path.
     *
     * It names the cause and the fix rather than the symptom, because a path no configured
     * library owns is almost always a library path that does not match where the files are, and
     * the user cannot act on a bare count.
     */
    private static function unownedFilesClause(ScanStats $stats): ?string
    {
        $unownedFiles = $stats->getUnownedFiles();
        if ($unownedFiles <= 0) {
            return null;
        }

        return sprintf(
            '%s not indexed: no configured library path owns %s. Check the paths in ' . NameMark::of(SettingsPath::Libraries->value) . ' against'
            . ' where the files are.',
            CountFormatter::withNoun($unownedFiles, 'file was', 'files were'),
            $unownedFiles === 1 ? 'it' : 'them',
        );
    }

    /**
     * Files the walk enumerated and the classifier could not stat.
     *
     * A long share path gets its own sentence because it has a remedy and is otherwise quiet:
     * the run indexes fewer files than it checked, and only a per-file warning says why. The
     * sentence names PHP as what failed and says no Windows setting helps, because
     * `LongPathsEnabled` changes nothing PHP opens. See {@see FileChangeClassifier::statFailureReason()}.
     */
    private static function unreadableFilesClause(ScanStats $stats): ?string
    {
        $unreadable = $stats->getUnreadableFiles();
        if ($unreadable <= 0) {
            return null;
        }

        $tooLong = $stats->getPathTooLongFiles();
        if ($tooLong <= 0) {
            return sprintf(
                '%s found but could not be read, and %s not indexed. See the scan log for the paths.',
                CountFormatter::withNoun($unreadable, 'file was', 'files were'),
                $unreadable === 1 ? 'was' : 'were',
            );
        }

        $sentence = sprintf(
            '%s not indexed because %s path on a share is %s characters or longer and PHP could not open %s at'
            . ' that length. No Windows setting changes this, so shorten the folder and file names.',
            CountFormatter::withNoun($tooLong, 'file was', 'files were'),
            $tooLong === 1 ? 'its' : 'their',
            CountFormatter::format(FileChangeClassifier::WINDOWS_MAX_PATH),
            $tooLong === 1 ? 'it' : 'them',
        );

        // Both kinds can occur at once, so the sentence says so rather than letting the louder
        // one imply the count.
        $others = $unreadable - $tooLong;
        if ($others > 0) {
            $sentence .= sprintf(
                ' A further %d could not be read for other reasons. The scan log has them.',
                $others,
            );
        }

        return $sentence;
    }

    /**
     * Files that are in the library but whose media info could not be read.
     *
     * The distinction from {@see unreadableFilesClause()} above is why this is a second
     * clause. Those files were never indexed at all, because the walk could not open them.
     * These are indexed. They appear in /media, they have identity, and they are missing the
     * columns the library exists to show. The run's arithmetic does not change, because they
     * count as scanned, as new and as successes.
     *
     * The 11 that turned up on the test root were paths past Windows' MAX_PATH that PHP read.
     * Only the external tool could not, and it said so by exiting 0 with an empty payload. See
     * {@see \App\Core\Process\WindowsLongPath}. That is why the run reported `path_too_long=0`
     * while eleven files sat there with no format, duration or tracks, because the walk-time
     * counter is about a different failure.
     *
     * The clause names no cause, because unreadable is unreadable whether the file is truncated,
     * still copying or on a mount that went away, and the log holds the per-file detail.
     */
    private static function mediaInfoFailureClause(ScanStats $stats): ?string
    {
        $failures = $stats->getMediaInfoFailures();
        if ($failures <= 0) {
            return null;
        }

        // Both halves of the sentence are pluralized, and the second one carries its own noun,
        // so the noun and its verb agree because they travel together.
        return sprintf(
            '%s no media info: %s found but could not be read for format, duration, or track details. The log names each one.',
            CountFormatter::withNoun($failures, 'indexed file has', 'indexed files have'),
            $failures === 1 ? 'the file was' : 'the files were',
        );
    }

    /**
     * Files the walk indexed that were gone when the media info pass reached them.
     *
     * A long first scan reads media info hours after the walk, and Sonarr and Radarr replace
     * files in that time. Such a file is not unreadable, so it is not a failure. The run walks
     * their folders again after the media info pass when it can, and otherwise the next scan
     * indexes what replaced them.
     */
    private static function mediaInfoGoneClause(ScanStats $stats): ?string
    {
        $gone = $stats->getMediaInfoGone();
        if ($gone <= 0) {
            return null;
        }

        return sprintf(
            '%s replaced or removed before %s media info was read; %s.',
            CountFormatter::withNoun($gone, 'file was', 'files were'),
            $gone === 1 ? 'its' : 'their',
            $stats->wereMediaInfoGoneRewalked()
                ? 'this scan indexed what replaced ' . ($gone === 1 ? 'it' : 'them')
                : 'the next scan indexes what replaced ' . ($gone === 1 ? 'it' : 'them'),
        );
    }

    /**
     * The folders a running run takes files from or puts files into, which the scan left as they were
     * and for which Tabularr queues a scan once the run is done with them.
     */
    private static function leftFoldersClause(ScanStats $stats): ?string
    {
        $left = $stats->getLeftFolders();
        $folders = count(array_merge(...array_values($left)));
        if ($folders === 0) {
            return null;
        }
        $runs = [];
        foreach ($left as $jobId => $named) {
            $runs[] = 'task #' . $jobId . ' (' . (string) reset($named) . ')';
        }

        return sprintf(
            '%s as %s, because %s %s moving files there; Tabularr scans %s once %s.',
            CountFormatter::withNoun($folders, 'folder was left', 'folders were left'),
            $folders === 1 ? 'it was' : 'they were',
            ListWords::joined($runs),
            count($runs) === 1 ? 'was' : 'were',
            $folders === 1 ? 'it' : 'them',
            count($runs) === 1 ? 'that task has ended' : 'those tasks have ended',
        );
    }

    /**
     * New or changed files the scan left as they were, because they were still being written,
     * as a copy in flight is. A changed one keeps its row, and the next scan of its folder,
     * which the folder watcher starts when the write ends, reads it.
     */
    private static function stillWrittenClause(ScanStats $stats): ?string
    {
        $written = $stats->getStillWritten();
        if ($written <= 0) {
            return null;
        }
        $one = $written === 1;

        return sprintf(
            '%s still being written, so this scan left %s; the next scan of %s reads %s.',
            CountFormatter::withNoun($written, 'file was', 'files were'),
            $one ? 'it as it was' : 'them as they were',
            $one ? 'its folder' : 'their folders',
            $one ? 'it' : 'them',
        );
    }

    /**
     * Albums a media manager pass found no artist for, with no answer saying it lacks them.
     *
     * They hold no "asked, no match" row, so the next scan looks up their artists again. A
     * scan leaves one only when Lidarr did not answer. Left unsaid, the gap reads as a lower
     * match rate with no cause.
     */
    /**
     * The pages each media server was asked for and did not answer, such as the read of which
     * albums carry a Plex label. Each leaves the rows it would have refreshed as they were, and
     * the sync does not mark its library as read, so the next run reads that library again.
     */
    private static function unreadServerPagesClause(ScanStats $stats): ?string
    {
        $parts = [];
        foreach ($stats->getEnrichmentOutcomes() as $outcome) {
            if ($outcome->unreadPages > 0) {
                $parts[] = sprintf(
                    '%s %s was asked for could not be read, so the next run reads %s again.',
                    CountFormatter::withNoun($outcome->unreadPages, 'page that', 'pages that'),
                    $outcome->phase->shortLabel(),
                    $outcome->unreadPages === 1 ? 'its library' : 'their libraries',
                );
            }
        }

        return $parts === [] ? null : implode(' ', $parts);
    }

    /**
     * The media managers that answered that they have none of the titles they were asked about, or
     * none of a library folder's, with how many those are. The count alone would read as titles a
     * person never added there, where a wrong path mapping is nearly always why, as the sync's own
     * warning on the Events page says. The folders of a connection that has no title at all are not
     * named, because the fault is then the whole connection's.
     *
     * Where the manager's own list showed that it has such titles under another path, the clause
     * names that path, which proves the mapping wrong, and says the usual cause only of the rest.
     */
    private static function pathMappingClause(ScanStats $stats): ?string
    {
        $proved = [];
        $usual = [];
        foreach ($stats->getEnrichmentOutcomes() as $outcome) {
            $unlisted = $outcome->unlisted;
            foreach ($unlisted->connectionsWithoutAny() as $connection => $titles) {
                $connection = (string) $connection;
                $asked = sprintf('the %s Tabularr asked it about', CountFormatter::withNoun($titles, 'title', 'titles'));
                $elsewhere = $unlisted->elsewhere($connection);
                if ($elsewhere !== null) {
                    $proved[] = self::heldElsewhere($connection, $titles, 'Tabularr asked it about', $elsewhere);
                } else {
                    $usual[] = sprintf('%s has none of %s', $connection, $asked);
                }
            }
            foreach ($unlisted->foldersWithoutAny() as $connection => $folders) {
                $connection = (string) $connection;
                $plain = [];
                foreach ($folders as $folder => $titles) {
                    $elsewhere = $unlisted->elsewhere($connection, (string) $folder);
                    if ($elsewhere !== null) {
                        $proved[] = self::heldElsewhere($connection, $titles, 'in ' . $folder, $elsewhere);
                    } else {
                        $plain[(string) $folder] = $titles;
                    }
                }
                if ($plain !== []) {
                    $usual[] = sprintf(
                        '%s has none of the %s in %s',
                        $connection,
                        CountFormatter::withNoun(array_sum($plain), 'title', 'titles'),
                        ListWords::bounded(array_map(strval(...), array_keys($plain))),
                    );
                }
            }
        }
        if ($proved === [] && $usual === []) {
            return null;
        }
        $sentences = $proved;
        if ($usual !== []) {
            $sentences[] = (count($usual) === 2 ? implode(', and ', $usual) : ListWords::joined($usual)) . '. The usual cause is a missing or wrong path mapping.';
        }

        return implode(' ', $sentences) . ' Check ' . SettingsPath::Connections->then('Path Mappings') . '.';
    }

    /**
     * That a connection has some titles under other folders of its own than the ones Tabularr has
     * them in, and how many of them, such as "Lab Radarr has 9 of the 12 titles in /media/Kids under
     * another folder, /movies/Kids, and does not have the other 3."
     *
     * @param string $where where Tabularr has them, such as "in /media/Kids"
     * @param array{int, list<string>} $elsewhere how many of the titles it has under another path, and those paths
     */
    private static function heldElsewhere(string $connection, int $titles, string $where, array $elsewhere): string
    {
        [$held, $at] = $elsewhere;
        $held = min($held, $titles);
        $named = sprintf('the %s %s', CountFormatter::withNoun($titles, 'title', 'titles'), $where);

        return sprintf(
            '%s has %s under %s, %s%s.',
            $connection,
            $held === $titles ? $named : CountFormatter::format($held) . ' of ' . $named,
            count($at) === 1 ? 'another folder' : 'other folders',
            ListWords::bounded($at),
            $held === $titles ? '' : ', and does not have the other ' . CountFormatter::format($titles - $held),
        );
    }

    private static function unplacedAlbumsClause(ScanStats $stats): ?string
    {
        $parts = [];
        foreach ($stats->getUnplacedAlbumCounts() as $mediaManager => $count) {
            if ($count > 0) {
                $parts[] = sprintf(
                    '%s not matched to %s yet. The next scan looks up %s.',
                    CountFormatter::withNoun($count, 'album is', 'albums are'),
                    $mediaManager,
                    CountFormatter::noun($count, 'its artist', 'their artists'),
                );
            }
        }

        return $parts === [] ? null : implode(' ', $parts);
    }
}
