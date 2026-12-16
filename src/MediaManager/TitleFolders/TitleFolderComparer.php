<?php

declare(strict_types=1);

namespace App\MediaManager\TitleFolders;

use App\Core\Utils\TitleNormalizer;
use App\Library\Rename\EmptyIdTag;
use App\Library\Scanner\FolderIdParser;
use App\MediaManager\Models\MediaManagerFolderSuggestion;

/**
 * Sorts each difference between a title folder's name and its media manager's suggestion into
 * a {@see TitleFolderDifference}.
 *
 * A name reads as a title, an optional `(year)` and id tokens in the spellings
 * {@see FolderIdParser} reads. The ids compare by value, so `[tvdbid-1]` and `{tvdb-1}` are
 * the same id. Titles compare after folding accents, case and punctuation away.
 */
final class TitleFolderComparer
{
    /** The provider id types a folder name can carry. */
    private const array ID_TYPES = ['tvdb', 'tmdb', 'imdb'];

    public function compare(MediaManagerFolderSuggestion $suggestion): TitleFolderComparison
    {
        $current = $suggestion->currentFolder;
        $suggested = $suggestion->suggestedFolder;
        $folderIds = FolderIdParser::parse($current);
        $folderId = self::idOf($folderIds, $suggestion->idType);

        if ($suggestion->holdsAnotherTitle()) {
            return self::anotherTitleHeld($suggestion, $folderId);
        }

        $kinds = [];
        if ($folderId !== '' && $suggestion->managerId !== '' && $folderId !== strtolower($suggestion->managerId)) {
            $kinds[] = TitleFolderDifference::IdChanged;
        }
        if ($suggestion->goneAtSource || $suggestion->replacementId !== null) {
            $kinds[] = TitleFolderDifference::IdGoneAtSource;
        }
        if ($suggested !== null && $suggested !== $current) {
            $kinds = [...$kinds, ...self::nameKinds($current, $suggested, $folderIds, $kinds !== [])];
        }

        $unique = [];
        foreach ($kinds as $kind) {
            $unique[$kind->value] = $kind;
        }
        $kinds = array_values($unique);
        usort($kinds, static fn(TitleFolderDifference $a, TitleFolderDifference $b): int => $a->rank() <=> $b->rank());

        return new TitleFolderComparison(
            currentFolder  : $current,
            suggestedFolder: $suggested,
            kinds          : $kinds,
            idType         : $suggestion->idType,
            folderId       : $folderId === '' ? '' : $suggestion->idType . '-' . $folderId,
            managerId      : $suggestion->managerId === '' ? '' : $suggestion->idType . '-' . $suggestion->managerId,
            replacementId  : $suggestion->replacementId,
        );
    }

    /**
     * The comparison of a folder whose own id names a live title other than the one the media
     * manager holds. The suggested name is the other title's, so the comparison offers none,
     * and the name's title and year are not compared.
     */
    private static function anotherTitleHeld(MediaManagerFolderSuggestion $suggestion, string $folderId): TitleFolderComparison
    {
        $kinds = [TitleFolderDifference::WrongTitleHeld];
        if ($suggestion->goneAtSource) {
            $kinds[] = TitleFolderDifference::IdGoneAtSource;
        }

        return new TitleFolderComparison(
            currentFolder  : $suggestion->currentFolder,
            suggestedFolder: null,
            kinds          : $kinds,
            idType         : $suggestion->idType,
            folderId       : $folderId === '' ? '' : $suggestion->idType . '-' . $folderId,
            managerId      : $suggestion->managerId === '' ? '' : $suggestion->idType . '-' . $suggestion->managerId,
        );
    }

    /**
     * Whether a folder name names a title, as `Romance (2002)`, by the comparison the report
     * makes: neither the title nor the year differs. A shortened title, letter case and
     * punctuation still name the same title.
     */
    public static function namesTitle(string $folder, string $title): bool
    {
        $kinds = self::nameKinds($folder, $title, FolderIdParser::parse($folder), true);

        return !in_array(TitleFolderDifference::TitleChanged, $kinds, true)
            && !in_array(TitleFolderDifference::YearChanged, $kinds, true);
    }

    /**
     * The kinds that differ outside the media manager's own id: a missing id token, the title
     * and the year. A difference left over after those reads as case or punctuation, unless
     * an id difference already explains it.
     *
     * @param array{tvdb: ?int, tmdb: ?int, imdb: ?string} $folderIds
     * @return list<TitleFolderDifference>
     */
    private static function nameKinds(string $current, string $suggested, array $folderIds, bool $idExplained): array
    {
        $kinds = [];
        $suggestedIds = FolderIdParser::parse($suggested);
        foreach (self::ID_TYPES as $type) {
            if ($suggestedIds[$type] !== null && $folderIds[$type] === null) {
                $kinds[] = TitleFolderDifference::IdMissing;
                break;
            }
        }

        [$folderTitle, $folderYear] = self::titleAndYear($current);
        [$suggestedTitle, $suggestedYear] = self::titleAndYear($suggested);
        if ($folderYear !== null && $suggestedYear !== null && $folderYear !== $suggestedYear) {
            $kinds[] = TitleFolderDifference::YearChanged;
        }
        if ($folderTitle !== $suggestedTitle) {
            $kinds[] = match (true) {
                self::fold($folderTitle) === self::fold($suggestedTitle) => TitleFolderDifference::CaseOrPunctuation,
                self::isShortened(self::fold($folderTitle), self::fold($suggestedTitle)) => TitleFolderDifference::Shortened,
                default => TitleFolderDifference::TitleChanged,
            };
        } elseif ($folderYear === null && $suggestedYear !== null) {
            $kinds[] = TitleFolderDifference::Shortened;
        }

        if ($kinds === [] && !$idExplained) {
            $kinds[] = TitleFolderDifference::CaseOrPunctuation;
        }

        return $kinds;
    }

    /**
     * The name's title and its trailing year, with every id token removed, one that holds no id
     * included, and spaces collapsed.
     *
     * @return array{0: string, 1: ?string}
     */
    private static function titleAndYear(string $folder): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', FolderIdParser::stripTokens(EmptyIdTag::leftOut($folder))) ?? $folder);
        if (preg_match('/^(.*\S)\s*\((\d{4})\)$/u', $name, $match) === 1) {
            return [$match[1], $match[2]];
        }

        return [$name, null];
    }

    /** The title in lowercase ASCII with every character but a letter, a digit and a space removed. */
    private static function fold(string $title): string
    {
        $letters = preg_replace('/[^a-z0-9 ]+/', '', TitleNormalizer::normalize($title)) ?? '';

        return trim(preg_replace('/ +/', ' ', $letters) ?? $letters);
    }

    /**
     * Whether the folded folder title is a shorter form of the folded suggested one: a cut
     * from the end, or the same words in order with some left out after the first. A title
     * that drops its first word, as `Romance` for `The Romance`, reads as another title.
     */
    private static function isShortened(string $folder, string $suggested): bool
    {
        if ($folder === '' || strlen($folder) >= strlen($suggested)) {
            return false;
        }
        if (str_starts_with($suggested, $folder)) {
            return true;
        }

        $remaining = explode(' ', $suggested);
        $words = explode(' ', $folder);
        if ($words[0] !== $remaining[0]) {
            return false;
        }
        foreach ($words as $word) {
            $at = array_search($word, $remaining, true);
            if ($at === false) {
                return false;
            }
            $remaining = array_slice($remaining, $at + 1);
        }

        return true;
    }

    /** @param array{tvdb: ?int, tmdb: ?int, imdb: ?string} $ids */
    private static function idOf(array $ids, string $idType): string
    {
        $id = $ids[$idType] ?? null;

        return $id === null ? '' : strtolower((string) $id);
    }
}
