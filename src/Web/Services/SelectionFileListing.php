<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Files\FileExtension;
use App\Core\Files\FileTypeService;
use App\Core\Utils\CountFormatter;

/**
 * The fold of the Delete, Move, and Copy dialogs that names the files a button acts on, grouped
 * by the folder each file is in, and the sentence that says what kinds of file the filters hide.
 *
 * A file the table's filters hide carries a mark, so Folders mode, which acts on every file of
 * its folders, shows which of them the table does not show. A long list names its first
 * thousand files and counts the rest in {@see moreSentence()}, which the dialog draws below the
 * fold, so a dialog over many thousand files stays quick to open and the count is seen whether
 * the fold is open or closed.
 *
 * @phpstan-type ListingEntry array{path: string, hidden: bool}
 * @phpstan-type ListingGroup array{folder: string, files: list<array{name: string, hidden: bool}>}
 * @phpstan-type Listing array{groups: list<ListingGroup>, more: int}
 */
final class SelectionFileListing
{
    /** The files a fold names before it counts the rest. */
    public const int LIMIT = 1000;

    /** What becomes of the files the Delete dialog's fold does not list, of many and of one. */
    public const array MORE_TRASH = ['they move to the trash too', 'it moves to the trash too'];

    /** What becomes of the files the Move dialog's fold does not list, of many and of one. */
    public const array MORE_MOVE = ['they are moved too', 'it is moved too'];

    /** What becomes of the files the Copy dialog's fold does not list, of many and of one. */
    public const array MORE_COPY = ['they are copied too', 'it is copied too'];

    /** The plural and singular word of each kind of file the hidden sentence names. */
    private const array KINDS = [
        FileTypeService::CATEGORY_VIDEO    => ['videos', 'a video'],
        FileTypeService::CATEGORY_AUDIO    => ['audio files', 'an audio file'],
        FileTypeService::CATEGORY_SUBTITLE => ['subtitles', 'a subtitle'],
        FileTypeService::CATEGORY_IMAGE    => ['images', 'an image'],
    ];

    /** The words of every kind {@see KINDS} does not name. */
    private const array OTHER_KIND = ['other files', 'another file'];

    /**
     * The files grouped by folder in path order, the first `$limit` of them, and how many more.
     *
     * @param list<ListingEntry> $entries
     * @return Listing
     */
    public static function of(array $entries, int $limit = self::LIMIT): array
    {
        $paths = array_column($entries, 'hidden', 'path');
        uksort($paths, static fn(string $left, string $right): int => strnatcasecmp($left, $right));

        /** @var array<string, list<array{name: string, hidden: bool}>> $byFolder */
        $byFolder = [];
        foreach (array_slice($paths, 0, max(0, $limit), true) as $path => $hidden) {
            $path = (string) $path;
            $byFolder[dirname($path)][] = ['name' => basename($path), 'hidden' => $hidden];
        }
        $groups = [];
        foreach ($byFolder as $folder => $files) {
            $groups[] = ['folder' => (string) $folder, 'files' => $files];
        }

        return ['groups' => $groups, 'more' => max(0, count($paths) - max(0, $limit))];
    }

    /**
     * The sentence that counts the files a fold does not list and says they go with the rest, as
     * "301 more files are not listed, and they move to the trash too."
     *
     * @param array{string, string} $fate {@see MORE_TRASH}, {@see MORE_MOVE}, or {@see MORE_COPY}
     */
    public static function moreSentence(int $more, array $fate): string
    {
        return $more === 1
            ? '1 more file is not listed, and ' . $fate[1] . '.'
            : CountFormatter::format($more) . ' more files are not listed, and ' . $fate[0] . '.';
    }

    /**
     * Several lists in one fold, such as the files of each title, each grouped by folder as
     * {@see of()} groups it. The limit counts across all of them in order, so a list that comes
     * after the first `$limit` files has no group, and its files join the count of the rest.
     *
     * @param list<list<ListingEntry>> $sections
     * @return array{sections: list<list<ListingGroup>>, more: int}
     */
    public static function ofSections(array $sections, int $limit = self::LIMIT): array
    {
        $left = max(0, $limit);
        $more = 0;
        $listed = [];
        foreach ($sections as $entries) {
            $listing = self::of($entries, $left);
            $listed[] = $listing['groups'];
            $more += $listing['more'];
            foreach ($listing['groups'] as $group) {
                $left -= count($group['files']);
            }
        }

        return ['sections' => $listed, 'more' => $more];
    }

    /** The kind of file a path names, one of {@see KINDS}' categories or "other". */
    public static function kindOf(string $path): string
    {
        $category = FileTypeService::getCategory(FileExtension::of($path));

        return isset(self::KINDS[$category]) ? $category : FileTypeService::CATEGORY_OTHER;
    }

    /**
     * How many of the paths are of each kind, by {@see kindOf()}.
     *
     * @param list<string> $paths
     * @return array<string, int>
     */
    public static function kindCounts(array $paths): array
    {
        $counts = [];
        foreach ($paths as $path) {
            $kind = self::kindOf($path);
            $counts[$kind] = ($counts[$kind] ?? 0) + 1;
        }

        return $counts;
    }

    /**
     * "The 5 folders also hold 51 files the filters hide, 12 of them videos, 30 subtitles, and 9
     * other files.", or empty when the filters hide none. Videos come first, because a hidden
     * video is the file a person least expects a folder to take with it.
     *
     * @param array<string, int> $kindCounts The hidden files of each kind, from {@see kindCounts()}.
     */
    public static function hiddenSentence(int $folderCount, array $kindCounts): string
    {
        $counts = array_filter($kindCounts, static fn(int $count): bool => $count > 0);
        $hidden = array_sum($counts);
        if ($hidden === 0) {
            return '';
        }
        uksort($counts, static fn(string $left, string $right): int => [$left !== FileTypeService::CATEGORY_VIDEO, $counts[$right]] <=> [$right !== FileTypeService::CATEGORY_VIDEO, $counts[$left]]);

        $lead = $folderCount === 1
            ? 'The folder also holds '
            : 'The ' . CountFormatter::format($folderCount) . ' folders also hold ';
        $sentence = $lead . CountFormatter::withNoun($hidden, 'file', 'files') . ' the filters hide';
        if (count($counts) === 1) {
            $words = self::KINDS[array_key_first($counts)] ?? self::OTHER_KIND;

            return $sentence . ($hidden === 1 ? ', ' . $words[1] : ', all of them ' . $words[0]) . '.';
        }
        $parts = [];
        foreach ($counts as $kind => $count) {
            $words = self::KINDS[$kind] ?? self::OTHER_KIND;
            $parts[] = CountFormatter::format($count) . ($parts === [] ? ' of them ' : ' ') . ($count === 1 ? $words[1] : $words[0]);
        }
        $last = array_pop($parts);
        $list = implode(', ', $parts) . (count($parts) > 1 ? ', and ' : ' and ') . $last;

        return $sentence . ', ' . $list . '.';
    }
}
