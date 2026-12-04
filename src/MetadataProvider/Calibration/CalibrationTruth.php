<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

/**
 * One title's row of a calibration's answer key: its state, the provider id it grades against,
 * and the ids each source named.
 *
 * `$named` maps a source, `folder` included, to the ids it holds in each scheme. `$providerId`
 * is '' when no source names one the provider holds, and `$movedTo` is '' unless the provider
 * answers the id as another. `$title` and `$year` are what the provider calls the title, '' and
 * null until it answers.
 */
final readonly class CalibrationTruth
{
    /** @param array<string, array<string, string>> $named */
    public function __construct(
        public CalibrationTruthState $state,
        public string $providerId,
        public string $movedTo,
        public array $named,
        public string $title = '',
        public ?int $year = null,
    ) {}
}
