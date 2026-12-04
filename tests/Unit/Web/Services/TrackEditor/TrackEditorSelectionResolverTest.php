<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Services\TrackEditor;

use App\Web\Services\TrackEditor\TrackEditorSelectionResolver;
use PHPUnit\Framework\TestCase;

final class TrackEditorSelectionResolverTest extends TestCase
{
    public function testExtractIdsCastsFiltersNonPositiveAndReindexes(): void
    {
        self::assertSame([3, 5], (new TrackEditorSelectionResolver())->extractIds(['3', 0, -2, '5', 'nan']));
    }

    public function testExtractIdsWrapsScalarInput(): void
    {
        self::assertSame([7], (new TrackEditorSelectionResolver())->extractIds('7'));
    }
}
