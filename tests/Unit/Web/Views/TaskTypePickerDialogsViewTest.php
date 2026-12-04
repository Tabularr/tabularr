<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Web\Presenters\TaskChoiceOptions;
use App\Web\Templating\ViewRenderer;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * Pins the markup of the schedule and New Preset dialogs that ask for the task on the kind
 * picker drawn with rows.
 *
 * `settings-schedules.test.js`, `settings-task-presets.test.js` and `kind-picker.test.js`
 * drive the scripts over a copy of this markup, and jsdom answers a missing id with null, so
 * the ids and attributes here are what fails when the real views lose one.
 */
final class TaskTypePickerDialogsViewTest extends TestCase
{
    private ViewRenderer $renderer;

    protected function setUp(): void
    {
        $this->renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $this->renderer->setGlobal('developmentMode', false);
    }

    public function testTheScheduleDialogAsksForTheTaskOnThePicker(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/schedules/schedule-modal.php', [
            'taskKinds' => $this->kinds('Add Schedule'),
        ]));

        foreach (['schedule-kind-picker', 'schedule-modal-mark', 'schedule-modal-subtitle', 'schedule-back', 'schedule-change-task', 'schedule-form', 'save-schedule-btn'] as $id) {
            self::assertSame(1, $this->nodeCount($xpath, "//*[@id='{$id}']"), "#{$id}");
        }
        self::assertSame('task_key', $this->string($xpath, "string(//input[@id='schedule-task-key']/@name)"));
        self::assertSame('hidden', $this->string($xpath, "string(//input[@id='schedule-task-key']/@type)"));
        self::assertSame(0, $this->nodeCount($xpath, "//*[@id='schedule-task-type-combo' or @id='schedule-task-combo']"));
        self::assertSame('Choose the task the schedule runs.', trim($this->string($xpath, "string(//*[@id='schedule-kind-picker']//p[@class='modal-description'][1])")));
        $this->assertPickerDrawsRows($xpath, 'schedule-kind-picker');
    }

    public function testTheBackupsPageDrawsTheScheduleDialogWithoutAPicker(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/schedules/schedule-modal.php', []));

        self::assertSame(0, $this->nodeCount($xpath, '//*[@data-kind-picker]'));
        self::assertSame('task_key', $this->string($xpath, "string(//input[@id='schedule-task-key']/@name)"));
        self::assertSame(1, $this->nodeCount($xpath, "//button[@id='schedule-back'][@hidden]"));
        self::assertSame(1, $this->nodeCount($xpath, "//button[@id='schedule-change-task'][@hidden]"));
    }

    public function testNewPresetIsThePickerAloneWithBackAndCancel(): void
    {
        $xpath = $this->xpath($this->renderer->render('partials/settings/task-presets/new-preset-modal.php', [
            'taskKinds' => $this->kinds('New Preset'),
        ]));

        foreach (['task-preset-new-picker', 'task-preset-new-mark', 'task-preset-new-subtitle', 'task-preset-new-back'] as $id) {
            self::assertSame(1, $this->nodeCount($xpath, "//*[@id='{$id}']"), "#{$id}");
        }
        self::assertSame('task-presets.back-new', $this->string($xpath, "string(//*[@id='task-preset-new-back']/@data-action)"));
        self::assertSame(0, $this->nodeCount($xpath, "//*[@id='task-preset-new-continue']"));
        self::assertStringContainsString('modal-size--md', $this->string($xpath, "string(//*[@id='task-preset-new-modal']/div/@class)"));
        $this->assertPickerDrawsRows($xpath, 'task-preset-new-picker');
    }

    /**
     * The cards in two columns with their counts, the search and its results, and each task
     * as a row on its type's page and once more, hidden, in the results with its type.
     */
    private function assertPickerDrawsRows(DOMXPath $xpath, string $id): void
    {
        $root = "//*[@id='{$id}']";
        self::assertSame(1, $this->nodeCount($xpath, "{$root}//div[contains(@class, 'kind-picker__cards--columns')]"));
        self::assertSame(['2', '1'], $this->texts($xpath, "{$root}//*[contains(@class, 'kind-card__count')]"));
        self::assertSame(1, $this->nodeCount($xpath, "{$root}//input[@data-kind-picker-search][@placeholder='Search tasks…']"));
        self::assertSame(['task', 'tasks'], [
            $this->string($xpath, "string({$root}//*[@data-kind-picker-results]/@data-noun-one)"),
            $this->string($xpath, "string({$root}//*[@data-kind-picker-results]/@data-noun-many)"),
        ]);
        self::assertSame(['c1', 'c2'], $this->attributes($xpath, "{$root}//*[@data-kind-picker-page='convert']//button[contains(@class, 'service-row')]", 'data-service'));
        self::assertSame(['fa-solid fa-file-video', 'fa-solid fa-shuffle'], $this->attributes($xpath, "{$root}//*[@data-kind-picker-page='convert']//button[contains(@class, 'service-row')]", 'data-service-icon'));
        $found = "{$root}//*[@data-kind-picker-results]//button[contains(@class, 'service-row')]";
        self::assertSame(['convert', 'convert', 'system'], $this->attributes($xpath, $found, 'data-kind'));
        self::assertSame($this->nodeCount($xpath, $found), $this->nodeCount($xpath, "{$found}[@hidden]"));
        self::assertSame('remux remuxes video files. convert', $this->string($xpath, "string({$found}[@data-service='c2']/@data-search)"));
        self::assertSame(['Convert', 'Convert', 'System'], $this->texts($xpath, "{$found}//*[contains(@class, 'service-row__kind')]"));
    }

    /** @return list<array<string, mixed>> */
    private function kinds(string $title): array
    {
        return TaskChoiceOptions::kinds([
            'c1' => ['label' => 'Convert to MKV', 'category' => 'convert', 'icon' => 'fa-solid fa-file-video', 'description' => 'Converts to MKV.'],
            'c2' => ['label' => 'Remux', 'category' => 'convert', 'icon' => 'fa-solid fa-shuffle', 'description' => 'Remuxes video files.'],
            's1' => ['label' => 'Scan & Update', 'category' => 'system', 'icon' => 'fa-solid fa-bolt', 'description' => 'Scans.'],
        ], $title);
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?><body>' . $html . '</body>');
        libxml_clear_errors();

        return new DOMXPath($document);
    }

    private function nodeCount(DOMXPath $xpath, string $query): int
    {
        return count($this->elements($xpath, $query));
    }

    private function string(DOMXPath $xpath, string $expression): string
    {
        $value = $xpath->evaluate($expression);
        self::assertIsString($value, 'Not a string: ' . $expression);

        return $value;
    }

    /** @return list<string> */
    private function texts(DOMXPath $xpath, string $query): array
    {
        return array_map(static fn(DOMElement $element): string => trim($element->textContent), $this->elements($xpath, $query));
    }

    /** @return list<string> */
    private function attributes(DOMXPath $xpath, string $query, string $attribute): array
    {
        return array_map(static fn(DOMElement $element): string => $element->getAttribute($attribute), $this->elements($xpath, $query));
    }

    /** @return list<DOMElement> */
    private function elements(DOMXPath $xpath, string $query): array
    {
        $nodes = $xpath->query($query);
        self::assertNotFalse($nodes, 'Bad XPath: ' . $query);
        $elements = [];
        foreach ($nodes as $node) {
            if ($node instanceof DOMElement) {
                $elements[] = $node;
            }
        }

        return $elements;
    }
}
