<?php

declare(strict_types=1);

namespace App\Web\Services;

use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\MediaTable\Fields\MediaColumnReferenceCatalog;
use App\MediaTable\Fields\PageResolvedFields;
use App\MediaTable\Fields\PlexNotSentFields;
use App\MetadataProvider\EpisodeText\LeftOut;
use App\MetadataProvider\EpisodeText\SeriesTexts;
use App\Web\Models\MediaTableRow;

/**
 * Fills the Not Sent by Tabularr columns of the Plex groups on a page of the Media page with the names
 * of the fields that Tabularr shows and does not send to Plex, and a tooltip that says why each is
 * left out.
 *
 * The page's statement reads each row's keys, see {@see PlexNotSentFields}, and one call of
 * {@see SeriesTexts::leftOutOf()} answers every title, season, and episode on the page, so a page
 * costs the same few reads however many rows it has. A cell with nothing left out is empty, and a
 * page whose read fails leaves its cells empty, as the other lookups after the page do.
 */
class PlexNotSentColumnResolver
{
    public function __construct(
        private readonly SeriesTexts $texts,
        private readonly ResultHandler $resultHandler,
    ) {}

    /**
     * @param list<MediaTableRow> $rows
     * @param list<string> $visibleColumnKeys
     * @return list<MediaTableRow>
     */
    public function resolve(array $rows, array $visibleColumnKeys): array
    {
        $rowKeys = [];
        $columns = MediaColumnReferenceCatalog::columns();
        foreach (PlexNotSentFields::KEYS as $key) {
            $grain = PlexNotSentFields::grainOf($key);
            if ($grain !== null && in_array($key, $visibleColumnKeys, true)) {
                $rowKeys[$grain] = Cast::toString($columns[$key]['row_key'] ?? '');
            }
        }
        if ($rows === [] || $rowKeys === []) {
            return $rows;
        }
        $titleIds = [];
        $entryIds = [];
        foreach ($rows as $row) {
            foreach ($rowKeys as $group => $rowKey) {
                $parts = explode(PlexNotSentFields::JOIN, Cast::toString($row->extra[$rowKey] ?? ''));
                if ($parts[0] !== '') {
                    $titleIds[] = (int) $parts[0];
                }
                if ($group === 'entry' && isset($parts[1])) {
                    $entryIds[] = (int) $parts[1];
                }
            }
        }
        $read = $this->texts->leftOutOf(array_values(array_unique($titleIds)), array_values(array_unique($entryIds)))->log($this->resultHandler, __METHOD__);
        $left = $read->isSuccess() ? $read->getValue() : null;
        foreach ($rows as $row) {
            foreach ($rowKeys as $group => $rowKey) {
                $parts = explode(PlexNotSentFields::JOIN, Cast::toString($row->extra[$rowKey] ?? ''));
                $fields = $left === null || $parts[0] === '' ? [] : match ($group) {
                    'title'  => $left['titles'][(int) $parts[0]] ?? [],
                    'volume' => $left['seasons'][(int) $parts[0]][(int) ($parts[1] ?? -1)] ?? [],
                    default  => $left['entries'][(int) ($parts[1] ?? 0)] ?? [],
                };
                $row->extra[$rowKey] = self::names($fields);
                $row->extra[$rowKey . PageResolvedFields::WHY] = self::why($fields);
            }
        }

        return $rows;
    }

    /** @param list<LeftOut> $fields */
    private static function names(array $fields): string
    {
        return implode(', ', array_map(static fn(LeftOut $one): string => $one->field, $fields));
    }

    /**
     * One sentence for each field, such as "Summary is not sent, because TheTVDB's text needs a key
     * of your own in the TheTVDB connection.".
     *
     * @param list<LeftOut> $fields
     */
    private static function why(array $fields): string
    {
        return implode("\n", array_map(static fn(LeftOut $one): string => $one->field . ' is not sent, because ' . $one->reason->because() . '.', $fields));
    }
}
