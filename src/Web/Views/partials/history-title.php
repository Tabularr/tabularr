<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\Json;
use App\Web\Config\Icon;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TaskLogLink;
use App\Web\Presenters\ViewEscape;

/**
 * The body of the Title History dialog: what happened to one title and when, newest first.
 *
 * Each line is one sentence with who made the change and when. A merge or a split lists the
 * changes it made under "What came along". A line a task run wrote, such as a folder a library
 * scan found renamed or moved, offers View Log, which opens that run's log over the dialog. A merge whose other title is still merged into this
 * one offers Split Apart, which asks first, and a split a person made offers Merge Again. The
 * file changes are not repeated here: Show File Changes for This Title loads the Events list of
 * the title's folder in place, which reads every file the title holds, the merged ones included.
 * An action answers with this body drawn again in place. A title found before the Title History
 * began shows no first folder, and says since when its history is kept when nothing has changed
 * since then. See docs/MEDIA_IDENTITY.md "Title History".
 *
 * @param array{titleId: int, name: string, path: string, found: string, firstFolder: string, historySince: string, lines: list<array{id: int, when: string, sentence: string, who: string, details: list<string>, detailsLabel: string, split: int, mergeAgain: int, blocked: string, log: int}>}|null $model
 * @param string $notice A line saying what an action did, or why it did not.
 * @param StatusTone $tone The notice's tone: an error when an action failed, a warning when it was made
 *     but a step after it was not, such as the Scan & Update that reads the title again.
 */

/** @var array{titleId: int, name: string, path: string, found: string, firstFolder: string, historySince: string, lines: list<array{id: int, when: string, sentence: string, who: string, details: list<string>, detailsLabel: string, split: int, mergeAgain: int, blocked: string, log: int}>}|null $model */
$model = $model ?? null;
$notice = Cast::toString($notice ?? '');
$tone = ($tone ?? null) instanceof StatusTone ? $tone : StatusTone::Success;
?>
<?php if ($notice !== ''): ?>
    <?= InlineStatus::html($notice, $tone, attributes: ['tabindex' => '-1', 'autofocus' => 'autofocus']) ?>
<?php endif; ?>
<?php if ($model === null): ?>
    <?= EmptyState::html('This title has no history to show.', icon: Icon::History) ?>
<?php else: ?>
    <?php $titleId = $model['titleId']; ?>
    <div class="history-file-head">
        <div class="history-file-crumb">
            <i class="<?= Icon::History->classes() ?>" aria-hidden="true"></i>
            <span class="history-crumb-part history-crumb-part--current"><?= ViewEscape::name($model['name']) ?></span>
        </div>
        <div class="history-file-head-meta">
            <?php if ($model['firstFolder'] === ''): ?>
                <span>Found <?= ViewEscape::escape($model['found']) ?></span>
            <?php else: ?>
                <span>Found <?= ViewEscape::escape($model['found']) ?> in <?= ViewEscape::shownPath($model['firstFolder']) ?></span>
            <?php endif; ?>
        </div>
    </div>
    <?php if ($model['lines'] === []): ?>
        <?= EmptyState::html($model['historySince'] === ''
            ? 'Nothing has changed since Tabularr found this title.'
            : 'Tabularr keeps a title\'s history ' . $model['historySince'] . ', and nothing has changed since then.', icon: Icon::History) ?>
    <?php endif; ?>
    <div class="history-events">
        <?php foreach ($model['lines'] as $line): ?>
            <?php $grouped = $line['details'] !== []; ?>
            <?php if ($grouped): ?>
            <details class="history-event history-v--moved">
                <summary class="history-event-head">
            <?php else: ?>
            <div class="history-event history-v--moved">
                <div class="history-event-head">
            <?php endif; ?>
                    <span class="history-v-node"><i class="<?= Icon::History->classes() ?>" aria-hidden="true"></i></span>
                    <span class="history-event-body">
                        <span class="history-event-top"><span><?= OptionName::marked($line['sentence']) ?></span></span>
                        <span class="history-event-line">
                            <span class="history-event-name history-event-name--old"><?= ViewEscape::escape($line['who']) ?></span>
                            <?php if ($grouped): ?>
                                <span class="history-event-name history-event-name--old"><?= OptionName::marked($line['detailsLabel']) ?></span>
                            <?php endif; ?>
                        </span>
                    </span>
                    <span class="history-event-side">
                        <?php if ($line['split'] > 0): ?>
                            <button type="button" class="btn btn--xs"
                                    hx-post="/ui/title/<?= (int) $titleId ?>/split-apart"
                                    hx-vals="<?= ViewEscape::escape(Json::encodeValue(['merged_title_id' => $line['split']]) ?? '{}') ?>"
                                    hx-target="#history-modal-body" hx-swap="innerHTML"
                                    hx-confirm="The other title comes back as it was before the merge, with its tags, matches, and choices. The files stay with this title, because its folder holds them."
                                    data-confirm-title="Split Apart" data-confirm-ok="Split Apart">Split Apart</button>
                        <?php elseif ($line['blocked'] !== ''): ?>
                            <button type="button" class="btn btn--xs" disabled data-tooltip="<?= ViewEscape::escape($line['blocked']) ?>">Split Apart</button>
                        <?php endif; ?>
                        <?php if ($line['mergeAgain'] > 0): ?>
                            <button type="button" class="btn btn--xs"
                                    hx-post="/ui/title/<?= (int) $titleId ?>/merge-again"
                                    hx-vals="<?= ViewEscape::escape(Json::encodeValue(['other_title_id' => $line['mergeAgain']]) ?? '{}') ?>"
                                    hx-target="#history-modal-body" hx-swap="innerHTML"
                                    hx-confirm="The other title is merged into this one again, with its tags, matches, and choices."
                                    data-confirm-title="Merge Again" data-confirm-ok="Merge Again">Merge Again</button>
                        <?php endif; ?>
                        <?php if ($line['log'] > 0): ?>
                            <button type="button" class="btn btn--xs btn--quiet" <?= TaskLogLink::attributes($line['log'], stacked: true); ?>><?= Icon::ViewLog->html(); ?> View Log</button>
                        <?php endif; ?>
                        <span class="history-event-time"><?= ViewEscape::escape($line['when']) ?></span>
                        <?php if ($grouped): ?><i class="fa-solid fa-chevron-down history-event-chevron" aria-hidden="true"></i><?php endif; ?>
                    </span>
            <?php if ($grouped): ?>
                </summary>
                <ul class="history-event-files">
                    <?php foreach ($line['details'] as $detail): ?>
                        <li class="history-event-line"><?= OptionName::marked($detail) ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
            <?php else: ?>
                </div>
            </div>
            <?php endif; ?>
        <?php endforeach; ?>
    </div>
    <div class="history-events" id="history-title-files">
        <div class="history-events-foot">
            <button type="button" class="btn"
                    hx-get="/partials/history/folder/events?path=<?= rawurlencode($model['path']) ?>"
                    hx-target="#history-title-files" hx-swap="innerHTML">Show File Changes for This Title</button>
        </div>
    </div>
<?php endif; ?>
