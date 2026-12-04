<?php

declare(strict_types=1);

namespace Tests\Unit\MediaProcessing\Metadata;

use App\MediaProcessing\Metadata\VersionTagPlacement;
use App\MediaProcessing\Metadata\VersionTagWrap;
use PHPUnit\Framework\TestCase;

/** Holds automatic placement and wrap parsing at naming-layout boundaries. */
final class VersionTagPlacementTest extends TestCase
{
    public function testPlacementRequiresACustomFormatsToken(): void
    {
        self::assertSame(VersionTagPlacement::BeforeQuality, VersionTagPlacement::fromLayout(''));
        self::assertSame(VersionTagPlacement::BeforeQuality, VersionTagPlacement::fromLayout('{Quality Full}'));
        self::assertSame(VersionTagPlacement::CustomFormats, VersionTagPlacement::fromLayout('Custom Formats'));
        self::assertSame(VersionTagPlacement::CustomFormats, VersionTagPlacement::fromLayout('{custom formats}'));
    }

    public function testWrapIgnoresTrailingSpacesAndUsesTheLastCharacterBeforeTheToken(): void
    {
        self::assertSame(VersionTagWrap::Parens, VersionTagWrap::fromLayout('{prefix(  custom formats)}'));
        self::assertSame(VersionTagWrap::Dotted, VersionTagWrap::fromLayout('{prefix.Custom Formats}'));
        self::assertSame(VersionTagWrap::Brackets, VersionTagWrap::fromLayout('{prefix[ Custom Formats]}'));
        self::assertSame(['[', ']'], VersionTagWrap::Automatic->sides());
    }

    public function testPlacementLabelsAndUiOrderIncludeEveryCase(): void
    {
        self::assertSame([
            VersionTagPlacement::Automatic,
            VersionTagPlacement::CustomFormats,
            VersionTagPlacement::BeforeQuality,
            VersionTagPlacement::AfterQuality,
            VersionTagPlacement::BeforeReleaseGroup,
            VersionTagPlacement::End,
        ], VersionTagPlacement::casesInUiOrder());
        self::assertSame(['Automatic', 'Custom Formats Slot', 'Before Quality', 'After Quality', 'Before Release Group', 'End of Filename'], array_map(static fn(VersionTagPlacement $placement): string => $placement->label(), VersionTagPlacement::casesInUiOrder()));
    }

    public function testWrapOrderAndWrappedTokensIncludeEveryCase(): void
    {
        self::assertSame([VersionTagWrap::Automatic, VersionTagWrap::Brackets, VersionTagWrap::Parens, VersionTagWrap::Dotted, VersionTagWrap::Space], VersionTagWrap::casesInUiOrder());
        self::assertSame(['[MBv1]', '[MBv1]', '(MBv1)', '.MBv1.', ' MBv1 '], array_map(static fn(VersionTagWrap $wrap): string => $wrap->wrapToken('MBv1'), VersionTagWrap::casesInUiOrder()));
    }
}
