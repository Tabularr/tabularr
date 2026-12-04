<?php

declare(strict_types=1);

namespace App\MediaProcessing\Metadata;

/**
 * Where a new version tag is inserted. An existing tag bumps in place.
 *
 * {@see self::Automatic} follows the pulled layout. It takes the Custom Formats Slot when
 * that token is present, and sits before quality otherwise.
 */
enum VersionTagPlacement: string
{
    case Automatic = 'automatic';
    case CustomFormats = 'custom_formats';
    case BeforeQuality = 'before_quality';
    case AfterQuality = 'after_quality';
    case BeforeReleaseGroup = 'before_release_group';
    case End = 'end';

    /**
     * @return list<self>
     */
    public static function casesInUiOrder(): array
    {
        return [
            self::Automatic,
            self::CustomFormats,
            self::BeforeQuality,
            self::AfterQuality,
            self::BeforeReleaseGroup,
            self::End,
        ];
    }

    /**
     * Placement implied by a naming-format string.
     */
    public static function fromLayout(string $layout): self
    {
        if ($layout !== '' && stripos($layout, 'Custom Formats') !== false) {
            return self::CustomFormats;
        }

        return self::BeforeQuality;
    }

    public function label(): string
    {
        return match ($this) {
            self::Automatic => 'Automatic',
            self::CustomFormats => 'Custom Formats Slot',
            self::BeforeQuality => 'Before Quality',
            self::AfterQuality => 'After Quality',
            self::BeforeReleaseGroup => 'Before Release Group',
            self::End => 'End of Filename',
        };
    }
}
