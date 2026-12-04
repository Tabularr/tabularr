<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * One line of the setup checklist: a part of the setup, its state read from the settings, and
 * the page that holds it. `brief` is the short state the setup's rail shows for the line's
 * step once it is set, and `progress` the one it shows before, while the line is under way.
 * `made` is a sentence that names what the person made for the line, such as the connections
 * Settings lists, which the rail and Summary show while the line's step is not saved in Setup.
 * Each is empty when the line adds nothing there, and `made` is empty for a line that holds
 * only what Tabularr ships.
 */
final readonly class SetupLine
{
    public function __construct(
        public string $name,
        public SetupStep $step,
        public SetupMark $mark,
        public string $value,
        public string $detail,
        public AppDestination|SettingsDestination $destination,
        public string $section = '',
        public string $brief = '',
        public string $progress = '',
        /** @var array<string, int|string> What the page opens on, such as one run. */
        public array $query = [],
        public string $made = '',
    ) {}

    /** The name of the page that holds the line, which its button carries. */
    public function destinationLabel(): string
    {
        return $this->destination instanceof AppDestination
            ? $this->destination->shortLabel()
            : $this->destination->label();
    }

    public function destinationUrl(): string
    {
        return AppLink::url($this->destination, section: $this->section, query: $this->query);
    }
}
