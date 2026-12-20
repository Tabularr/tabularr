<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials;

use App\Core\Utils\NameMark;
use App\Web\Services\SubtitleManager\SubtitleAction;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/** The table of step 2 for Extract, Embed into the Video, and Move to Trash. */
#[CoversNothing]
final class SubtitleStepFilesViewTest extends TestCase
{
    /** A note draws the option it names as a name, and a file's own name in it as plain text. */
    public function testANoteDrawsTheOptionItNamesAsAName(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 5) . '/src/Web/Views');
        $html = $renderer->render('partials/_subtitle-step-files.php', [
            'stepAction' => SubtitleAction::Embed,
            'cspNonce' => null,
            'panel' => [
                'action' => 'embed', 'heading' => 'Embed into the Video', 'description' => 'Each file becomes a subtitle track of its video.', 'options' => null,
                'groups' => [[
                    'videoName' => 'S01E01', 'title' => 'Part 1',
                    'lines' => [['external' => true, 'name' => 'Part 1.en.srt', 'number' => '', 'about' => '', 'result' => 'English, SRT', 'resultIsFile' => false, 'resultNote' => '', 'warn' => false]],
                    'notes' => [
                        ['text' => 'Removes its 2 embedded subtitle tracks' . NameMark::fromStars('. Turn on *Keep Existing Subtitle Tracks* to keep them.'), 'warn' => true],
                        ['text' => 'Extract fails for this video: *One* <b>& Two.mkv could not be read.', 'warn' => true],
                    ],
                ]],
            ],
        ]);

        self::assertStringContainsString('Removes its 2 embedded subtitle tracks. Turn on <span class="option-name">Keep Existing Subtitle Tracks</span> to keep them.', $html);
        self::assertStringContainsString('Extract fails for this video: *One* &lt;b&gt;&amp; Two.mkv could not be read.', $html);
    }
}
