<?php

declare(strict_types=1);

namespace Tests\Unit\Library\Rename;

use App\Library\Rename\BulkRenameMode;
use PHPUnit\Framework\TestCase;

/** The dialog and worker share one mapping of rename modes. */
final class BulkRenameModeTest extends TestCase
{
    public function testValuesLabelsAndPlanModes(): void
    {
        self::assertSame([
            ['current_name', 'Rules', 'rules'],
            ['name_list', 'List', 'explicit'],
            ['template', 'Template', 'template'],
            ['edit', 'Edit', 'edit'],
        ], array_map(static fn(BulkRenameMode $mode): array => [$mode->value, $mode->label(), $mode->planMode()], BulkRenameMode::cases()));
    }
}
