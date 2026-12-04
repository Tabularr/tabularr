<?php

declare(strict_types=1);

namespace Tests\Unit\MediaManager\Models;

use App\MediaManager\Models\MediaManagerTitleField;
use App\MediaManager\Models\MediaManagerTitleFieldKind;
use App\MediaManager\Models\MediaManagerTitleForm;
use PHPUnit\Framework\TestCase;

final class MediaManagerTitleFormTest extends TestCase
{
    public function testFieldFindsARowByKeyAndAnswersNullForAMissingOne(): void
    {
        $monitored = new MediaManagerTitleField('monitored', 'Monitored', 'D.', MediaManagerTitleFieldKind::Toggle, true);
        $path = new MediaManagerTitleField('path', 'Path', 'D.', MediaManagerTitleFieldKind::Path, '/tv/Show');
        $form = new MediaManagerTitleForm('Sonarr Main', [$monitored, $path]);

        self::assertSame($path, $form->field('path'));
        self::assertSame($monitored, $form->field('monitored'));
        self::assertNull($form->field('language'));
        self::assertSame('Sonarr Main', $form->connectionName);
    }
}
