<?php
declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\DateFormatter;
use App\Web\Config\SettingsDestination;
use App\Web\Controllers\ConnectionsController;
use App\Web\PlexProvider\PlexProviderStatusLine;
use App\Web\Presenters\AppLink;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The Last Asked row and the Left Out row, GET /partials/settings/plex-provider/status.
 *
 * Each line stands under its label, and what a person does next is on the right of its row: Add It
 * Manually, which opens the steps to add the address in Plex by hand, while Plex has not asked the
 * address or asks an old one, Show Recent Requests, which opens and closes the Recent Requests row
 * below and so shows in every state, and a key for each connection whose text is left out.
 *
 * @var list<PlexProviderStatusLine> $lines
 * @var list<array{text: string, connection: string, type?: string}> $leftOut
 * @var DateFormatter|null $dateFormatter
 */
/** @var list<PlexProviderStatusLine> $lines */
$lines = $lines ?? [];
/** @var list<array{text: string, connection: string, type?: string}> $leftOut */
$leftOut = $leftOut ?? [];
/** @var DateFormatter|null $dateFormatter */
$dateFormatter = $dateFormatter ?? null;
$steps = array_any($lines, static fn(PlexProviderStatusLine $status): bool => $status->steps);
?>
<div class="settings-row" data-setting-key="plex_provider.last_asked" data-setting-section="plex-provider">
    <div class="settings-row-key">
        <strong>Last Asked</strong>
        <?php foreach ($lines as $status): ?>
            <?= InlineStatus::html(strtr($status->text, [PlexProviderStatusLine::TIME => $dateFormatter?->absolute($status->time) ?? '']), $status->tone, small: true) ?>
        <?php endforeach; ?>
    </div>
    <div class="settings-row-value settings-row-value--stack">
        <?php if ($steps): ?>
            <button type="button" class="btn" data-action="plex-provider.steps">Add It Manually</button>
        <?php endif; ?>
        <button type="button" class="btn" data-action="plex-provider.requests" aria-controls="plex-provider-requests" aria-expanded="false">Show Recent Requests</button>
    </div>
</div>
<?php if ($leftOut !== []): ?>
    <div class="settings-row">
        <div class="settings-row-key">
            <strong>Left Out</strong>
            <?php foreach ($leftOut as $left): ?>
                <?= InlineStatus::html($left['text'], StatusTone::Warning, small: true) ?>
            <?php endforeach; ?>
        </div>
        <div class="settings-row-value">
            <?php foreach ($leftOut as $left):
                if ($left['connection'] === '') {
                    continue;
                }
                $label = ConnectionTypeCatalog::label($left['type'] ?? ''); ?>
                <a class="btn" href="<?= ViewEscape::escape(AppLink::url(SettingsDestination::Connections, query: [ConnectionsController::OPEN_PARAMETER => $left['connection']])) ?>"
                   data-tooltip="<?= ViewEscape::escape('Opens the ' . ($label !== '' ? $label . ' ' : '') . 'connection') ?>">Add a Key</a>
            <?php endforeach; ?>
        </div>
    </div>
<?php endif; ?>
