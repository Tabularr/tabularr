<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\SettingsRegistry;
use App\Tasks\Execution\TaskRegistry;
use DOMDocument;
use DOMElement;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The list under each run option switch on Settings → Tasks shows every task that has the
 * option, with the value it runs with and whether that value comes from the switch or from the
 * task, and the row says how many tasks follow the switch and what the switch is set to.
 *
 * A list of the declared values alone read as if a task missing from it, such as Edit Tracks,
 * no longer skipped files in use, when it follows the switch, which is On.
 */
final class TaskOptionValuesViewTest extends TestCase
{
    /** @return iterable<string, array{string, bool}> */
    public static function listedOptions(): iterable
    {
        foreach (['skip_processed', 'check_file_use'] as $key) {
            foreach ([true, false] as $setting) {
                yield $key . ($setting ? ' on' : ' off') => [$key, $setting];
            }
        }
    }

    #[DataProvider('listedOptions')]
    public function testTheListShowsEveryTaskWithTheValueItRunsWith(string $key, bool $setting): void
    {
        $definitions = (new TaskRegistry())->all();
        self::assertGreaterThanOrEqual(73, count($definitions));
        $expected = [];
        $follow = 0;
        foreach ($definitions as $definition) {
            $offered = array_filter($definition->getMasterOptionsSchema(), static fn(array $field): bool => ($field['key'] ?? null) === $key);
            if ($offered === []) {
                continue;
            }
            $defaults = $definition->getDefaultOptions();
            $own = array_key_exists($key, $defaults);
            $follow += $own ? 0 : 1;
            $on = $own ? (bool) $defaults[$key] : $setting;
            $expected[$definition->getKey()] = [$definition->getLabel(), $on ? 'On' : 'Off', $own ? 'The task' : 'This switch'];
        }
        self::assertGreaterThan(0, $follow, 'Some tasks follow the switch.');
        self::assertGreaterThan($follow, count($expected), 'Some tasks keep a value of their own.');

        $xpath = $this->page(['tasks.default_' . $key => $setting ? '1' : '0']);
        $details = $xpath->query('//details[@data-task-default="' . $key . '"]');
        self::assertNotFalse($details);
        self::assertCount(1, $details);
        $list = $details->item(0);
        self::assertInstanceOf(DOMElement::class, $list);
        self::assertFalse($list->hasAttribute('open'));
        self::assertStringContainsString("Each Task's Value (" . count($expected) . ')', $list->textContent);

        $row = self::nodes($xpath, 'ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][1]', $list)->item(0);
        self::assertInstanceOf(DOMElement::class, $row);
        $description = self::nodes($xpath, './/span[@class="settings-row-desc"]', $row)->item(0);
        self::assertInstanceOf(DOMElement::class, $description);
        $own = count($expected) - $follow;
        self::assertStringContainsString(
            $follow . ' of the ' . count($expected) . ' tasks that have this option follow this switch, which is ' . ($setting ? 'On' : 'Off') . ' now, and ' . $own . ($own === 1 ? ' keeps a value of its own.' : ' keep a value of their own.'),
            (string) preg_replace('/\s+/', ' ', $description->textContent),
        );
        self::assertGreaterThan(0, self::nodes($xpath, './/input[@name="tasks.default_' . $key . '"]', $row)->length);

        $actual = [];
        $labels = [];
        foreach (self::nodes($xpath, './/tbody/tr', $list) as $entry) {
            self::assertInstanceOf(DOMElement::class, $entry);
            $id = $entry->getAttribute('data-task-key');
            self::assertArrayNotHasKey($id, $actual);
            $cells = self::nodes($xpath, './th | ./td', $entry);
            self::assertCount(3, $cells);
            $actual[$id] = array_map(static fn(int $i): string => trim((string) $cells->item($i)?->nodeValue), [0, 1, 2]);
            self::assertSame($actual[$id][2] === 'This switch', $entry->hasAttribute('data-follows-switch'));
            $labels[] = $actual[$id][0];
        }
        $sorted = $labels;
        usort($sorted, 'strcasecmp');
        self::assertSame($sorted, $labels, 'The tasks are listed by name, so a person finds one.');
        ksort($expected);
        ksort($actual);
        self::assertSame($expected, $actual);
    }

    /**
     * Finished Output has three values, so a picker sets it, and the list names each task's value:
     * Join Video Parts and Split Multi-Episode Files keep Always Wait, and every other task that
     * stages its output follows the setting.
     */
    public function testFinishedOutputListsTheValueEachTaskRunsWith(): void
    {
        $xpath = $this->page(['tasks.default_finished_output' => 'wait-when-unsure']);
        $list = self::nodes($xpath, '//details[@data-task-default="finished_output"]')->item(0);
        self::assertInstanceOf(DOMElement::class, $list);
        self::assertSame('always-wait', $list->getAttribute('data-dark-values'));

        $rows = [];
        foreach (self::nodes($xpath, './/tbody/tr', $list) as $entry) {
            self::assertInstanceOf(DOMElement::class, $entry);
            $rows[trim((string) $entry->getElementsByTagName('th')->item(0)?->nodeValue)] = trim((string) preg_replace('/\s+/', ' ', $entry->textContent));
        }
        self::assertSame('Split Multi-Episode Files Always Wait The task', $rows['Split Multi-Episode Files'] ?? null);
        self::assertSame('Join Video Parts Always Wait The task', $rows['Join Video Parts'] ?? null);
        self::assertSame('Remux Wait When Unsure This setting', $rows['Remux'] ?? null);
        $having = [];
        $own = 0;
        foreach ((new TaskRegistry())->all() as $definition) {
            if (!in_array('finished_output', array_column($definition->getMasterOptionsSchema(), 'key'), true)) {
                continue;
            }
            $having[] = $definition->getLabel();
            $own += array_key_exists('finished_output', $definition->getDefaultOptions()) ? 1 : 0;
        }
        self::assertEqualsCanonicalizing($having, array_keys($rows), 'The list holds every task that has the option, and no other.');
        self::assertGreaterThan(1, $own);
        self::assertSame('Convert Embedded Image-Based Subtitles to SRT Files Always Wait The task', $rows['Convert Embedded Image-Based Subtitles to SRT Files'] ?? null);
        self::assertSame('Convert Dolby Vision Profile 7 to 8.1 Wait When Unsure The task', $rows['Convert Dolby Vision Profile 7 to 8.1'] ?? null);

        $row = self::nodes($xpath, 'ancestor::div[contains(concat(" ", normalize-space(@class), " "), " settings-row ")][1]', $list)->item(0);
        self::assertInstanceOf(DOMElement::class, $row);
        self::assertStringContainsString(
            (count($having) - $own) . ' of the ' . count($having) . ' tasks that have this option follow this setting, which is Wait When Unsure now, and ' . $own . ' keep a value of their own.',
            (string) preg_replace('/\s+/', ' ', $row->textContent),
        );
        $picker = self::nodes($xpath, './/div[@data-combo]', $row)->item(0);
        self::assertInstanceOf(DOMElement::class, $picker);
        $combo = json_decode($picker->getAttribute('data-combo'), true);
        self::assertIsArray($combo);
        self::assertSame('tasks.default_finished_output', $combo['name'] ?? null);
        self::assertSame('wait-when-unsure', $combo['value'] ?? null);
    }

    /** Edit Tracks, which declares no value, is listed as following the switch, which is On. */
    public function testEditTracksIsListedAsSkippingFilesInUse(): void
    {
        $xpath = $this->page([]);
        $row = self::nodes($xpath, '//details[@data-task-default="check_file_use"]//tr[th[normalize-space()="Edit Tracks"]]')->item(0);

        self::assertInstanceOf(DOMElement::class, $row);
        self::assertSame('Edit Tracks On This switch', trim((string) preg_replace('/\s+/', ' ', $row->textContent)));
    }

    /** @return \DOMNodeList<\DOMNameSpaceNode|\DOMNode> */
    private static function nodes(DOMXPath $xpath, string $expression, ?\DOMNode $context = null): \DOMNodeList
    {
        $nodes = $xpath->query($expression, $context);
        self::assertInstanceOf(\DOMNodeList::class, $nodes);

        return $nodes;
    }

    /** @param array<string, string> $values */
    private function page(array $values): DOMXPath
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $html = $renderer->render('pages/settings/tasks.php', [
            'values' => $values,
            'defaults' => SettingsRegistry::definitions(),
            'taskDefinitions' => (new TaskRegistry())->all(),
        ]);
        $document = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML($html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
