<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\ViewEscape;
use App\Web\Services\SettingsSearchIndex;

/**
 * The global settings search results, grouped by the page each setting lives on.
 *
 * A row is a real link to its page, so a click, a middle click and Enter with nothing
 * running all reach the setting. `app/settings-search` adds the highlight the page shows on
 * arrival and the arrow-key movement, and it reads `data-setting-key` to know which row to
 * mark once the page has loaded.
 *
 * @var string $query The text searched for, shown back when nothing matches it.
 * @var list<array{page: string, title: string, icon: string, url: string,
 *     entries: list<\App\Web\Models\SettingsSearchEntry>}> $groups
 *     The hits, best page first, each page's rows in rank order.
 * @var array<string, string> $summaries One value summary per matched key, keyed by key.
 */

/** @var list<array{page: string, title: string, icon: string, url: string, entries: list<\App\Web\Models\SettingsSearchEntry>}> $groups */
$groups = is_array($groups ?? null) ? $groups : [];
/** @var array<string, string> $summaries */
$summaries = is_array($summaries ?? null) ? $summaries : [];
$query = Cast::toString($query ?? '');
?>
<?php if ($groups === []): ?>
    <?= EmptyState::line(SettingsSearchIndex::terms($query) === []
        ? 'Type at least ' . SettingsSearchIndex::MIN_QUERY_LENGTH . ' characters to search every setting by name, section, or key.'
        : 'No setting matches “' . $query . '”.') ?>
<?php else: ?>
    <?php foreach ($groups as $group): ?>
        <?php // A group, so the rows stay options of the list they are nested inside.?>
        <div class="settings-search-group" role="group" aria-label="<?= ViewEscape::escape($group['title']) ?>">
            <div class="settings-search-page" aria-hidden="true">
                <i class="<?= ViewEscape::escape($group['icon']) ?>" aria-hidden="true"></i>
                <span><?= ViewEscape::escape($group['title']) ?></span>
            </div>
            <?php foreach ($group['entries'] as $entry): ?>
                <a class="settings-search-row" role="option" aria-selected="false"
                   href="<?= ViewEscape::escape($entry->targetUrl()) ?>"
                   data-setting-key="<?= ViewEscape::escape($entry->key) ?>"<?= $entry->isStored() ? ' data-tooltip="' . ViewEscape::escape($entry->key) . '"' : '' ?>>
                    <span class="settings-search-label"><?= ViewEscape::escape($entry->label) ?></span>
                    <?php if ($entry->sectionTitle !== ''): ?>
                        <span class="settings-search-place"><?= ViewEscape::escape($entry->sectionTitle) ?></span>
                    <?php endif; ?>
                    <span class="settings-search-value"><?= ViewEscape::escape($summaries[$entry->key] ?? '') ?></span>
                </a>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>
<?php endif; ?>
