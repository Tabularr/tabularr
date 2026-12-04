<?php

declare(strict_types=1);

namespace App\Web\PresetPreview;

use App\Config\SettingsRegistry;
use App\Core\Database\SqliteRetryPolicy;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Database\SqliteStatementRunner;
use App\Core\Logging\LoggerInterface;
use App\Core\Models\Result;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\MediaTable\Presets\UiPreset;
use App\MediaTable\Presets\UiPresetRepository;
use App\Web\Models\MediaQueryState;
use App\Web\Presenters\MediaRowPresenter;
use App\Web\Query\CalculatedRollupMaterializer;
use App\Web\Query\FilterConditionBuilder;
use App\Web\Query\MediaTableQueryBuilder;
use App\Web\Query\MediaTableTitleTagRuleMatcher;
use App\Web\Repositories\MediaManagerLookupRepository;
use App\Web\Repositories\MediaRowEnrichmentRepository;
use App\Web\Services\MediaFilterRuleResolver;
use App\Web\Services\MediaRowColumnResolver;
use App\Web\Services\StyleEvaluator;

/**
 * Wires a preview by hand from the table's own classes, because a preview has no container, no
 * settings, and no connections. A setting takes its shipped default, and every service counts as
 * connected.
 */
final readonly class PresetPreviewFactory
{
    public static function create(PreviewLibrary $library, LoggerInterface $logger): PresetPreview
    {
        $runners       = new SqliteRunnerFactory();
        $lookups       = new MediaManagerLookupRepository($library, $logger, $runners);
        $enrichment    = new MediaRowEnrichmentRepository($library, $logger, $runners);
        $resultHandler = new ResultHandler($logger);

        return new PresetPreview(
            $runners->createStatementRunner($library->getDb(), $logger, SqliteRetryPolicy::defaultWrite()),
            $enrichment,
            new MediaRowColumnResolver(new SystemMonotonicClock(), $logger, $resultHandler, $enrichment, $lookups, new FilterConditionBuilder()),
            new MediaFilterRuleResolver($lookups, $logger, new ShippedExtensionGroups(), new EverySourceVisible()),
            $resultHandler,
            new self(),
        );
    }

    /** What draws a tag set over the library: the app's own rule matcher, which knows no work folder there. */
    public static function tagSets(PreviewLibrary $library, LoggerInterface $logger): TagSetPreview
    {
        $runners = new SqliteRunnerFactory();

        return new TagSetPreview(
            new MediaTableTitleTagRuleMatcher(
                $library,
                $logger,
                $runners,
                new MediaTableQueryBuilder(new FilterConditionBuilder()),
                new MediaFilterRuleResolver(new MediaManagerLookupRepository($library, $logger, $runners), $logger, new ShippedExtensionGroups(), new EverySourceVisible()),
                null,
            ),
            $runners->createStatementRunner($library->getDb(), $logger, SqliteRetryPolicy::defaultWrite()),
        );
    }

    /**
     * A preview over a person's own library, with the table's own services of this install and
     * the rollups of titles and volumes and the filter sets its Media page keeps, which
     * `$filterSets` runs a read over.
     *
     * @param (\Closure(MediaQueryState, array<string>, \Closure(MediaQueryState): Result<array<int, array<string, mixed>>>): Result<array<int, array<string, mixed>>>)|null $filterSets
     */
    public static function overLibrary(
        SqliteStatementRunner $runner,
        MediaRowEnrichmentRepository $enrichment,
        MediaRowColumnResolver $columnResolver,
        MediaFilterRuleResolver $ruleResolver,
        ResultHandler $resultHandler,
        ?CalculatedRollupMaterializer $rollups = null,
        ?\Closure $filterSets = null,
    ): PresetPreview {
        return new PresetPreview($runner, $enrichment, $columnResolver, $ruleResolver, $resultHandler, new self(), $rollups, $filterSets);
    }

    /**
     * The evaluator of one style preset's config.
     *
     * @param array<int|string, mixed> $style
     */
    public function evaluator(array $style): StyleEvaluator
    {
        return new StyleEvaluator(
            [new UiPreset(1, 'style', 'Preview', false, false, UiPresetRepository::sanitizedConfig('style', $style), '', '')],
            new EverySourceVisible(),
            extensionGroups: (new ShippedExtensionGroups())->getMergedGroups(),
        );
    }

    /** The table's cell presenter, with a style applied when one is given. */
    public function presenter(?StyleEvaluator $evaluator): MediaRowPresenter
    {
        return new MediaRowPresenter(
            SettingsRegistry::FILE_ICON_DEFAULT_MAP,
            new DateFormatter(SettingsRegistry::defaultFor('general.date_format')),
            $evaluator,
            new LanguageUtils(),
            new ByteFormatter(),
            styledDividers: SettingsRegistry::defaultBool('ui.table_styled_dividers'),
        );
    }
}
