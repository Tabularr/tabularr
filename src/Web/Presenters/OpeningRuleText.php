<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Library\Extensions\OpeningRules\OpeningChoice;
use App\Library\Extensions\OpeningRules\OpeningChoiceKind;
use App\Library\Extensions\OpeningRules\OpeningRule;
use App\Web\Help\HelpDialog;

/**
 * The words of a Default Apps rule: its group, its choice, and the line that says what it does.
 *
 * The rule list and the rule dialog both read them here, so a choice has one name.
 */
final class OpeningRuleText
{
    /** How many extensions a line names before it counts them. */
    private const int NAMED_EXTENSIONS = 5;

    /** A group's name as a title, such as "Video". */
    public static function groupTitle(string $group): string
    {
        return $group === OpeningRule::EVERYTHING_ELSE ? 'Everything Else' : ucfirst($group);
    }

    public static function choiceLabel(OpeningChoiceKind $kind): string
    {
        return match ($kind) {
            OpeningChoiceKind::Preview         => 'Preview',
            OpeningChoiceKind::SubtitleManager => HelpDialog::EditSubtitles->title(),
            OpeningChoiceKind::DefaultApp      => 'Default App',
            OpeningChoiceKind::Ask             => 'Ask Each Time',
            OpeningChoiceKind::UserApp         => 'One of Your Apps',
        };
    }

    /** What a choice does, for its card in the dialog, with the dialog and the list it opens marked. */
    public static function choiceEffectHtml(OpeningChoiceKind $kind): string
    {
        return match ($kind) {
            OpeningChoiceKind::Preview         => 'Plays or shows the file in Tabularr.',
            OpeningChoiceKind::SubtitleManager => 'Opens the file in ' . OptionName::html('Edit Subtitles') . '.',
            OpeningChoiceKind::DefaultApp      => 'Opens the program this computer uses for that kind of file.',
            OpeningChoiceKind::Ask             => "Shows the computer's own list of programs.",
            OpeningChoiceKind::UserApp         => 'Opens a program named under ' . OptionName::html('Your Apps') . '.',
        };
    }

    /** What a browser opens instead. With no view chosen it offers the file as a download. */
    public static function browserLabel(?OpeningChoiceKind $fallback): string
    {
        return $fallback === null ? 'Download' : self::choiceLabel($fallback);
    }

    /** What a rule does, as the line its row shows. */
    public static function sentenceHtml(OpeningChoice $choice): string
    {
        $name = static fn(string $text): string => '<span class="option-name">' . ViewEscape::escape($text) . '</span>';
        $label = $name(self::choiceLabel($choice->kind));
        $opens = match ($choice->kind) {
            OpeningChoiceKind::Preview, OpeningChoiceKind::SubtitleManager => 'Opens in ' . $label . '.',
            OpeningChoiceKind::DefaultApp => 'Opens in the ' . $label . '.',
            OpeningChoiceKind::Ask => 'Opens the chosen app, with ' . $label . '.',
            OpeningChoiceKind::UserApp => 'Opens in ' . $name($choice->userAppName) . '.',
        };
        if ($choice->kind->isView()) {
            return $opens;
        }

        return $opens . ' A browser ' . ($choice->browserFallback === null ? 'offers ' : 'shows ')
            . $name(self::browserLabel($choice->browserFallback)) . '.';
    }

    /**
     * Why a rule opens nothing, or '' when it opens something.
     *
     * @param list<string> $extensions The extensions the rule opens.
     * @param list<array{extension: string, group: string}> $taken The extensions of its group that
     *     a rule above opens, each with that rule's group.
     */
    public static function nothingLeft(OpeningRule $rule, array $extensions, array $taken, bool $groupExists): string
    {
        if ($rule->isEverythingElse() || $extensions !== []) {
            return '';
        }
        if (!$groupExists) {
            return 'Opens nothing. The group ' . $rule->group . ' no longer exists.';
        }
        if ($taken === []) {
            return 'Opens nothing. The group ' . $rule->group . ' has no extensions.';
        }

        $groups = array_values(array_unique(array_column($taken, 'group')));
        $what = count($taken) > self::NAMED_EXTENSIONS
            ? 'all ' . CountFormatter::format(count($taken)) . ' of its extensions'
            : ListWords::joined(array_column($taken, 'extension'));

        return 'Opens nothing. The ' . ListWords::joined($groups)
            . (count($groups) === 1 ? ' rule above opens ' : ' rules above open ') . $what . '.';
    }
}
