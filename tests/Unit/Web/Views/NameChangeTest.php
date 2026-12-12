<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A file's name now over its new name is drawn in one place, the name change of name-change.css,
 * so Bulk Rename and Rename in Sonarr show the set alike and neither keeps a copy of its look.
 */
final class NameChangeTest extends TestCase
{
    private const string ROOT = __DIR__ . '/../../../..';

    /** @return iterable<string, array{string, string}> */
    public static function dialogs(): iterable
    {
        yield 'Bulk Rename' => ['src/Web/Views/partials/ctx-dialog-bulk-rename.php', '~<div class="name-change">\s*<div class="br-old-name">.*?</div>\s*<div class="br-new-name"></div>\s*</div>~s'];
        yield 'Rename in Sonarr' => ['src/Web/Views/partials/rename-in-sonarr-modal.php', '~<div class="name-change"><div>~'];
    }

    #[DataProvider('dialogs')]
    public function testEachDialogDrawsItsNamesThroughTheNameChange(string $view, string $set): void
    {
        self::assertMatchesRegularExpression($set, self::read($view));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function stylesheets(): iterable
    {
        yield 'Bulk Rename' => ['web/assets/css/app/bulk-rename.css', ['.br-old-name', '.br-new-name']];
        yield 'Rename in Sonarr' => ['web/assets/css/app/episode-orders.css', ['.eo-rename__name']];
    }

    /**
     * A feature keeps the colors of its states, such as a row left out of a rename, and never the
     * set's own look, which a rule on the bare name class would copy.
     *
     * @param list<string> $names
     */
    #[DataProvider('stylesheets')]
    public function testNoFeatureCopiesTheLookOfTheNames(string $sheet, array $names): void
    {
        $css = self::read($sheet);
        foreach ($names as $name) {
            self::assertDoesNotMatchRegularExpression('~(?:^|,)\s*' . preg_quote($name, '~') . '\s*[,{]~m', $css, $name . ' is drawn by the name change.');
        }
    }

    public function testTheNameChangeDrawsTheNameNowMutedOverTheNewNameAndNeverWrapsOne(): void
    {
        $css = self::read('web/assets/css/app/name-change.css');

        self::assertMatchesRegularExpression('~\.name-change > :first-child \{\s*color: var\(--text-muted\);~', $css);
        self::assertMatchesRegularExpression('~\.name-change > :nth-child\(2\) \{\s*color: var\(--text-emphasis\);~', $css);
        self::assertMatchesRegularExpression('~\.name-change > :is\(:first-child, :nth-child\(2\)\) \{\s*white-space: pre;~', $css);
        self::assertMatchesRegularExpression('~\.name-change > \.name-change__kept \{\s*color: var\(--text-muted\);~', $css, 'A name that stays is muted.');
    }

    private static function read(string $path): string
    {
        return (string) file_get_contents(self::ROOT . '/' . $path);
    }
}
