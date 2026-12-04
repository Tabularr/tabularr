<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\ModalChrome;

/**
 * Fixture for UiCapitalizationTest. Each name shape appears once in sentence case and the chip
 * once in title case, so every walk is proved against a known failure.
 */
$version = '1.0';
$sections = ['storage' => ['title' => 'Backup settings', 'icon' => 'fa-archive', 'description' => '']];
$menu = [['value' => 'run', 'label' => 'Run now', 'icon' => Icon::RunTask->classes()]];
$actionsHtml = '<button type="button" class="btn btn--sm">' . Icon::AddItem->html() . ' New rule</button>';
$isNew = isset($_GET['new']);
$modes = [['value' => 'fit', 'label' => 'Fit to row']];
$app = 'Plex';
$segOptions = ['pull' => 'Pull from ' . $app, 'both' => 'Both ways'];
$fieldHtml = '<label for="b">Retention count</label>';
$facts = [['label' => 'Quality profile', 'value' => $version], ['label' => $app . ' Title', 'valueHtml' => $version]];
?>
<?= ModalChrome::title($isNew ? 'New Group' : 'Edit group', id: 'fixture-branch') ?>
<button type="button" class="btn"><?= Icon::Save->html('button-icon') ?> Save preset</button>
<a class="btn btn--ghost" href="/x">View staged files</a>
<?= ModalChrome::title('Export configuration', id: 'fixture-title') ?>
<h2 class="section">Startup errors <span class="section-hint">Hints are not part of the name</span></h2>
<table><tr><th>Last run</th></tr></table>
<a role="tab" href="#a">Run info</a>
<div class="menu" role="menu"><div class="menu-heading">Tree view</div>
<div class="menu-item" data-action="x">Open task log</div></div>
<details><summary class="btn btn--sm">Add filter</summary></details>
<details><summary>Earlier results <span class="option-fold-meta">3 options</span></summary></details>
<button type="button" class="btn" data-confirm-title="Restore backup" data-confirm-ok="Restore backup">Restore</button>

<label for="a">Backup directory</label>
<select><option>Every hour</option></select>
<button type="button" class="segmented-control__item" aria-pressed="true">Outside libraries</button>
<button type="button" role="radio" aria-checked="true">Keep both files</button>
<span class="modal-form-label" id="keep-label">Tracks to keep</span>
<div class="settings-row"><div class="settings-row-key"><strong>Slim table scrollbars</strong><span class="settings-row-desc">Thin bars.</span></div></div>
<button type="button" class="chip" data-action="y">Needs A Look</button>
