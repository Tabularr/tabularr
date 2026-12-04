<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Core\Utils\LanguageUtils;
use App\Tasks\TrackEdit\Issues\TrackMetadataIssueEvaluator;
use App\Tasks\TrackEdit\Issues\TrackSelectionGroups;
use App\Tasks\TrackEdit\TrackLanguageNormalizer;
use App\Tasks\TrackEdit\TrackRoleDetector;

/** Constructs the real metadata evaluator for delivery fixtures. */
final class TrackIssueTestFactory
{
    public static function checks(): \App\Web\Services\TrackEditor\TrackIssueEvaluationService
    {
        return new class (self::evaluator()) extends \App\Web\Services\TrackEditor\TrackIssueEvaluationService {
            public function __construct(private readonly TrackMetadataIssueEvaluator $evaluator) {}
            public function evaluate(\App\Tasks\TrackEdit\Issues\TrackOutputProjection $projection): \App\Web\Services\TrackEditor\TrackIssueReport
            {
                return new \App\Web\Services\TrackEditor\TrackIssueReport($this->evaluator->evaluate($projection));
            }
        };
    }

    public static function evaluator(): TrackMetadataIssueEvaluator
    {
        $languages = new TrackLanguageNormalizer(new LanguageUtils());
        $roles = new TrackRoleDetector();
        return new TrackMetadataIssueEvaluator(new TrackSelectionGroups($languages, $roles), $roles, $languages, new LanguageUtils());
    }
}
