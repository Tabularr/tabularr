<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks\Execution;

use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * Every description of a task option is written in whole sentences, so a description never
 * says "When off, the last copy is compared" or "On by default." and leaves the reader to
 * supply what is off. A description says "When the option is off, ..." and "The option is on
 * by default." instead, which name the option the sentence is about.
 */
final class TaskOptionDescriptionsAreWholeSentencesTest extends TestCase
{
    /** A sentence that opens on "When on", "When off", "On by default", or "Off by default", with no subject. */
    private const string FRAGMENT = '/(?:^|[.!?]\s+)(?:When\s+(?:on|off)\b|(?:On|Off)\s+by\s+default\b)/i';

    /** About 400 options are declared, so a shorter walk is not reading the registry. */
    private const int FIELD_FLOOR = 200;

    public function testNoTaskOptionDescriptionOpensASentenceOnABareOnOrOff(): void
    {
        $fields = 0;
        $offenders = [];
        foreach ((new TaskRegistry())->all() as $definition) {
            foreach ($definition->getOptionsSchema() as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $fields++;
                $description = $field['description'] ?? '';
                if (is_string($description) && preg_match(self::FRAGMENT, $description) === 1) {
                    $offenders[] = $definition->getLabel() . ', ' . (is_string($field['label'] ?? null) ? $field['label'] : '?') . ': ' . $description;
                }
            }
        }

        self::assertGreaterThan(self::FIELD_FLOOR, $fields);
        self::assertSame([], $offenders, "Write \"When the option is on\" or \"When it is off\":\n  " . implode("\n  ", $offenders));
    }

    public function testThePatternFindsTheFragmentAndNotTheWholeSentence(): void
    {
        self::assertMatchesRegularExpression(self::FRAGMENT, 'New tags are imported. When off, the last copy is compared.');
        self::assertMatchesRegularExpression(self::FRAGMENT, 'When on, every file is read.');
        self::assertMatchesRegularExpression(self::FRAGMENT, 'Lines become lyrics. On by default.');
        self::assertDoesNotMatchRegularExpression(self::FRAGMENT, 'Lines become lyrics. The option is on by default.');
        self::assertDoesNotMatchRegularExpression(self::FRAGMENT, 'New tags are imported. When the option is off, the last copy is compared.');
        self::assertDoesNotMatchRegularExpression(self::FRAGMENT, 'When it is off, nothing is sent.');
        self::assertDoesNotMatchRegularExpression(self::FRAGMENT, 'When Ask Connections to Rescan is on, the files are renamed.');
    }
}
