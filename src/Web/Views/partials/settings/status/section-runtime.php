<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The Runtime section of Settings → Status: the stack this install runs on, as facts.
 *
 * PHP and SQLite change only when someone upgrades the runtime, so those rows are worth
 * having in the visual baseline and carry no marker. The data root is a path that
 * differs per install and does.
 *
 * Expects from pages/settings/status.php: `$showHostPath`, `$sectionHead`,
 * `$phpVersion`, `$phpSapi`, `$sqliteVersion`, `$os`, `$dataRoot` and `$visitorRelay`.
 */

/** @var callable(string): string $showHostPath */
/** @var callable(string, string=): string $sectionHead */
$phpVersion = Cast::toString($phpVersion ?? '');
$phpSapi = Cast::toString($phpSapi ?? '');
$sqliteVersion = Cast::toString($sqliteVersion ?? '');
$os = Cast::toString($os ?? '');
$dataRoot = Cast::toString($dataRoot ?? '');
$visitorRelay = Cast::toString($visitorRelay ?? '');
?>
<section class="settings-section" id="runtime">
    <?= $sectionHead('runtime') ?>
    <div class="card">
        <dl class="settings-facts">
            <div class="settings-fact">
                <dt class="settings-fact-key">PHP</dt>
                <dd class="settings-fact-value"><code><?= ViewEscape::escape($phpVersion !== '' ? $phpVersion : '—') ?></code> <span class="settings-fact-caption"><?= ViewEscape::escape($phpSapi) ?></span></dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">SQLite</dt>
                <dd class="settings-fact-value"><code><?= ViewEscape::escape($sqliteVersion !== '' ? $sqliteVersion : '—') ?></code></dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">Operating system</dt>
                <dd class="settings-fact-value"><code><?= ViewEscape::escape($os !== '' ? $os : '—') ?></code></dd>
            </div>
            <div class="settings-fact">
                <dt class="settings-fact-key">Data root</dt>
                <dd class="settings-fact-value"><code data-visual-nondeterministic="text"><?= ViewEscape::escape($dataRoot !== '' ? $showHostPath($dataRoot) : '—') ?></code></dd>
            </div>
            <?php if ($visitorRelay !== ''): ?>
                <div class="settings-fact" id="status-relayed-visitors">
                    <dt class="settings-fact-key">Visitors</dt>
                    <dd class="settings-fact-value">Tabularr cannot tell visitors apart here, because <?= ViewEscape::escape($visitorRelay) ?> gives every one of them the same address. A password is what protects it.</dd>
                </div>
            <?php endif; ?>
        </dl>
    </div>
</section>
