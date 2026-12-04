<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Library\Rename\RenameRules;
use App\Library\Rename\RenameTargetName;
use App\Library\Rename\SidecarFiles;
use App\Library\Rename\SidecarMove;
use App\Tasks\Batch\Results\FileReport;
use App\Tasks\Batch\Results\FileReportDetail;
use App\Tasks\Batch\Results\FileReportTagTone;

/**
 * The parts every rename task's report shares, for the task monitor.
 *
 * A real rename is drawn as a diff of the old and new name, so a report names the rule
 * behind it rather than the names. A dry run renames nothing and has no diff, so its report
 * carries the name a real run would give the file.
 */
final class RenameReport
{
    /** What a rename to an episode order, or its undo, says of a series whose `.plexmatch` is not the app's. */
    public const string FOREIGN_PLEXMATCH = 'Its .plexmatch was not written by Tabularr and stays as it is, so Plex goes by what it says.';

    /** How the Number tag names each Order option of the bulk rename dialog, and nothing for Selection. */
    private const array NUMBER_ORDER_WORDS = [
        'selection'      => '',
        'name'           => ', in name order',
        'modified'       => ', in modified date order',
        'season_episode' => ', in episode order',
    ];

    /** The option labels the bulk rename dialog shows for each case transform. */
    private const array CASE_LABELS = [
        'title'    => 'Title Case',
        'lower'    => 'lowercase',
        'upper'    => 'UPPERCASE',
        'sentence' => 'Sentence case',
    ];

    /** What the Replace tag calls each Match option of the bulk rename dialog. */
    private const array MATCH_WORDS = [
        'literal'  => 'the text',
        'wildcard' => 'the wildcard',
        'regex'    => 'the regex',
    ];

    /** How the Replace tag reads each Occurrences option before the match word. */
    private const array OCCURRENCE_WORDS = [
        'all'   => '',
        'first' => 'the first match of ',
        'last'  => 'the last match of ',
    ];

    /** The label of the row that names the sidecar files that move with a video. */
    public const string SIDECARS = 'Sidecars';

    /** The label of the name a dry run would give the file, which the task monitor draws as a rename. */
    public const string NEW_NAME = 'New name';


    /** The report with the name a dry run would give the file, or unchanged for a real run. */
    public static function withNewName(FileReport $report, bool $dryRun, string $newName): FileReport
    {
        return $dryRun ? $report->withDetail(FileReportDetail::tags(self::NEW_NAME, [['text' => $newName]], FileReportTagTone::Changed)) : $report;
    }

    /**
     * The report with a Sidecars row naming the sidecar files that move with the video, each by
     * its new name with its old name on hover, as Rename Files names them. A dry run passes the
     * moves {@see \App\Library\Rename\SidecarFiles::wouldRenameWith()} finds, so it names every
     * subtitle, picture, and other sidecar the real run renames, and a real run passes the ones
     * that moved, which its File History records too.
     *
     * @param list<SidecarMove> $moves
     */
    public static function withSidecars(FileReport $report, array $moves): FileReport
    {
        if ($moves === []) {
            return $report;
        }

        return $report->withDetail(FileReportDetail::tags(self::SIDECARS, array_map(
            static fn(SidecarMove $move): array => ['text' => SidecarFiles::shownName($move), 'title' => 'From ' . SidecarFiles::shownName($move, old: true)],
            $moves,
        ), FileReportTagTone::Changed));
    }

    /**
     * The report of a file skipped because the Long Name Handling mode refuses its new name, with the
     * refusal as its detail.
     *
     * @param Result<mixed> $refusal
     */
    public static function tooLong(Result $refusal): FileReport
    {
        return FileReport::summary(ucfirst(RenameTargetName::TOO_LONG_REASON))->withDetail(FileReportDetail::text($refusal->getMessage()));
    }

    /**
     * One tag per rule family the set turns on, named as the bulk rename dialog names it,
     * with what the rule does on hover.
     *
     * @return list<array{text: string, title: string}>
     */
    public static function ruleTags(RenameRules $rules): array
    {
        $tags = [];
        if ($rules->find !== '') {
            $tags[] = ['text' => 'Replace', 'title' => sprintf(
                'Replaces %s%s "%s" with "%s"',
                $rules->matchMode === 'wildcard' ? 'a name matching ' : self::OCCURRENCE_WORDS[$rules->occurrence] ?? '',
                self::MATCH_WORDS[$rules->matchMode] ?? 'the text',
                $rules->find,
                $rules->replaceWith,
            )];
        }
        if ($rules->prefix !== '') {
            $tags[] = ['text' => 'Prefix', 'title' => 'Adds "' . $rules->prefix . '" before the name'];
        }
        if ($rules->suffix !== '') {
            $tags[] = ['text' => 'Suffix', 'title' => 'Adds "' . $rules->suffix . '" after the name'];
        }
        if ($rules->insertText !== '') {
            $tags[] = ['text' => 'Insert', 'title' => sprintf(
                'Inserts "%s" at position %d%s',
                $rules->insertText,
                $rules->insertPos,
                self::fromEnd($rules->insertFrom),
            )];
        }
        if ($rules->removePosition > 0 && $rules->removeCount > 0) {
            $tags[] = ['text' => 'Remove', 'title' => sprintf(
                'Removes %s from position %d%s',
                CountFormatter::withNoun($rules->removeCount, 'character', 'characters'),
                $rules->removePosition,
                self::fromEnd($rules->removeFrom),
            )];
        }
        if ($rules->numberEnabled) {
            $tags[] = ['text' => 'Number', 'title' => sprintf(
                'Numbers from %d in steps of %d%s%s%s',
                $rules->numberStart,
                $rules->numberIncrement,
                $rules->numberPlacement === 'pos'
                    ? sprintf(' at position %d%s', $rules->numberPos, self::fromEnd($rules->numberPosFrom))
                    : '',
                self::NUMBER_ORDER_WORDS[$rules->numberOrder] ?? '',
                $rules->numberRestartPerFolder ? ', restarting in each folder' : '',
            )];
        }
        if ($rules->padNumbers) {
            $tags[] = ['text' => 'Pad numbers', 'title' => sprintf(
                'Pads each number in the name to %s',
                CountFormatter::withNoun($rules->padNumbersWidth, 'digit', 'digits'),
            )];
        }
        if (isset(self::CASE_LABELS[$rules->caseTransform])) {
            $tags[] = ['text' => 'Case', 'title' => self::CASE_LABELS[$rules->caseTransform]];
        }
        foreach ([
            'Replace problematic path characters' => $rules->cleanupProblematicChars,
            'Remove extra spaces'                 => $rules->cleanupCollapseSpaces,
            'Trim ends'                           => $rules->cleanupTrim,
            'Remove empty brackets'               => $rules->cleanupEmptyBrackets,
            'Remove diacritics'                   => $rules->normalizeDiacritics,
            'Replace symbols and emoji'           => $rules->replaceSymbols,
        ] as $label => $on) {
            if ($on) {
                $tags[] = ['text' => $label, 'title' => ''];
            }
        }
        if ($rules->extTransform === 'lower') {
            $tags[] = ['text' => 'Extension', 'title' => 'lowercase'];
        } elseif ($rules->extTransform === 'replace' && $rules->extReplace !== '') {
            $tags[] = ['text' => 'Extension', 'title' => 'Replaces the extension with ' . $rules->extReplace];
        }

        return $tags;
    }

    /** The words a position counted from the end carries after it, and none for the start. */
    private static function fromEnd(string $from): string
    {
        return $from === 'end' ? ', counting from the end' : '';
    }
}
