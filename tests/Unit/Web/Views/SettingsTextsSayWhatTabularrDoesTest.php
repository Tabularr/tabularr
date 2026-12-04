<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Pins the settings and Setup texts that a review found misread on first reading.
 *
 * Each case names the view that holds the text, the sentence it now says, and the words of the
 * old sentence that led a newcomer astray, so that a later edit cannot bring the misreading
 * back. The view's source is read with its white space folded to single spaces, because these
 * sentences wrap across lines in the markup.
 */
final class SettingsTextsSayWhatTabularrDoesTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function texts(): iterable
    {
        yield 'the suggestion names the button as a button, so its name is not read as an instruction' => [
            'partials/settings/scanning/section-indexing.php',
            'The Use the Suggested List button fills the two exclusion fields',
            'contents of a sample folder. Use the Suggested List fills',
        ];
        yield 'Disabled for Local Addresses is named where "It" stood, and Local Network Only is tied to Network Access' => [
            'partials/settings/security/section-access-policy.php',
            'This choice takes effect only while Network Access is Local Network Only, and it never applies',
            'It takes effect only under',
        ];
        yield 'Tabularr Address says that Tabularr accepts requests, not pages' => [
            'partials/settings/general/section-install.php',
            "Tabularr accepts requests sent to this address's host name.",
            'accepts pages and actions',
        ];
        yield 'Row Checkboxes says where Quick Select Mode is and names it once' => [
            'partials/settings/media-table/section-appearance.php',
            'and Quick Select Mode in the Table Options menu of the media table shows the checkboxes until you turn it off.',
            'while Quick Select Mode is on',
        ];
        yield 'the Bulk Delete Guard counts a scan\'s own files in the sum, as BulkDeletionAssessment does' => [
            'partials/settings/scanning/section-safety.php',
            'when its own files and theirs come to more than',
            'once those come to more than',
        ];
        yield 'the library list folder shares the database\'s disk only when the database is under the data root' => [
            'partials/settings/backups/section-library-lists.php',
            'That folder is usually on the same disk as the database, so a failure of that disk loses both.',
            'That folder is on the same disk as the database',
        ];
        yield 'Setup names the Add button by the words it shows' => [
            'partials/setup/connections.php',
            'Press the Add <?= ViewEscape::escape($provider[\'label\']) ?> button in this row',
            'Press the Add button beside it',
        ];
        yield 'Setup says where a held key is entered, and says "this build of Tabularr" in both lines' => [
            'partials/setup/connections.php',
            "Enter it in the connection's settings on the",
            'because this build carries none',
        ];
    }

    #[DataProvider('texts')]
    public function testTheTextSaysWhatTabularrDoes(string $view, string $now, string $before): void
    {
        $source = $this->source($view);

        self::assertStringContainsString($now, $source);
        self::assertStringNotContainsString($before, $source);
    }

    /**
     * The view's source with every run of white space folded to one space, and each name a view
     * marks through `OptionName::html()` written as the name it marks, so a text reads as words.
     */
    private function source(string $view): string
    {
        $path = dirname(__DIR__, 4) . '/src/Web/Views/' . $view;
        $source = file_get_contents($path);
        self::assertIsString($source, $path);
        $source = (string) preg_replace_callback(
            '/<\?=\s*OptionName::html\(\'((?:[^\'\\\\]|\\\\.)*)\'\)\s*\?>/',
            static fn(array $name): string => stripslashes($name[1]),
            $source,
        );

        return (string) preg_replace('/\s+/', ' ', $source);
    }
}
