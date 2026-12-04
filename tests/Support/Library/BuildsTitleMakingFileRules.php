<?php

declare(strict_types=1);

namespace Tests\Support\Library;

use App\Core\Models\Result;
use App\Library\Extensions\AudioVideoExtensions;
use App\Library\Identity\TitleMakingFileRule;
use App\Library\Identity\UntitledFileAdopter;
use App\Library\Paths\MediaTypeClassifier;
use App\Web\PresetPreview\ShippedExtensionGroups;

/**
 * Builds the collaborators that decide whether a file makes a title, for a test that wires the
 * scan by hand.
 */
trait BuildsTitleMakingFileRules
{
    /**
     * The rule over the shipped extension groups, reading kinds from `$classifier`. With no
     * classifier every path has no kind, so every file makes a title.
     */
    private static function titleMakingFileRule(?MediaTypeClassifier $classifier = null): TitleMakingFileRule
    {
        return new TitleMakingFileRule(
            new AudioVideoExtensions(new ShippedExtensionGroups()),
            $classifier ?? self::createStub(MediaTypeClassifier::class),
        );
    }

    /** An adopter that finds no file waiting, for a test whose repositories are doubles. */
    private static function idleUntitledFileAdopter(): UntitledFileAdopter
    {
        $adopter = self::createStub(UntitledFileAdopter::class);
        $adopter->method('adopt')->willReturn(Result::successWithArray([]));

        return $adopter;
    }
}
