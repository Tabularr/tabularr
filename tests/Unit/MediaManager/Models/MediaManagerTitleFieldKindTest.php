<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleFieldKind;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleFieldKindTest extends TestCase
{
    public function testOnlyAToggleAndAChoiceAreWritable(): void
    {
        $writable = array_values(array_filter(
            MediaManagerTitleFieldKind::cases(),
            static fn(MediaManagerTitleFieldKind $kind): bool => $kind->isWritable(),
        ));

        self::assertSame([MediaManagerTitleFieldKind::Toggle, MediaManagerTitleFieldKind::Choice], $writable);
    }
}
