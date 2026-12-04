<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\MediaManager\Models\MediaManagerQualityChoice;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

final class ReleaseInfoDialogViewTest extends TestCase
{
    public function testFormPostsReleaseFieldsAndHidesTheRenameCheckbox(): void
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');

        $html = $renderer->render('partials/ctx-dialog-release-info.php', [
            'fileIds' => [7],
            'heading' => 'Show.WEBDL-LAZY.mkv',
            'fields' => [
                'source' => ['mixed' => false, 'value' => 'webdl'],
                'release_group' => ['mixed' => true, 'value' => null],
                'proper' => ['mixed' => false, 'value' => true],
            ],
            'errorMessage' => '',
            'csrfToken' => 'test-token',
        ]);

        self::assertStringContainsString('id="release-info-form"', $html);
        self::assertStringContainsString('hx-post="/partials/ctx-dialog/release-info"', $html);
        self::assertStringContainsString('name="file_ids[]" value="7"', $html);
        self::assertStringContainsString('name="source"', $html);
        self::assertStringContainsString('value="webdl"', $html);
        self::assertStringContainsString('placeholder="Mixed"', $html);
        self::assertStringContainsString('data-release-field="release_group"', $html);
        self::assertStringContainsString('name="proper"', $html);
        self::assertStringContainsString('>Blank clears a value. Mixed values stay unchanged until you edit them.</p>', $html);
        self::assertStringContainsString('>These fields are saved only in Tabularr.</p>', $html);
        self::assertStringContainsString('aria-describedby="er-field-edition-help"', $html);
        self::assertStringContainsString('id="er-field-edition-help">Edition updates Radarr only. Sonarr edits are saved only in Tabularr.</div>', $html);
        self::assertStringNotContainsString('help-icon', $html);
        self::assertStringNotContainsString('Rename file', $html);
        self::assertStringNotContainsString('name="rename_file"', $html);
        self::assertStringContainsString('class="modal-form-grid"', $html);
        self::assertMatchesRegularExpression(
            '/class="field modal-form-row">\s*<label for="er-field-source" class="er-field-label">\s*Source\s*<\/label>\s*<div class="modal-form-control">/',
            $html,
        );
        self::assertStringContainsString('<span class="modal-form-label">Release Flags</span>', $html);
    }

    /** Sonarr and Radarr refuse a file without a quality, so the note leaves Quality out. */
    public function testTheNoteLeavesQualityOutWhenSonarrOrRadarrCanBeUpdated(): void
    {
        $html = (new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'))->render('partials/ctx-dialog-release-info.php', [
            'fileIds' => [7],
            'qualityChoices' => ['webdl-1080p' => new MediaManagerQualityChoice('webdl-1080p', 'WEBDL-1080p', 'webdl', 1080, 'WEBDL-1080p')],
        ]);

        self::assertStringContainsString('>Blank clears a value, except Quality when Sonarr or Radarr is updated. Mixed values stay unchanged until you edit them.</p>', $html);
    }
}
