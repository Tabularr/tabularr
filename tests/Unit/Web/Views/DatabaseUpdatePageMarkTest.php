<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Core\Database\Migration\MigrationStatus;
use App\Web\Presenters\Spinner;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The database update page leads its title with the logo mark, and its shell brings the mark's
 * stylesheet, because the page renders before the app can serve itself.
 */
final class DatabaseUpdatePageMarkTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    #[Test]
    public function theMarkLeadsTheTitle(): void
    {
        $html = $this->page(MigrationStatus::Running);

        self::assertMatchesRegularExpression(
            '~<div class="gate-busy">\s*' . preg_quote(Spinner::html(large: true), '~') . '\s*<h1 class="gate-title">Updating the Database</h1>\s*</div>~',
            $html,
        );
    }

    #[Test]
    public function aPageThatDoesNotWaitDrawsNoMark(): void
    {
        foreach ([MigrationStatus::Failed, MigrationStatus::TooOld, MigrationStatus::TooNew] as $status) {
            self::assertStringNotContainsString('spinner', $this->page($status), $status->value);
        }
    }

    /** A newer release's database waits for one of two things a person does, each named for what changes. */
    /** The failed page names the step by the number the progress line showed for it, then its name. */
    #[Test]
    public function aFailedStepIsNamedByItsNumberAndItsName(): void
    {
        $html = (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('pages/migration.php', [
            'status' => MigrationStatus::Failed->value, 'stepLine' => 'Step 3 of 10', 'stepLabel' => 'Recording when a library scan first indexed a file of each library path', 'cspNonce' => 'x',
        ]);

        self::assertStringContainsString('<dt>Failed while</dt>', $html);
        self::assertStringContainsString('<dd>Step 3 of 10: Recording when a library scan first indexed a file of each library path</dd>', $html);
    }

    #[Test]
    public function aNewerReleasesDatabaseWaitsForTheDatabaseOrAnUpdate(): void
    {
        self::assertStringContainsString(
            'Tabularr waits here until the database is replaced or Tabularr is updated.',
            (string) preg_replace('/\s+/', ' ', $this->page(MigrationStatus::TooNew)),
        );
    }

    #[Test]
    public function theShellLoadsTheMarksStylesheetAndNoIconFont(): void
    {
        $documentRoot = $_SERVER['DOCUMENT_ROOT'] ?? null;
        $_SERVER['DOCUMENT_ROOT'] = self::ROOT . '/web';
        try {
            $shell = $this->shell();
        } finally {
            if ($documentRoot === null) {
                unset($_SERVER['DOCUMENT_ROOT']);
            } else {
                $_SERVER['DOCUMENT_ROOT'] = $documentRoot;
            }
        }

        preg_match_all('~/assets/css/app/([\w-]+)\.css~', $shell, $sheets);
        self::assertSame(['fonts', 'tokens', 'base', 'progress', 'spinner', 'card', 'buttons', 'gate'], $sheets[1]);
        self::assertStringNotContainsString('fontawesome', $shell);
    }

    #[Test]
    public function theMarkStandsStillWithReducedMotionAndTheRingIsGone(): void
    {
        $spinner = (string) file_get_contents(self::ROOT . '/web/assets/css/app/spinner.css');
        self::assertMatchesRegularExpression('/@media \(prefers-reduced-motion: reduce\) \{\s+\.spinner__cell \{\s+animation: none;/', $spinner);

        $gate = (string) file_get_contents(self::ROOT . '/web/assets/css/app/gate.css');
        self::assertStringNotContainsString('@keyframes', $gate);
        self::assertStringNotContainsString('gate-spin', $gate);
    }

    private function shell(): string
    {
        return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('layout-gate.php', ['pageTitle' => 'Updating the database', 'contentHtml' => '', 'refreshSeconds' => 0, 'cspNonce' => 'x']);
    }

    private function page(MigrationStatus $status): string
    {
        return (new CheckedViewRenderer(self::ROOT . '/src/Web/Views'))->render('pages/migration.php', ['status' => $status->value, 'stepLine' => 'Step 2 of 4', 'cspNonce' => 'x']);
    }
}
