<?php

declare(strict_types=1);

namespace App\Library\Cleanup;

/** The two ways a held removal of libraries ends in the app. */
enum HeldAnswer: string
{
    /** The held libraries leave the tables, and config.json's are used. */
    case Remove = 'remove';

    /** The held libraries stay, and config.json takes them in place of its own. */
    case Keep = 'keep';

    /** The name of the answer's button. */
    public function label(): string
    {
        return match ($this) {
            self::Remove => 'Remove Held Libraries',
            self::Keep   => 'Keep Held Libraries',
        };
    }

    /**
     * The case this answer is for, as the words that follow its button's name, so a person who
     * meets the hold knows which button fits what happened to config.json.
     *
     * Keep says that config.json takes the libraries of the database in place of its own, because
     * it writes the tables' whole list, so a library that config.json alone names leaves it, and
     * not only the libraries on hold go back into it. It names no Settings page, because the
     * Libraries page refuses every save while the libraries are on hold.
     */
    public function condition(): string
    {
        return match ($this) {
            self::Remove => 'when the libraries were taken out of config.json on purpose',
            self::Keep   => "when config.json is wrong, as it can be after a restore, and config.json then takes the libraries in Tabularr's database in place of its own",
        };
    }

    /**
     * What the button does, as the words of its tooltip, short enough for a hover. The case each
     * button is for stands in the help beside the two, from {@see when()}.
     */
    public function does(): string
    {
        return match ($this) {
            self::Remove => 'Removes the held libraries from Tabularr, because config.json no longer names them.',
            self::Keep   => "Keeps the held libraries, and config.json takes Tabularr's libraries in place of its own.",
        };
    }

    /** The button's name and the case it is for, as plain words for the help beside the buttons or a health message. */
    public function when(): string
    {
        return $this->label() . ' ' . $this->condition();
    }

    /** Both answers with their cases, as one sentence that tells a person which button to press. */
    public static function choice(): string
    {
        return 'Press ' . self::Remove->when() . ', or press ' . self::Keep->when() . '.';
    }
}
