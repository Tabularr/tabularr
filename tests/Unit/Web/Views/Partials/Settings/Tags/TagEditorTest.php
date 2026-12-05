<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views\Partials\Settings\Tags;

use App\Web\Presenters\TitleTagChip;
use App\Web\Query\TagEditorTag;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The tag editor renders a header chip only for a named tag, and its footer's record actions. */
final class TagEditorTest extends TestCase
{
    /** Initial and refused renders show a chip only when the name contains text. */
    #[DataProvider('headerNames')]
    public function testHeaderChipRequiresAName(bool $existing, ?string $postedLabel, string $expectedLabel): void
    {
        $editor = $existing ? TagEditorTag::fromRow([
            'id' => 7,
            'label' => 'Needs review',
            'color' => 'style-violet',
            'icon' => 'fa-star',
        ], [], 0, 0, 0) : null;
        $groups = [];
        $posted = $postedLabel === null ? [] : ['label' => $postedLabel];
        $error = $postedLabel === null ? '' : 'Title tag label is required.';
        $linksHtml = '';
        $csrfToken = 'csrf-token';

        ob_start();
        try {
            include dirname(__DIR__, 7) . '/src/Web/Views/partials/settings/tags/tag-editor.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        $chipHtml = $expectedLabel === '' ? '' : TitleTagChip::render([
            'label' => $expectedLabel,
            // A new tag starts with no color, and an existing one shows its saved color.
            'color' => $existing ? 'style-violet' : '',
            'icon' => $existing ? 'fa-star' : '',
        ]);
        self::assertStringContainsString(
            '<span class="ttag-editor-tag" data-ttag-editor-tag>' . $chipHtml . '</span>' . ($existing ? 'Edit Tag' : 'New Tag'),
            $html,
        );
    }

    /** Archive is a plain button, because an archived tag comes back, and Delete Tag stays red. */
    public function testArchiveIsAPlainButtonAndDeleteStaysRed(): void
    {
        $editor = TagEditorTag::fromRow(['id' => 7, 'label' => 'Needs review', 'color' => 'style-violet', 'icon' => 'fa-star'], [], 0, 0, 0);
        $groups = [];
        $posted = [];
        $error = '';
        $linksHtml = '';
        $csrfToken = 'csrf-token';

        ob_start();
        try {
            include dirname(__DIR__, 7) . '/src/Web/Views/partials/settings/tags/tag-editor.php';
        } finally {
            $html = (string) ob_get_clean();
        }

        self::assertMatchesRegularExpression('#<button type="button" class="btn btn--ghost" hx-post="/ui/tags/editor/7/archive"#', $html);
        self::assertMatchesRegularExpression('#<button type="button" class="btn btn--danger" data-action="ttag\.delete-tag"#', $html);
    }

    /** @return iterable<string, array{bool, ?string, string}> */
    public static function headerNames(): iterable
    {
        yield 'new tag' => [false, null, ''];
        yield 'existing tag' => [true, null, 'Needs review'];
        yield 'blank posted name' => [false, '   ', ''];
        yield 'cleared existing name' => [true, '', ''];
        yield 'whitespace existing name' => [true, '   ', ''];
        yield 'named new tag' => [false, 'Keep forever', 'Keep forever'];
    }
}
