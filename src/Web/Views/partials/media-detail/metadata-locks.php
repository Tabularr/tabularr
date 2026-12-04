<?php

declare(strict_types=1);

use App\Core\Utils\DateFormatter;
use App\MediaServer\MetadataLocks\TitleLocks;
use App\Web\Config\Icon;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\TitleLockText;
use App\Web\Presenters\ViewEscape;

/**
 * What the app locked of a title on one kind of media server, under that source on the Sources tab.
 *
 * @var int $titleId
 * @var string $source The media server type.
 * @var list<TitleLocks> $locks One for each server of it that has any.
 * @var string $notice What Unlock did, '' when it did not run.
 * @var bool $failed Whether it failed.
 * @var DateFormatter|null $dateFormatter
 */

$dateFormatter = $dateFormatter ?? null;
$several = count($locks) > 1;
?>
<div class="media-detail__locks">
    <?php foreach ($locks as $index => $of): ?>
        <?php $sentence = TitleLockText::sentence($of, $dateFormatter?->dateAndTime($of->lockedAt)['date'] ?? ''); ?>
        <div class="media-detail__lock-line">
            <?= InlineStatus::html($several ? $of->connection . ': ' . $sentence : $sentence, StatusTone::Neutral, small: true, icon: Icon::MetadataLock) ?>
            <?php if ($index === 0): ?>
                <button type="button" class="btn btn--link btn--xs" hx-post="/ui/title/<?= (int) $titleId ?>/metadata-locks/unlock?source=<?= ViewEscape::escape(rawurlencode($source)) ?>"
                        hx-target="closest .media-detail__locks" hx-swap="outerHTML"
                        hx-confirm="Only the locks Tabularr set are taken away. The text stays until Plex's next refresh."
                        data-confirm-title="Unlock Titles and Summaries in Plex" data-confirm-ok="Unlock" data-confirm-cancel="Cancel">Unlock</button>
            <?php endif; ?>
        </div>
    <?php endforeach; ?>
    <?php if ($notice !== ''): ?>
        <?= InlineStatus::html($notice, $failed ? StatusTone::Error : StatusTone::Success, small: true, attributes: ['role' => 'status']) ?>
    <?php endif; ?>
</div>
