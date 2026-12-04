<?php

declare(strict_types=1);

namespace App\Web\Help;

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;

/**
 * The topics a help page claims in its `help` header: a page of the app, a dialog, a subject or a task.
 *
 * A page topic is `page:` and the id `site/data/app-names.json` lists the page under, such as
 * `page:Settings.Libraries`. A dialog topic is `HelpDialog::topic()` and a subject topic
 * `HelpSubject::topic()`, and a task topic is `task:` and the task's key, which `task()` builds.
 * The header may add a heading anchor after `#`, where the help panel opens. See
 * docs/HELP_PAGES.md.
 */
final class HelpTopic
{
    public const string PAGE_KIND = 'page';

    public const string TASK_KIND = 'task';

    /** The Media Table's page id. It is the app's root page, so no destination names it. */
    public const string MEDIA_TABLE = 'MediaTable';

    public const string MEDIA_TABLE_LABEL = 'Media Table';

    /** The Media Table's icon, the one Settings → Media Table and the shortcut list draw. */
    public const Icon MEDIA_TABLE_ICON = Icon::MediaTablePage;

    /**
     * A topic with an optional anchor, as a `help` header writes it.
     *
     * `Site\Content\ContentChecker::HELP_TOPIC` holds the same pattern, because the site names
     * no `App\` class, and `HelpPanelTest` holds the two equal. An entry the checker accepts is
     * then one this class reads, so a page never claims a topic that draws nothing.
     */
    public const string PATTERN = '/^(page|dialog|subject|task):([A-Za-z0-9][A-Za-z0-9._-]*)(?:#([A-Za-z0-9_-]+))?$/';

    /**
     * The id of a page, `Settings` for the settings index and `Settings.<Case>` for a settings page.
     */
    public static function pageId(SettingsDestination|AppDestination $destination): string
    {
        if ($destination instanceof AppDestination) {
            return $destination->name;
        }

        return $destination === SettingsDestination::Index ? 'Settings' : 'Settings.' . $destination->name;
    }

    /** The topic of a page of the app, such as `page:Settings.Libraries`. */
    public static function page(SettingsDestination|AppDestination $destination): string
    {
        return self::PAGE_KIND . ':' . self::pageId($destination);
    }

    /** The topic of a built-in task's manual page, such as `task:5b39c7e4`. */
    public static function task(string $key): string
    {
        return self::TASK_KIND . ':' . $key;
    }

    public static function mediaTable(): string
    {
        return self::PAGE_KIND . ':' . self::MEDIA_TABLE;
    }

    /**
     * The topic of the page the layout marks, such as `libraries`, or empty for a page with none.
     */
    public static function ofPage(string $activeNav): string
    {
        if ($activeNav === 'media-table') {
            return self::mediaTable();
        }
        foreach ([...AppDestination::cases(), ...SettingsDestination::pages()] as $destination) {
            if ($destination->pageId() === $activeNav) {
                return self::page($destination);
            }
        }

        return '';
    }

    /**
     * The pages whose help the top bar's button opens, by page id, each with the name a reader knows it by.
     *
     * They are the Media Table, every settings page, and every page `AppDestination` names. A page topic
     * may name only these, because the settings index redirects to General.
     *
     * @return array<string, string>
     */
    public static function buttonPages(): array
    {
        $pages = [self::MEDIA_TABLE => self::MEDIA_TABLE_LABEL];
        foreach (SettingsDestination::cases() as $destination) {
            if ($destination !== SettingsDestination::Index) {
                $pages[self::pageId($destination)] = AppLink::text($destination);
            }
        }

        foreach (AppDestination::cases() as $destination) {
            $pages[self::pageId($destination)] = $destination->label();
        }

        return $pages;
    }

    /**
     * A header entry split into its topic and its anchor, or null for an entry of another shape.
     *
     * @return array{topic: string, anchor: string}|null
     */
    public static function parse(string $entry): ?array
    {
        if (preg_match(self::PATTERN, $entry, $match) !== 1) {
            return null;
        }

        return ['topic' => $match[1] . ':' . $match[2], 'anchor' => $match[3] ?? ''];
    }
}
