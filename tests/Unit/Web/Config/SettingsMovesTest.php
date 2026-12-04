<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Config;

use App\Web\Config\SettingsMoves;
use App\Web\Services\SettingsSearchIndex;
use PHPUnit\Framework\TestCase;

/** An address that names a settings section or a setting where it was arrives where it is. */
final class SettingsMovesTest extends TestCase
{
    private const string VIEWS = __DIR__ . '/../../../../src/Web/Views';

    public function testEveryMoveLeadsToASectionItsPageRenders(): void
    {
        foreach (SettingsMoves::map() as $from => $to) {
            self::assertSame(1, preg_match('~^/settings/([a-z-]+)(?:\?setting=([^#]+))?#([a-z-]+)$~', $to, $parts), $to);
            $page = $parts[1] ?? '';
            $sources = (string) file_get_contents(self::VIEWS . "/pages/settings/{$page}.php");
            foreach ([$page, 'schedules'] as $folder) {
                foreach (glob(self::VIEWS . "/partials/settings/{$folder}/*.php") ?: [] as $partial) {
                    $sources .= file_get_contents($partial);
                }
            }
            self::assertStringContainsString('id="' . ($parts[3] ?? '') . '"', $sources, "{$from} leads to {$to}.");
            self::assertArrayNotHasKey($to, SettingsMoves::map(), 'A move ends where it leads.');
            // app/settings-moves looks a setting up by its page and key alone, so a move that
            // leads to the same page and key would send the page to itself again and again.
            self::assertArrayNotHasKey(explode('#', $to)[0], SettingsMoves::map(), "{$from} leads to itself.");
        }
    }

    /**
     * The Scheduler section moved from Schedules to System Schedules, and then to Tasks, where Save
     * stores its two settings, so an address of either older page arrives on Tasks.
     */
    public function testTheSchedulerSectionAndItsSettingsLeadToTheTasksPage(): void
    {
        $map = SettingsMoves::map();

        foreach (['schedules', 'system-schedules'] as $page) {
            self::assertSame('/settings/tasks#scheduler', $map["/settings/{$page}#scheduler"] ?? null, $page);
            foreach (['schedules.minimum_interval_minutes', 'schedules.run_missed_on_startup'] as $key) {
                self::assertSame("/settings/tasks?setting={$key}#scheduler", $map["/settings/{$page}?setting={$key}"] ?? null, "{$page} {$key}");
            }
        }
    }

    /** A move of a registered setting leads to the page that shows it now. */
    public function testEveryMovedSettingIsOnThePageItLeadsTo(): void
    {
        $pages = [];
        foreach (new SettingsSearchIndex(self::VIEWS)->entries() as $entry) {
            $pages[$entry->key][] = $entry->page;
        }
        foreach (SettingsMoves::map() as $from => $to) {
            if (preg_match('~^/settings/([a-z-]+)\?setting=([^#]+)~', $to, $parts) !== 1 || !isset($pages[$parts[2]])) {
                continue;
            }
            self::assertContains($parts[1], $pages[$parts[2]], "{$from} leads to {$to}.");
        }
    }

    /** A move of a registered setting leads to the section that holds it, not only to its page. */
    public function testEveryMovedSettingLeadsToItsOwnSection(): void
    {
        $sections = [];
        foreach (new SettingsSearchIndex(self::VIEWS)->entries() as $entry) {
            $sections[$entry->page . ' ' . $entry->key] = $entry->section;
        }
        foreach (SettingsMoves::map() as $from => $to) {
            if (preg_match('~^/settings/([a-z-]+)\?setting=([^#]+)#([a-z-]+)$~', $to, $parts) !== 1 || !isset($sections[$parts[1] . ' ' . $parts[2]])) {
                continue;
            }
            self::assertSame($sections[$parts[1] . ' ' . $parts[2]], $parts[3], "{$from} leads to {$to}.");
        }
    }

    /**
     * Movie Matching, Series Matching, Match Titles by Name, and the two switches of Wrong Match
     * in Media Server stand in the Title Matching section of the Metadata page, where the settings
     * search finds them, and an address of the sections they stood in before arrives there.
     */
    public function testTheMatchingSettingsLeadToTheTitleMatchingSection(): void
    {
        $map = SettingsMoves::map();

        self::assertSame('/settings/metadata#title-matching', $map['/settings/metadata#wrong-episodes'] ?? null);
        self::assertSame('/settings/metadata#title-matching', $map['/settings/connections#wrong-episodes'] ?? null);
        self::assertSame('/settings/metadata?setting=metadata.required_movie_providers#title-matching', $map['/settings/connections?setting=metadata.required_movie_providers'] ?? null);
        $sections = [];
        foreach (new SettingsSearchIndex(self::VIEWS)->entries() as $entry) {
            $sections[$entry->page . ' ' . $entry->key] = $entry->section;
        }
        foreach (['metadata.match_titles', 'metadata.required_movie_providers', 'metadata.required_series_providers', 'episode_guard.another_episode', 'episode_guard.not_matched'] as $key) {
            self::assertSame('title-matching', $sections["metadata {$key}"] ?? null, $key);
        }
    }
}
