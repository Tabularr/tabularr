<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Lifecycle\InstallShape;
use App\MediaServer\WatchHistory\WatchAccount;
use App\MediaServer\WatchHistory\WatchAccountKind;
use App\MediaServer\WatchHistory\WatchAccounts;
use App\Web\Help\HelpTip;
use App\Web\Help\HelpTopics;
use App\Web\Presenters\HelpTipCallout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * An information callout that explains how something works is a tip, so it draws the X that hides
 * it and comes back with Show Hidden Tips Again, while a callout that says how something stands
 * now, or warns before an action, draws none.
 *
 * Each case names a view, the variables it needs, a sentence of its callout, and the tip, or none.
 */
final class ExplainingCalloutsAreTipsTest extends TestCase
{
    /** @return iterable<string, array{string, array<string, mixed>, string, string}> */
    public static function callouts(): iterable
    {
        $settingsRow = [
            'val' => static fn(string $key): ?string => null,
            'def' => static fn(string $key): string => '',
            'bound' => static fn(string $key, string $bound, string $fallback = ''): int|string => $fallback,
            'sectionHead' => static fn(string $key, string $extra = ''): string => '',
        ];
        yield 'the Desktop install\'s note above the schedule lists' => [
            'partials/settings/schedules/desktop-note.php',
            ['installShape' => InstallShape::Desktop],
            'Schedules run only while you are signed in to Windows',
            'schedules.desktop-signed-in',
        ];
        yield 'the trash folder\'s note on Settings > Trash' => [
            'partials/settings/trash/section-trash-settings.php',
            $settingsRow,
            'moving a file to the trash is usually instant',
            'trash.folder-drive',
        ];
        yield 'the note on where the tools come from on a platform without private copies' => [
            'partials/settings-managed-tools.php',
            ['supported' => false, 'rows' => [], 'instruction' => null],
            'external tools come from the system or the container image',
            'tools.platform-copies',
        ];
        yield 'the Export Library List dialog\'s note on where the files go' => [
            'partials/settings/backups/library-list-export-modal.php',
            ['csrfToken' => 't', 'libraryListDir' => '/data/exports', 'libraryListToday' => '2026-12-03', 'libraryListEarliest' => '2026-01-01'],
            'The run shows in the task monitor',
            'backups.library-list-files',
        ];
        yield 'the Save Watch History dialog\'s note on other people\'s access' => [
            'partials/settings/backups/watch-history-accounts.php',
            ['every' => false, 'service' => 'Plex', 'problem' => '', 'accounts' => new WatchAccounts([new WatchAccount('7', 'Guest', WatchAccountKind::Friend, 'x')])],
            'access is asked of Plex for this run and forgotten',
            'backups.watch-history-access',
        ];
        yield 'the support download\'s warning on what the file holds' => [
            'partials/settings/logs/support-download-modal.php',
            ['csrfToken' => 't', 'files' => [], 'currentPasswordNeeded' => false],
            'so send it only to someone you trust with them',
            '',
        ];
    }

    /** @param array<string, mixed> $variables */
    #[DataProvider('callouts')]
    public function testACalloutThatExplainsIsATipAndOneThatReportsIsNot(string $view, array $variables, string $sentence, string $tip): void
    {
        $shown = $this->render($view, $variables);
        self::assertStringContainsString($sentence, self::text($shown));

        if ($tip === '') {
            self::assertStringNotContainsString('data-action="tip.hide"', $shown, 'A callout that reports or warns draws no X.');

            return;
        }
        $case = HelpTip::tryFrom($tip);
        self::assertNotNull($case, 'The callout is the tip ' . $tip . '.');
        self::assertStringContainsString('data-action="tip.hide"', $shown);
        self::assertStringContainsString($case->noticeKey(), $shown);

        $hidden = $this->render($view, $variables + ['helpTipCallout' => new HelpTipCallout(static fn(): array => [$case->value => $case->version()], HelpTopics::none())]);
        self::assertStringNotContainsString($sentence, self::text($hidden), 'A hidden tip is left out.');
    }

    /** The visible words with every space, a no-break one included, as one space. */
    private static function text(string $html): string
    {
        return (string) preg_replace('/[\s\x{a0}]+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5));
    }

    /** @param array<string, mixed> $variables */
    private function render(string $view, array $variables): string
    {
        return (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render($view, $variables);
    }
}
