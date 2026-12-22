<?php

declare(strict_types=1);

namespace Tests\Unit\Tasks;

use App\Core\ValueCatalog;
use App\Tasks\Execution\TaskClassScanner;
use App\Tasks\Execution\TaskOptionHistory;
use App\Tasks\Execution\TaskRegistry;
use PHPUnit\Framework\TestCase;

/**
 * A task option that limits a run to some track languages defaults to English, because a blank
 * default reads, converts, or extracts every language, which costs a run the time of work nobody
 * asked for, and English is one language a person can change. A person who clears the field still
 * gets every language.
 *
 * An option that names the language Tabularr sets, as the Set Languages of Undetermined tasks
 * have, is no limit, and neither is a list of tracks to keep or remove, whose blank means no rule.
 */
final class LanguageLimitDefaultsTest extends TestCase
{
    private const string USER_TASK_DIR = __DIR__ . '/../../../src/Tasks/User';

    /** The language limits, by task label and option key, whose default is English. */
    private const array LIMITS = [
        'Add SRT Files from Image-Based Subtitles languages',
        'Add SRT Tracks from ASS or VTT Subtitles languages',
        'Add SRT Tracks from Image-Based Subtitles languages',
        'Convert ASS Subtitles to SRT Tracks languages',
        'Convert Image-Based Subtitles to SRT Files languages',
        'Convert Image-Based Subtitles to SRT Tracks languages',
        'Convert VTT Subtitles to SRT Tracks languages',
        'Extract Audio languages',
        'Extract Subtitles languages',
        'Trim Embedded Subtitles to Video Duration languages',
    ];

    /** The options of these keys name a language to set, or list tracks to keep or remove, or pick subtitle files rather than tracks. */
    private const array NO_LIMIT = ['languages_to_keep', 'languages_to_remove', 'unnamed_subtitle_language'];

    /** Tasks whose `languages` option is no track limit: it names the language set, or picks subtitle files to embed. */
    private const array NOT_A_TRACK_LIMIT = [
        'Check Actual Subtitle Language',
        'Embed Subtitles',
        'Set Languages of Undetermined Subtitle Files',
        'Set Languages of Undetermined Subtitle Tracks',
    ];

    public function testEveryTrackLanguageLimitDefaultsToEnglish(): void
    {
        $limits = [];
        $defaults = [];
        $scanner = new TaskClassScanner();
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            $definition = TaskRegistry::fromAttribute($class, $attribute);
            foreach ($definition->getOptionsSchema() as $field) {
                $catalog = is_array($field) ? ($field['suggest'] ?? null) : null;
                $key = is_array($field) && is_string($field['key'] ?? null) ? $field['key'] : '';
                if (!in_array($catalog, [ValueCatalog::SubtitleLanguage, ValueCatalog::AudioLanguage, ValueCatalog::Language], true)
                    || in_array($key, self::NO_LIMIT, true) || $key === 'cleaning_languages'
                    || in_array($definition->getLabel(), self::NOT_A_TRACK_LIMIT, true)) {
                    continue;
                }
                $name = $definition->getLabel() . ' ' . $key;
                $limits[] = $name;
                $defaults[$name] = $definition->getDefaultOptions()[$key] ?? null;
            }
        }
        sort($limits);

        self::assertSame(self::LIMITS, $limits);
        foreach ($defaults as $name => $default) {
            self::assertSame(['en', 'enm'], $default, $name . ' reads one language by default, not every language.');
        }
    }

    /** A saved set of options from before English that left the field out keeps every language, so a person's preset, schedule, or trigger does what it did. */
    public function testTheBlankDefaultIsKeptByWhatWasSavedBeforeIt(): void
    {
        $scanner = new TaskClassScanner();
        $kept = [];
        foreach ($scanner->scan(self::USER_TASK_DIR, 'App\\Tasks\\User') as $class) {
            $attribute = $scanner->getAttribute($class);
            if ($attribute === null) {
                continue;
            }
            foreach ($attribute->optionsSchema as $field) {
                if (is_array($field) && ($field['key'] ?? '') === 'languages' && isset($field['earlier_defaults'])) {
                    $kept[$attribute->label] = $field['earlier_defaults'];
                }
            }
        }
        ksort($kept);

        $blank = [['version' => 4, 'value' => [], 'saved' => TaskOptionHistory::KEEP]];
        self::assertSame([
            'Add SRT Files from Image-Based Subtitles' => $blank,
            'Add SRT Tracks from Image-Based Subtitles' => $blank,
            'Extract Audio' => $blank,
        ], $kept);
    }
}
