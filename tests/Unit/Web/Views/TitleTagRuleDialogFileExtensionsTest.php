<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use PHPUnit\Framework\TestCase;

/**
 * The rule dialog of Settings → Title Tags reads as one sentence under its Start From and Name:
 * "Tag a title when any file among its @video files meets the conditions, and take the tag off
 * again when it stops." The sentence holds the Files choice, the File Extensions field, which
 * holds @video when the dialog is drawn because a new rule looks at the video files, and the
 * Assignment choice. The condition rows keep the whole width, a result bar under them holds
 * Preview Matches, and the tags and their sends share one band.
 */
final class TitleTagRuleDialogFileExtensionsTest extends TestCase
{
    public function testTheRuleReadsAsOneSentenceUnderTheHeader(): void
    {
        $html = $this->dialog();
        $sentence = $this->part($html, 'ttag-rule-sentence');

        self::assertLessThan(strpos($html, 'class="ttag-rule-sentence"'), strpos($html, 'id="ttag-rule-name"'), 'Start From and Name stay at the top.');
        $order = array_map(static fn(string $needle): int|false => strpos($sentence, $needle), [
            'Tag a title when', 'id="ttag-rule-file-match"', 'among its', 'id="ttag-rule-file-extensions"',
            'files meets the conditions, and', 'id="ttag-rule-assignment"', 'when it stops.',
        ]);
        self::assertNotContains(false, $order, 'The sentence holds every part.');
        $sorted = $order;
        sort($sorted);
        self::assertSame($sorted, $order, 'The parts read in the order of the sentence.');

        self::assertSame(
            ['Files', ['any_file' => 'any file', 'every_file' => 'every file', 'no_file' => 'no file'], 'any_file'],
            $this->combo($sentence, 'ttag-rule-file-match'),
        );
        self::assertSame(
            ['Assignment', ['add_only' => 'leave the tag on', 'maintain' => 'take the tag off again'], 'add_only'],
            $this->combo($sentence, 'ttag-rule-assignment'),
        );

        self::assertSame(1, preg_match('/<div id="ttag-rule-file-extensions"[^>]*data-token-field=(["\'])(.*?)\1/', $sentence, $match));
        $field = json_decode(html_entity_decode($match[2] ?? '', ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($field);
        self::assertSame(['file_extensions', ['@video'], 'extension'], [$field['name'] ?? null, $field['values'] ?? null, $field['catalog'] ?? null]);
        self::assertStringContainsString('Left empty, the rule looks at every file.', $html);
    }

    public function testTheRowsKeepTheWidthAndTheResultAndTagsFollow(): void
    {
        $html = $this->dialog();
        $positions = array_map(static fn(string $needle): int|false => strpos($html, $needle), [
            'class="ttag-rule-sentence"',
            'id="ttag-rule-conditions-builder"',
            'class="ttag-rule-result"',
            'class="ttag-rule-band"',
        ]);
        self::assertNotContains(false, $positions);
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'The sentence, the rows, the result bar, and the band follow one another.');

        $result = $this->part($html, 'ttag-rule-result');
        self::assertStringContainsString('id="ttag-rule-preview-matches"', $result);
        self::assertStringContainsString('id="ttag-rule-result-summary"', $result);
        $band = $this->part($html, 'ttag-rule-band');
        self::assertStringContainsString('id="ttag-rule-tags"', $band);
        self::assertStringContainsString('id="ttag-rule-sends"', $band);
        self::assertStringNotContainsString('modal-form-section', $html, 'No section heading spends a row.');
    }

    /** @return array{string, array<string, string>, string} the combo's aria label, its options, and its value */
    private function combo(string $html, string $id): array
    {
        self::assertSame(1, preg_match('/<div id="' . $id . '"[^>]*data-combo=(["\'])(.*?)\1/', $html, $match), $id);
        $combo = json_decode(html_entity_decode($match[2] ?? '', ENT_QUOTES | ENT_HTML5), true);
        self::assertIsArray($combo);
        self::assertIsArray($combo['options'] ?? null);
        $options = [];
        foreach ($combo['options'] as $option) {
            self::assertIsArray($option);
            self::assertIsString($option['value'] ?? null);
            self::assertIsString($option['label'] ?? null);
            $options[$option['value']] = $option['label'];
        }
        self::assertIsString($combo['ariaLabel'] ?? null);
        self::assertIsString($combo['value'] ?? null);

        return [$combo['ariaLabel'], $options, $combo['value']];
    }

    /** The element of the dialog with this class, as HTML. */
    private function part(string $html, string $class): string
    {
        $document = new \DOMDocument();
        self::assertTrue(@$document->loadHTML('<?xml encoding="utf-8"?>' . $html, LIBXML_NOERROR));
        $nodes = (new \DOMXPath($document))->query('//*[@class="' . $class . '"]');
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(\DOMElement::class, $node, $class);

        return (string) $document->saveHTML($node);
    }

    private function dialog(): string
    {
        $csrfToken = 'token';
        ob_start();
        include dirname(__DIR__, 4) . '/src/Web/Views/partials/settings/tags/modals.php';

        return (string) ob_get_clean();
    }
}
