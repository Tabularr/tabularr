<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager;

use App\Core\Models\Result;
use App\MediaManager\MediaManagerTitleEditor;
use App\MediaManager\MediaManagerTitleEditors;
use App\MediaManager\Models\MediaManagerTitleForm;
use App\MediaManager\Models\MediaManagerTitlePatch;
use App\MediaManager\Models\MediaManagerTitleRef;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleEditorsTest extends TestCase
{
    public function testATypeWithAnEditorAnswersItAndOneWithoutAnswersNull(): void
    {
        $editor = new class implements MediaManagerTitleEditor {
            public function types(): array
            {
                return ['sonarr', 'radarr'];
            }

            public function form(MediaManagerTitleRef $ref): Result
            {
                return Result::successWithObject(new MediaManagerTitleForm('Fake', []));
            }

            public function save(MediaManagerTitleRef $ref, MediaManagerTitlePatch $patch): Result
            {
                return Result::invalidArgumentFailure('Not used.');
            }
        };
        $editors = new MediaManagerTitleEditors(['sonarr' => $editor, 'radarr' => $editor]);

        self::assertSame($editor, $editors->forType('Sonarr'));
        self::assertNull($editors->forType('lidarr'));
        self::assertSame([$editor], $editors->services());
    }
}
