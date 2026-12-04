<?php

declare(strict_types=1);

namespace App\MetadataProvider\Calibration;

/**
 * What a calibration's answer key knows of one title's provider id.
 *
 * | State | Meaning | How a pick is graded |
 * |---|---|---|
 * | Clear | The sources agree, and the provider holds the id | Right or wrong against the id |
 * | No provider id | No source names an id the provider holds | Finding nothing is right |
 * | Gone | The provider holds nothing under the id the sources name | Any accepted pick may be right |
 * | Moved | The provider answers the id as another | The other id may be right |
 * | Disagree | Two sources name different ids in one scheme | Set aside and listed |
 * | Unknown | The provider could not be asked | Not graded |
 */
enum CalibrationTruthState: string
{
    case Clear = 'clear';
    case NoProviderId = 'no_provider_id';
    case Gone = 'gone';
    case Moved = 'moved';
    case Disagree = 'disagree';
    case Unknown = 'unknown';

    public function label(): string
    {
        return match ($this) {
            self::Clear        => 'Clear',
            self::NoProviderId => 'No provider ID',
            self::Gone         => 'Gone from the provider',
            self::Moved        => 'Moved on the provider',
            self::Disagree     => 'Sources disagree',
            self::Unknown      => 'Unknown',
        };
    }
}
