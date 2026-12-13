<?php

declare(strict_types=1);

namespace App\Web\Presenters;

use App\Config\Model\Library;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\ListWords;
use App\Core\Utils\SettingsPath;
use App\Library\Cleanup\HeldAnswer;
use App\Library\Cleanup\HeldRemoval;

/**
 * The words of a held removal of libraries, for Settings, Status and Restore Complete, and for the
 * two confirms its answers ask.
 */
final readonly class HeldLibrariesPanel
{
    /**
     * @param HeldRemoval|null $removal the state the answers act on, or null when none can be given
     * @param string $problem why none can be given
     */
    public function __construct(
        public ?HeldRemoval $removal,
        public string       $problem = '',
    ) {}

    /** What is on hold and what config.json has in its place. */
    public static function state(HeldRemoval $removal): string
    {
        return sprintf(
            'On hold: %s, with %s. config.json names %s.',
            ListWords::joined($removal->held),
            self::files($removal),
            $removal->replaced === [] ? 'nothing in their place' : ListWords::joined($removal->replaced) . ' in their place',
        );
    }

    /**
     * Both answers with the case each is for, as one sentence with each button's name marked, for
     * Restore Complete, which shows the sentence beside the two buttons as a short text of a view.
     */
    public static function choiceHtml(): string
    {
        $answer = static fn(HeldAnswer $answer): string => OptionName::html($answer->label()) . ' ' . ViewEscape::escape($answer->condition());

        return 'Press ' . $answer(HeldAnswer::Remove) . ', or press ' . $answer(HeldAnswer::Keep) . '.';
    }

    /** The question Remove asks. */
    public static function removeQuestion(HeldRemoval $removal): string
    {
        return sprintf('This removes %s from Tabularr and takes %s out of the Media Table.', ListWords::joined($removal->held), self::files($removal));
    }

    /** What stays, and what the app uses from then on. */
    public static function removeDetail(HeldRemoval $removal): string
    {
        $names = array_values(array_map(
            static fn(Library $library): string => $library->name,
            array_filter($removal->configured, static fn(Library $library): bool => !$library->isWorkFolder()),
        ));

        return 'Titles, file history, and tags stay, and no file on disk is touched. '
            . ($names === []
                ? 'config.json names no library, so Tabularr is left with none.'
                : 'Tabularr then uses the libraries in config.json: ' . ListWords::joined($names) . '.');
    }

    /** The box that has to be checked before Remove goes on. */
    public static function removeAcknowledgment(HeldRemoval $removal): string
    {
        return count($removal->held) === 1 ? 'Remove it with its ' . self::files($removal) : 'Remove them with their ' . self::files($removal);
    }

    /** The question Keep asks, which names what config.json loses. */
    public static function keepQuestion(HeldRemoval $removal): string
    {
        return sprintf(
            'This keeps %s and writes %s to config.json%s.',
            ListWords::joined($removal->held),
            count($removal->held) === 1 ? 'it' : 'them',
            $removal->replaced === [] ? '' : ' in place of ' . ListWords::joined($removal->replaced),
        );
    }

    /** What a kept path starts with, because the backup's tables do not hold it. */
    public static function keepDetail(HeldRemoval $removal): string
    {
        return 'No file leaves the Media Table, and no file on disk is touched.' . ($removal->unnamed === [] ? '' : sprintf(
            ' %s config.json does not name %s with Monitoring off, Access at Read Only, and the other choices at their defaults, so check %s in ' . SettingsPath::Libraries->value . '.',
            count($removal->unnamed) === 1 ? 'The folder' : 'The ' . CountFormatter::format(count($removal->unnamed)) . ' folders',
            count($removal->unnamed) === 1 ? 'starts' : 'start',
            count($removal->unnamed) === 1 ? 'it' : 'them',
        ));
    }

    private static function files(HeldRemoval $removal): string
    {
        return CountFormatter::withNoun($removal->files, 'file', 'files');
    }
}
