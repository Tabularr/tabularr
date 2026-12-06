<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\TagRemoteName;
use App\Web\Presenters\ValueTitle;
use PHPUnit\Framework\TestCase;

/**
 * A connection's own name for a tag, as the Title Tags page's lists show it.
 *
 * A connection names its tags as it likes, so a name can run to hundreds of characters, and the
 * lists keep it in a column sized to its content on one line. An uncapped name widened that column
 * until the tag here, the direction, the title count, and the row's menu left the card. The name
 * is held to a width and ends in an ellipsis, and its whole text is its value title. The name keeps
 * its own direction in the token, so a right-to-left name reads whole.
 *
 * Mirrors: src/Web/Presenters/TagRemoteName.php
 */
final class TagRemoteNameTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views/partials/settings/tags/';

    public function testANameIsAClippedTokenWithItsWholeTextAsAValueTitle(): void
    {
        $name = str_repeat('T', 300);

        self::assertSame(
            '<span class="ttag-remote-name"' . ValueTitle::attribute($name) . '><code class="code-token code-token--clip"><bdi>' . $name . '</bdi></code></span>',
            TagRemoteName::html($name),
        );
    }

    public function testMarkupInANameStaysText(): void
    {
        $html = TagRemoteName::html("<b>\"Kids\" & 'Teens'</b>");

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('><bdi>&lt;b&gt;&quot;Kids&quot; &amp; &#039;Teens&#039;&lt;/b&gt;</bdi></code></span>', $html);
    }

    /** Every list of the page draws a connection's tag name through the one renderer. */
    public function testNoTitleTagsViewDrawsAnUncappedConnectionTagName(): void
    {
        $views = glob(self::VIEWS . '*.php') ?: [];
        self::assertNotSame([], $views);
        foreach ($views as $view) {
            $source = (string) file_get_contents($view);
            self::assertDoesNotMatchRegularExpression(
                '~<code class="code-token">\s*<\?=\s*ViewEscape::escape\(\$row~',
                $source,
                basename($view) . ' draws a connection\'s tag name without TagRemoteName::html().',
            );
        }
    }

    /** The cap is a rule of the page's stylesheet, which owns the class. */
    public function testTheStylesheetCapsTheName(): void
    {
        $css = (string) file_get_contents(__DIR__ . '/../../../../web/assets/css/app/settings-title-tags-page.css');

        self::assertMatchesRegularExpression('~\.ttag-remote-name\s*\{[^}]*display:\s*inline-flex[^}]*max-width:~s', $css);
    }
}
