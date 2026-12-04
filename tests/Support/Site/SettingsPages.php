<?php

declare(strict_types=1);

namespace Tests\Support\Site;

use Site\Content\AppNames;
use Site\Content\ContentScanner;

/**
 * Holds the manual's Settings group to one page per settings page of the app, each claiming
 * that settings page's help topic.
 *
 * A settings page is a `help_pages` id of the names file that starts with `Settings.`. Its
 * page in `manual/settings/` claims `page:<id>` in its `help` header and lists it in its
 * `covers`, so the page's help button and F1 open it and a change to the page asks for it. No
 * other page claims a settings page's topic, and no page of the group claims two.
 */
final readonly class SettingsPages
{
    /** The manual's Settings group, as a path under the content folder. */
    public const string GROUP = 'manual/settings';

    /** The help topic kind of a page with a help button. */
    private const string TOPIC = 'page:';

    /** The id prefix of a settings page. */
    private const string PREFIX = 'Settings.';

    public function __construct(
        private string $contentDir,
        private AppNames $names,
    ) {}

    /**
     * Every problem with the Settings group, where every settings page has its page.
     *
     * @return list<string>
     */
    public function check(): array
    {
        $scan     = (new ContentScanner($this->contentDir))->scan();
        $ids      = $this->settingsPageIds();
        $problems = [];
        $claimed  = [];
        foreach (array_keys($scan['covers']) as $file) {
            $topics  = self::settingsTopics($scan['help'][$file] ?? []);
            $inGroup = self::inGroup($file);
            if (!$inGroup) {
                foreach ($topics as $id) {
                    $problems[] = sprintf('%s claims the help topic %s%s, and a settings page opens its page in %s', $file, self::TOPIC, $id, self::GROUP);
                }
                continue;
            }
            if ($topics === []) {
                $problems[] = sprintf('%s claims no settings page, and each page of %s is the help of one', $file, self::GROUP);
                continue;
            }
            if (count($topics) > 1) {
                $problems[] = sprintf('%s claims %d settings pages, and a page of %s claims one', $file, count($topics), self::GROUP);
                continue;
            }
            $id = $topics[0];
            if (!in_array($id, $ids, true)) {
                $problems[] = sprintf('%s claims %s%s, which no settings page has', $file, self::TOPIC, $id);
                continue;
            }
            if (isset($claimed[$id])) {
                $problems[] = sprintf('%s claims %s%s, which %s already claims', $file, self::TOPIC, $id, $claimed[$id]);
                continue;
            }
            $claimed[$id] = $file;
            if (!in_array(self::TOPIC . $id, $scan['covers'][$file], true)) {
                $problems[] = sprintf('%s does not cover %s%s, the settings page it claims', $file, self::TOPIC, $id);
            }
        }

        foreach ($ids as $id) {
            if (!isset($claimed[$id])) {
                $problems[] = sprintf('%s%s has no page in %s that claims it', self::TOPIC, $id, self::GROUP);
            }
        }

        return $problems;
    }

    /**
     * The id of every settings page with a help button.
     *
     * @return list<string>
     */
    public function settingsPageIds(): array
    {
        return array_values(array_filter(
            $this->names->helpPageIds(),
            static fn(string $id): bool => str_starts_with($id, self::PREFIX),
        ));
    }

    /** Whether a content file sits directly in the Settings group's folder. */
    private static function inGroup(string $file): bool
    {
        return dirname($file) === self::GROUP;
    }

    /**
     * The settings page ids a help header claims, without their anchors.
     *
     * @param list<string> $entries
     * @return list<string>
     */
    private static function settingsTopics(array $entries): array
    {
        $ids = [];
        foreach ($entries as $entry) {
            $topic = explode('#', $entry, 2)[0];
            if (str_starts_with($topic, self::TOPIC . self::PREFIX)) {
                $ids[] = substr($topic, strlen(self::TOPIC));
            }
        }

        return array_values(array_unique($ids));
    }
}
