<?php

declare(strict_types=1);

namespace PresetSite\Api;

use PresetSite\Catalog\GivenFile;
use PresetSite\Catalog\Preset;
use PresetSite\Ratings\Score;
use PresetSite\Submissions\License;

/**
 * A preset as the list for the app names it.
 */
final class ListEntry
{
    /**
     * A preset a person made as the list for the app names it, with its file and its standing. The average is
     * left out under five ratings, and the order is the weighted score the website's Best rated sorts by.
     *
     * @param array<string, string|int|null> $row
     * @param list<string>                   $collections The approved collections it is in.
     * @return array<string, mixed>
     */
    public static function ofRow(array $row, float $mean, array $collections = []): array
    {
        $text   = static fn(string $key): string => (string) ($row[$key] ?? '');
        $score  = Score::fromRow($row);
        $rating = ['count' => $score->ratings];
        if ($score->isShown()) {
            $rating['average'] = round($score->stars / $score->ratings, 1);
        }
        $rating['order'] = round($score->weighted($mean), 4);

        return [
            'id'          => $text('id'),
            'kind'        => $text('kind'),
            'name'        => $text('name'),
            'category'    => $text('category'),
            'description' => $text('description'),
            'words'       => $text('words'),
            'author'      => GivenFile::author($text('login')),
            'login'       => $text('login'),
            'license'     => (License::tryFrom($text('license')) ?? License::Zero)->label(),
            'number'      => (int) ($row['number'] ?? 1),
            'made_with'   => $text('made_with'),
            'published'   => substr($text('public_since'), 0, 10),
            'updated'     => substr($text('decided_at'), 0, 10),
            'note'        => $text('changes'),
            'rating'      => $rating,
            'saves'       => (int) ($row['saves'] ?? 0),
            'downloads'   => $score->downloads,
            'collections' => $collections,
            'file'        => $text('json'),
        ];
    }

    /**
     * One of Tabularr's own as the list for the app names it when it is asked for by its id: with its file and
     * without standing, which Tabularr's own have none of.
     *
     * @return array<string, mixed>
     */
    public static function ofOwn(Preset $preset): array
    {
        return [
            'id'          => $preset->id,
            'kind'        => $preset->kind->value,
            'name'        => $preset->name,
            'category'    => $preset->category,
            'description' => $preset->description,
            'words'       => '',
            'author'      => GivenFile::OWN_AUTHOR,
            'license'     => GivenFile::OWN_LICENSE,
            'number'      => 1,
            'made_with'   => $preset->madeWith,
            'login'       => '',
            'own'         => true,
            'file'        => $preset->json,
        ];
    }
}
