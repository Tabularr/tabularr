<?php

declare(strict_types=1);

namespace App\Web\Models;

use App\Config\SettingsRegistry;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * One registered setting as the global settings search knows it.
 *
 * Every field is a fact about where the setting lives and what it is called, and none of
 * them is a rendered line. The stored value is deliberately absent, because the index is
 * built once from the view sources and outlives any one request, while a value changes
 * whenever somebody saves. The popover's view pairs an entry with the value the
 * controller read for it.
 */
final readonly class SettingsSearchEntry
{
    public function __construct(
        /**
         * The registry key a control on the page posts, the key a row, a section, or a button
         * declares with `data-setting-key`, or the id of a section that is an entry of its own.
         */
        public string $key,
        /** The settings page's slug, which is also its view filename and its URL segment. */
        public string $page,
        /** The page's own `<h1>`, read from the view. */
        public string $pageTitle,
        /** The page's FontAwesome classes, as the settings sidebar draws them. */
        public string $pageIcon,
        /** The section's element id, empty on a page whose rows sit in no section. */
        public string $section,
        /** The section's title from `$shellSections`, empty when the section has no entry. */
        public string $sectionTitle,
        /** The row's label, which is the `<strong>` in its `.settings-row-key`. */
        public string $label,
        /** The row's description, empty when the row carries none. */
        public string $description,
        /** The unit inside the row's number field, such as `paths`, empty when there is none. */
        public string $unit,
        /**
         * Other words a reader types for this setting, from {@see \App\Web\Config\SettingsSearchKeywords}.
         *
         * @var list<string>
         */
        public array $keywords = [],
        /**
         * The label the row's choice shows for each value it offers, read from the options the
         * view writes out, so the search names a stored value as the page does.
         *
         * @var array<string, string>
         */
        public array $options = [],
    ) {}

    /**
     * Whether the key is a registered setting with a stored value. A section, an action, and a
     * shortcut are reached by a key too, and store nothing.
     */
    public function isStored(): bool
    {
        return isset(SettingsRegistry::SETTING_DEFAULTS[$this->key]);
    }

    /** The page's URL, which every settings page spells as its slug under `/settings`. */
    public function pageUrl(): string
    {
        return AppLink::url(SettingsDestination::from($this->page));
    }

    /**
     * Where opening this hit lands, which is the section when the page has one and the top
     * of the page otherwise.
     *
     * The row itself is reached by the fragment's `key` parameter rather than by an id,
     * because a row carries no id and giving 152 of them one would be a second spelling of
     * the key the control already posts.
     */
    public function targetUrl(): string
    {
        return AppLink::url(SettingsDestination::from($this->page), setting: $this->key, section: $this->section);
    }
}
