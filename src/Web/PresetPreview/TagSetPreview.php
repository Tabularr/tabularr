<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TitleTagRuleService;
use App\Web\Query\MediaTableTitleTagRuleMatcher;

/**
 * Which titles of the invented library each rule of a tag set tags, as Auto Tagging decides it
 * over a real library: the same matcher, the same file match, and the same compiled filter.
 *
 * It reads the library and writes nothing, so nothing is tagged. A library has no work folder, so
 * no title is left alone for being in one.
 *
 * @phpstan-type TagSetDrawing array{titles: array<int, array{name: string, kind: string}>, rules: list<array{matching: list<int>, unknown: list<int>}>}
 */
final readonly class TagSetPreview
{
    /** {@see PresetPreviewFactory::tagSets()} wires it over a library. */
    public function __construct(
        private MediaTableTitleTagRuleMatcher $matcher,
        private SqliteStatementRunner $runner,
    ) {}

    /**
     * Every title of the library by id, and the titles each rule tags, in the set's order.
     *
     * @return Result<TagSetDrawing>
     */
    public function draw(TagSet $set): Result
    {
        $titles = $this->titles();
        if ($titles->isFailure()) {
            return $titles;
        }
        $rules = [];
        foreach ($set->rules as $position => $rule) {
            $matched = $this->matcher->match(new TitleTagRule(
                id: $position + 1,
                name: $rule->name,
                enabled: true,
                assignmentMode: $rule->assignmentMode,
                fileMatchMode: $rule->fileMatchMode,
                conditions: TitleTagRuleService::normalizeConditions($rule->conditions),
                tagIds: [],
                lastRunStatus: null,
                lastRunMessage: null,
                lastMatchCount: 0,
                lastUnknownCount: 0,
                lastAddedCount: 0,
                lastRemovedCount: 0,
                lastReconciledAt: null,
                createdAt: '',
                updatedAt: '',
                fileExtensions: $rule->fileExtensions,
            ));
            if ($matched->isFailure()) {
                return $matched;
            }
            $matching = $matched->getValue()->matchingTitleIds;
            $unknown = $matched->getValue()->unknownTitleIds;
            sort($matching);
            sort($unknown);
            $rules[] = ['matching' => $matching, 'unknown' => $unknown];
        }

        return Result::successWithArray(['titles' => $titles->getValue(), 'rules' => $rules], 'Tag set preview drawn.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return Result<array<int, array{name: string, kind: string}>> */
    private function titles(): Result
    {
        $rows = $this->runner->fetchAll(
            'SELECT id, title, artist, kind FROM media_titles ORDER BY title COLLATE NOCASE, id',
            [],
            'tag set preview titles',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }
        $titles = [];
        foreach ($rows->getValue() as $row) {
            $artist = RowCast::string($row['artist'] ?? null);
            $titles[RowCast::int($row['id'] ?? null)] = [
                'name' => RowCast::string($row['title'] ?? null) . ($artist === '' ? '' : ' by ' . $artist),
                'kind' => RowCast::string($row['kind'] ?? null),
            ];
        }

        return Result::successWithArray($titles, 'Read the preview titles.', LogLevel::Debug);
    }
}
