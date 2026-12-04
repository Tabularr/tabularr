<?php

declare(strict_types=1);

namespace App\Web\PresetBrowser;

use App\Core\Database\MainConnection;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;
use App\Core\Utils\RowCast;
use App\Library\TitleTags\Models\TitleTagRule;
use App\Library\TitleTags\TagSets\TagSet;
use App\Library\TitleTags\TitleTagRuleService;
use App\Web\Query\MediaTableTitleTagRuleMatcher;

/**
 * How many of the person's titles each rule of a tag set would tag, as if the rule were on, with
 * some of them by name. Auto Tagging's own matcher decides it, and nothing is tagged or sent. The
 * total is the titles Auto Tagging judges, which leaves out a work folder's titles and keeps a title
 * with no live file, which the Media Table shows no row for. One drawing runs at a time,
 * {@see LibraryDrawTurn}.
 *
 * @phpstan-type TagSetYours array{total: int, rules: list<array{name: string, found: int, titles: list<string>}>, milliseconds: int}
 */
final readonly class LibraryTagSetPreview
{
    /** The titles each rule names, the first by name. */
    private const int TITLES = 5;

    private SqliteStatementRunner $runner;

    public function __construct(
        private MediaTableTitleTagRuleMatcher $matcher,
        MainConnection $main,
        SqliteRunnerFactory $runners,
        LoggerInterface $logger,
        private LibraryDrawTurn $turn,
    ) {
        $this->runner = $runners->createStatementRunner($main->getDb(), $logger, SqliteRetryPolicy::defaultWrite());
    }

    /**
     * @param string $drawId The page's ID of the drawing, which {@see LibraryDrawTurn::drop()} names to drop it.
     * @return Result<TagSetYours>
     */
    public function draw(TagSet $set, string $drawId = ''): Result
    {
        return $this->turn->hold(fn(): Result => $this->drawn($set, $drawId), $drawId);
    }

    /**
     * Each rule of the set reads the library, so the drawing asks before each one whether its page
     * dropped it, as {@see LibraryPresetPreview} asks before each of its steps.
     *
     * @return Result<TagSetYours>
     */
    private function drawn(TagSet $set, string $drawId): Result
    {
        $started = hrtime(true);
        $total = $this->matcher->judgedTitleCount();
        if ($total->isFailure()) {
            return $total;
        }
        $rules = [];
        foreach ($set->rules as $position => $rule) {
            if ($this->turn->isDropped($drawId)) {
                return LibraryDrawTurn::droppedAnswer();
            }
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
            $ids = $matched->getValue()->matchingTitleIds;
            $names = $this->names($ids);
            if ($names->isFailure()) {
                return $names;
            }
            $rules[] = ['name' => $rule->name, 'found' => count($ids), 'titles' => $names->getValue()];
        }

        return Result::successWithArray([
            'total'        => $total->getValue(),
            'rules'        => $rules,
            'milliseconds' => (int) ((hrtime(true) - $started) / 1_000_000),
        ], 'Counted a tag set over the library.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
    }

    /**
     * The first titles of the ids by name, chosen among them all. The ids go as one bound JSON text,
     * so their number meets no limit of bound values.
     *
     * @param list<int> $ids
     * @return Result<list<string>>
     */
    private function names(array $ids): Result
    {
        if ($ids === []) {
            return Result::successWithArray([], 'No titles to name.', LogLevel::Debug);
        }
        $rows = $this->runner->fetchAll(
            'SELECT title FROM media_titles WHERE id IN (SELECT value FROM json_each(:ids)) ORDER BY title COLLATE NOCASE LIMIT ' . self::TITLES,
            [':ids' => [Json::encodeValue($ids) ?? '[]', SQLITE3_TEXT]],
            'tag set library title names',
            LogCategory::forClass(self::class),
        );
        if ($rows->isFailure()) {
            return $rows;
        }

        return Result::successWithArray(array_map(static fn(array $row): string => RowCast::string($row['title'] ?? null), $rows->getValue()), 'Named the titles.', LogLevel::Debug);
    }
}
