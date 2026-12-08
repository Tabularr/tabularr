<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The list of a support export's files in the Support section of Settings, Logs, which fetches
 * itself again when an export finishes.
 */
final class SupportExportFilesViewTest extends TestCase
{
    /**
     * Reported on 2026-12-06: the list sits inside the Logs settings form, whose `hx-target` is the
     * Save status in the page header, so a refresh that inherited it put the list in the header in
     * place of that status. The list names itself as its target.
     */
    public function testTheListSwapsItselfAndNotTheTargetOfTheFormAroundIt(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/logs/support-export-files.php', [
            'supportKind' => 'logs',
            'supportFiles' => [['name' => 'support-logs_v0.1.0_20261206_021853.log.gz', 'button' => 'Download Logs', 'size_bytes' => 334590]],
        ]);

        self::assertMatchesRegularExpression('~<div id="support-logs-files"[^>]*\shx-target="this"[^>]*\shx-swap="outerHTML"~', $html);
        self::assertStringNotContainsString(' hidden', $html);
    }

    /**
     * The list stands between the groups of its row, which a gap spaces apart, so an empty list is
     * hidden and adds no second gap under the status callout.
     */
    public function testAnEmptyListIsHiddenAndStillFetchesItselfAgain(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/settings/logs/support-export-files.php', [
            'supportKind' => 'database',
            'supportFiles' => [],
        ]);

        self::assertMatchesRegularExpression('~<div id="support-database-files" class="settings-item-row" data-live-morph hidden\s+hx-get="/partials/settings/support-exports/database" hx-trigger="refresh"~', $html);
    }
}
