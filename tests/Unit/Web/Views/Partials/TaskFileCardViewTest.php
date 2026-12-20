<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\NameMark;
use App\Web\Presenters\TaskFileCard;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** Guards the card of a run's result for one file, which the Tasks page opens from a file's chip. */
final class TaskFileCardViewTest extends TestCase
{
    /** A name the run's sentence marks is drawn as a name, and the rest of the sentence is escaped. */
    public function testANameTheReasonMarksIsDrawnAsAName(): void
    {
        $card = new TaskFileCard('Edit Tracks', 'fa-solid fa-sliders', 'skipped', '2026-12-19 10:00:00', 'ended', 'Skipped', NameMark::fromStars('No <audio> track matches *Tracks to Keep*, so the file is skipped.'), '', '', []);

        $html = (new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views'))->render('partials/task-file-card.php', ['card' => $card]);

        self::assertStringContainsString('<p class="task-outcome__reason">No &lt;audio&gt; track matches <span class="option-name">Tracks to Keep</span>, so the file is skipped.</p>', $html);
    }
}
