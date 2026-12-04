<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Config;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\LanguageUtils;
use App\Web\Services\IconAvailability;
use App\Web\Services\StyleEvaluator;

/**
 * Builds a {@see MediaRowPresenter} bound to a single render's context.
 *
 * It is injected as a ViewRenderer global, in
 * {@see \App\Web\Services\WebRuntimeBootstrapper}, so the media-table, single-row and
 * tree partials can construct a presenter carrying the extension-to-icon map, the
 * request's date formatter and the active style evaluator without reaching into the
 * container.
 */
final class MediaRowPresenterFactory
{
    public function __construct(
        private readonly LanguageUtils $langUtils,
        private readonly ByteFormatter $byteFormatter,
        private readonly PathDisplay $pathDisplay,
        private readonly Config $config,
        private readonly IconAvailability $iconAvailability,
    ) {}

    /**
     * @param array<string, string> $fileIconMap One icon spec per extension.
     * @param string                $searchQuery The table's top search, whose matches the
     *                                           filename cell marks.
     */
    public function create(
        array $fileIconMap,
        ?DateFormatter $dateFormatter,
        ?StyleEvaluator $styleEvaluator,
        string $searchQuery = '',
    ): MediaRowPresenter {
        $searchMatches = SearchMatchHighlighter::fromQuery($searchQuery);

        return new MediaRowPresenter(
            $fileIconMap,
            $dateFormatter,
            $styleEvaluator,
            $this->langUtils,
            $this->byteFormatter,
            $this->pathDisplay,
            $this->config->settingBool('ui.table_styled_dividers'),
            $this->iconAvailability,
            $searchMatches->isEmpty() ? null : $searchMatches,
        );
    }
}
