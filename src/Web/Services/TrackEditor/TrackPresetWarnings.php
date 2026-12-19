<?php

declare(strict_types=1);

namespace App\Web\Services\TrackEditor;

use App\Core\Utils\NameMark;
use App\Tasks\TrackEdit\Recipe\V2\NamesRole;
use App\Tasks\TrackEdit\StreamKind;
use App\Tasks\TrackEdit\TrackRoleDetector;

/**
 * What the Tracks Preset Builder warns about before a preset runs: settings that are valid
 * together, and that take away what a later run or a player reads.
 *
 * @phpstan-import-type FormState from TrackPresetFormMapper
 */
final class TrackPresetWarnings
{
    private const string GROWS = NameMark::OPEN . 'Original title' . NameMark::CLOSE . ' is the title the last run wrote, so each run of this template adds to it.';

    /** The token that writes the title a track has before the preset runs. */
    private const string SOURCE_TITLE = '/\{[^{}]*\bsource_title\b[^{}]*\}/';

    /**
     * The warnings of each place the builder shows them, which are empty where there is none.
     *
     * @param FormState $state
     * @return array<string, list<string>>
     */
    public static function of(array $state): array
    {
        return [
            'audio-names' => self::growth(self::templates($state['audio']['names'])),
            'text-names' => [...self::forcedTitles($state), ...self::growth(self::templates($state['text']['names']))],
            'video-names' => self::growth(self::templates($state['video']['names'])),
            'text-forced' => self::clearedFlags($state),
            'custom' => self::growth(self::ruleTemplates($state)),
        ];
    }

    /**
     * Track Names that takes a title such as Signs away while Forced Flag puts nothing in its
     * place. A template that keeps the word, or the title itself, warns about nothing.
     *
     * @param FormState $state
     * @return list<string>
     */
    private static function forcedTitles(array $state): array
    {
        $names = $state['text']['names'];
        if ($names['mode'] === 'leave' || $state['text']['forced']['mode'] !== 'leave' || $state['text']['keep']['mode'] === 'none') {
            return [];
        }
        $template = $names['mode'] === 'template' ? $names['template'] : '';
        foreach ($names['mode'] === 'template' ? $names['exceptions'] : [] as $exception) {
            if ($exception['role'] === NamesRole::Forced->value) {
                $template = $exception['template'];
            }
        }
        $keepsTheWord = (new TrackRoleDetector())->titleNamesForced(StreamKind::Text, $template)
            || preg_match(self::SOURCE_TITLE, $template) === 1;

        return $keepsTheWord ? [] : [NameMark::fromStars('A title such as Signs is the only mark of most forced subtitles, and *Track Names* takes it away. Set *Forced Flag* to *From Title* to keep them forced.')];
    }

    /**
     * Forced Flag on Clear beside a setting that a second run reads the flag for.
     *
     * @param FormState $state
     * @return list<string>
     */
    private static function clearedFlags(array $state): array
    {
        $text = $state['text'];
        if ($text['forced']['mode'] !== 'clear') {
            return [];
        }
        $warnings = [];
        if (in_array($text['keep']['mode'], ['only', 'except'], true) && $text['keep']['keep_forced']) {
            $warnings[] = 'Keep Forced Tracks does not find a subtitle again whose flag this clears, so a second run can remove it.';
        }
        if ($text['order']['mode'] === 'sort' && in_array('forced', array_column($text['order']['rules'], 'by'), true)) {
            $warnings[] = 'Order does not find a subtitle again whose flag this clears, so a second run can sort it elsewhere.';
        }

        return $warnings;
    }

    /**
     * @param array{mode: string, template: string, exceptions: list<array{role: string, template: string}>} $names
     * @return list<string>
     */
    private static function templates(array $names): array
    {
        return $names['mode'] === 'template' ? [$names['template'], ...array_column($names['exceptions'], 'template')] : [];
    }

    /**
     * @param FormState $state
     * @return list<string>
     */
    private static function ruleTemplates(array $state): array
    {
        $templates = [];
        foreach ($state['custom_rules'] as $rule) {
            foreach ($rule['enabled'] ? $rule['actions'] : [] as $action) {
                if ($action['type'] === 'title_template') {
                    $templates[] = $action['value'];
                }
            }
        }

        return $templates;
    }

    /**
     * @param list<string> $templates
     * @return list<string>
     */
    private static function growth(array $templates): array
    {
        $grows = array_any($templates, static function (string $template): bool {
            $rest = preg_replace(self::SOURCE_TITLE, '', $template, -1, $found);

            return $found > 0 && trim((string) $rest) !== '';
        });

        return $grows ? [self::GROWS] : [];
    }
}
