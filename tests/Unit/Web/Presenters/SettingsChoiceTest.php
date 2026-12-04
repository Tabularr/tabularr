<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Web\Presenters\SettingsChoice;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;

/**
 * A two-choice control posts one setting, checks the current value and carries a sentence per choice.
 *
 * Mirrors: src/Web/Presenters/SettingsChoice.php
 */
final class SettingsChoiceTest extends TestCase
{
    public function testItDrawsOneRadioAndOneEffectPerChoice(): void
    {
        $xpath = $this->xpath(SettingsChoice::html('tasks_outside_libraries', 'Tasks Outside Libraries', '1', [
            ['value' => '0', 'label' => 'Refused', 'effect' => 'Inside only.'],
            ['value' => '1', 'label' => 'Allowed', 'effect' => 'Outside & in.'],
        ]));

        $group = $this->first($xpath, '//div[@role="radiogroup"]');
        self::assertSame('segmented-control segmented-control--fill', $group->getAttribute('class'));
        self::assertSame('Tasks Outside Libraries', $group->getAttribute('aria-label'));
        self::assertSame('tasks_outside_libraries-effect', $group->getAttribute('aria-describedby'));

        self::assertSame(2, $this->nodeCount($xpath, '//input[@type="radio" and @name="tasks_outside_libraries" and @data-action-change="settings.choice"]'));
        self::assertSame(1, $this->nodeCount($xpath, '//input[@value="1" and @checked]'));
        self::assertSame('Allowed', $this->first($xpath, '//label[@for="tasks_outside_libraries-1"]')->textContent);
        self::assertSame('Outside & in.', $this->first($xpath, '//p[@id="tasks_outside_libraries-effect"]/span[@data-when="1"]')->textContent);
        self::assertSame('Inside only.', $this->first($xpath, '//p[@id="tasks_outside_libraries-effect"]/span[@data-when="0"]')->textContent);
    }

    public function testItEscapesEveryWord(): void
    {
        $html = SettingsChoice::html('k', '<x>', '0', [['value' => '0', 'label' => '<b>', 'effect' => '"q"']]);

        self::assertStringNotContainsString('<b>', $html);
        self::assertStringNotContainsString('<x>', $html);
        self::assertStringContainsString('&quot;q&quot;', $html);
    }

    private function first(DOMXPath $xpath, string $expression): DOMElement
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);
        $node = $nodes->item(0);
        self::assertInstanceOf(DOMElement::class, $node);

        return $node;
    }

    private function nodeCount(DOMXPath $xpath, string $expression): int
    {
        $nodes = $xpath->query($expression);
        self::assertNotFalse($nodes);

        return $nodes->length;
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><body>' . $html . '</body>');
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
