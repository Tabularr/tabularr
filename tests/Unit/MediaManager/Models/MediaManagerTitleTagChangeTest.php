<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleFieldOption;
use App\MediaManager\Models\MediaManagerTitleTagChange;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleTagChangeTest extends TestCase
{
    public function testAnAddedTagNamesItsRules(): void
    {
        $change = new MediaManagerTitleTagChange(new MediaManagerTitleFieldOption('44', 'anime'), true, ['Anime titles']);

        self::assertSame(['id' => '44', 'label' => 'anime', 'change' => 'added', 'rules' => ['Anime titles']], $change->toArray());
    }

    public function testARemovedTagThatNoStoredRuleNamesHasNoRules(): void
    {
        $change = new MediaManagerTitleTagChange(new MediaManagerTitleFieldOption('33', 'x265'), false, []);

        self::assertSame(['id' => '33', 'label' => 'x265', 'change' => 'removed', 'rules' => []], $change->toArray());
    }
}
