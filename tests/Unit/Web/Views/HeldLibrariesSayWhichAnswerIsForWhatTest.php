<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\Library;
use App\Config\Model\LibraryPath;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldRemoval;
use App\Web\Presenters\HeldLibrariesPanel;
use App\Web\Presenters\HelpIcon;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * A person who meets libraries on hold has to know which of the two buttons fits their case, so
 * every place that offers them says it: Remove Held Libraries when the libraries were taken out of
 * config.json on purpose, and Keep Held Libraries when config.json is wrong, as after a restore,
 * because config.json then takes every library of Tabularr's database in place of its own, which is
 * more than the libraries on hold when both stores name a library.
 */
final class HeldLibrariesSayWhichAnswerIsForWhatTest extends TestCase
{
    private const string REMOVE_WHEN = 'Remove Held Libraries when the libraries were taken out of config.json on purpose';

    private const string KEEP_WHEN = "Keep Held Libraries when config.json is wrong, as it can be after a restore, and config.json then takes the libraries in Tabularr's database in place of its own";

    public function testEachAnswerSaysWhenItIsTheRightOne(): void
    {
        self::assertStringContainsString(self::REMOVE_WHEN, HeldAnswer::Remove->when());
        self::assertStringContainsString(self::KEEP_WHEN, HeldAnswer::Keep->when());
        self::assertSame('Press ' . self::REMOVE_WHEN . ', or press ' . self::KEEP_WHEN . '.', HeldAnswer::choice());
    }

    /** Each button says on hover what it does, and the help beside the two says the case each is for. */
    public function testEachButtonSaysWhatItDoesAndTheHelpBesideThemSaysTheCases(): void
    {
        $html = $this->views()->render('partials/held-libraries-answers.php', [
            'heldRemoval' => $this->removal(),
            'heldUrl'     => '/settings/status/held',
            'heldTarget'  => '#health',
        ]);

        self::assertStringContainsString('data-tooltip="' . htmlspecialchars(HeldAnswer::Keep->does(), ENT_QUOTES) . '"', $html);
        self::assertStringContainsString('data-tooltip="' . htmlspecialchars(HeldAnswer::Remove->does(), ENT_QUOTES) . '"', $html);
        foreach (HeldAnswer::cases() as $answer) {
            self::assertLessThanOrEqual(HelpIcon::MAX_HOVER_LENGTH, mb_strlen($answer->does()), $answer->label() . ' fits a hover.');
        }
        self::assertStringContainsString('data-help-title="Which Button to Press"', $html);
        self::assertStringContainsString('<span class="help-popover-line">Press ' . self::REMOVE_WHEN . '.</span>', $html);
        self::assertStringContainsString('<span class="help-popover-line">' . htmlspecialchars('Press ' . self::KEEP_WHEN . '.', ENT_QUOTES) . '</span>', $html);
    }

    public function testRestoreCompleteSaysWhichAnswerIsForWhat(): void
    {
        $html = $this->views()->render('partials/restore-report-held.php', ['heldPanel' => new HeldLibrariesPanel($this->removal())]);

        self::assertStringContainsString(
            'Press <span class="option-name">Remove Held Libraries</span> when the libraries were taken out of config.json on purpose,'
            . ' or press <span class="option-name">Keep Held Libraries</span> when config.json is wrong,',
            $html,
            'Restore Complete shows the sentence beside the two buttons, so it marks their names as a short text does.',
        );
    }

    private function removal(): HeldRemoval
    {
        $library = static fn(string $id, string $name): Library => new Library($id, $name, '', [new LibraryPath('/media/' . $id, 'movie', 1, null, false)]);

        return new HeldRemoval([$library('films', 'Films')], [$library('kids', 'Kids')], 1200, ['mtime' => 1, 'hash' => 'x']);
    }

    private function views(): ViewRenderer
    {
        return new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
    }
}
