<?php

declare(strict_types=1);

use App\Core\Diagnostics\AppMemorySnapshot;
use App\Core\Diagnostics\MemoryComponent;
use App\Core\Diagnostics\MemoryComponentKind;
use App\Core\Diagnostics\MemoryComposition;
use App\Core\Diagnostics\MemoryMetric;
use App\Core\Diagnostics\ProcessRole;
use App\Core\Utils\ByteFormatter;
use App\Core\Utils\Cast;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\Progress;
use App\Web\Presenters\ProgressTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The memory widget's detail panel.
 *
 * Returned by `GET /partials/mem-widget-panel` and swapped into `#mem-panel`
 * through `hx-swap="innerHTML"`. Includes an OOB update for the collapsed
 * summary text (`#mem-summary`).
 *
 * The headline is the app's total across every one of its processes, because that
 * is what the collapsed widget claims to show. The per-process breakdown below it
 * is the point of opening the panel: a task worker at 900 MB and a web tier at
 * 90 MB are two different problems, and a single number cannot tell them apart.
 *
 * The `$developmentMode` split turns on whether the reader can act on what it shows.
 * Process names and sizes, the breakdown of where a process's memory went, and the
 * release button all answer that, so they stay. PIDs, the PHP-arena bar, and the PHP,
 * SQLite and worker-mode table are numbers for someone reading the source, so they
 * render only when config.json's `development_mode` is on. Longer explanations stay in
 * source comments in both modes.
 *
 * The trim applies to both states of `general.memory_breakdown`. With it on, the
 * component table keeps its labels, sizes and shares and loses its per-component
 * explanations. With it off, the panel is the total, the process table and the release
 * controls. Nothing that is hidden is a number about the library.
 *
 * Variables injected by the controller:
 *
 * @param AppMemorySnapshot $snapshot App-wide reading (total + per-process rows).
 * @param MemoryComposition|null $composition Web-process breakdown, or null when the
 *        `general.memory_breakdown` preference is off (its default) or when there is
 *        no OS process figure to apportion.
 * @param bool $breakdown_on Whether the preference is on, so "off" and "on but not
 *        available on this platform" can render differently.
 * @param ByteFormatter $byteFormatter Single byte-size authority.
 * @param string $php_version PHP version string.
 * @param string $sqlite_version SQLite version string.
 * @param bool $worker_mode Whether FrankenPHP worker mode is active.
 * @param bool $auto_release_enabled `memory.auto_release_enabled`, the same knob as
 *        Settings → General, rendered here as a toggle next to the release button so
 *        the panel does not have to explain that release is also automatic.
 * @param int $auto_release_idle_minutes Idle window for the toggle's title tooltip. It is
 *        counted from the last request the web tier served, not from the last tab closing.
 * @param bool $developmentMode Template global (WebRuntimeBootstrapper::beginRequest),
 *        not a per-render variable. layout.php reads the same one for the sidebar's
 *        Developer entry, so the two surfaces cannot disagree about what this install is.
 */


// Defaults for variables injected by the controller, for static analysis only. The
// controller overrides these before the partial is rendered.
$php_version = Cast::toString($php_version ?? PHP_VERSION);
$sqlite_version = Cast::toString($sqlite_version ?? 'unknown');
$worker_mode = (bool) ($worker_mode ?? false);
$auto_release_enabled = (bool) ($auto_release_enabled ?? false);
$auto_release_idle_minutes = Cast::toInt($auto_release_idle_minutes ?? 0);

/** @var AppMemorySnapshot $snapshot */
/** @var ByteFormatter $byteFormatter */
$composition = ($composition ?? null) instanceof MemoryComposition ? $composition : null;
$breakdown_on = (bool) ($breakdown_on ?? false);
// Template global, defaulted here for the same static-analysis reason as the rest,
// and because `?? false` is the safe direction: a panel rendered without the global
// shows the user-facing subset rather than the internals.
$developmentMode = (bool) ($developmentMode ?? false);

$web = $snapshot->web();
// The bar tracks the PHP arena against memory_limit, never the process total. See
// ProcessMemory. Comparing the resident set to memory_limit reads "230% of limit" on a
// healthy install, because the limit does not govern most of what is resident.
$webPercent = $web?->arenaPeakPercentOfLimit();
$pct = $webPercent !== null ? (int) min(100, max(0, $webPercent)) : null;
$barTone = match (true) {
    $pct !== null && $pct >= 85 => ProgressTone::Danger,
    $pct !== null && $pct >= 60 => ProgressTone::Warning,
    default => ProgressTone::Accent,
};
$caveat = $snapshot->metric->caveat();
// The tooltip, not body copy. The switch is the explanation that release is also automatic,
// and the minutes belong here rather than in a paragraph.
$autoReleaseTooltip = $auto_release_idle_minutes > 0
        ? 'Releases cached memory after ' . $auto_release_idle_minutes . ' minutes idle, the same setting as in ' . SettingsPath::General->value . '.'
        : 'Releases cached memory once Tabularr has gone untouched, the same setting as in ' . SettingsPath::General->value . '.';
$summaryTitle = sprintf('Tabularr memory across %s', CountFormatter::withNoun($snapshot->processCount(), 'process', 'processes'));

?>
<?php /* OOB: update the summary span visible in the collapsed widget header */ ?>
<span class="mem-widget-summary" id="mem-summary" hx-swap-oob="true"
      data-tooltip="<?= ViewEscape::escape($summaryTitle) ?>"><?= ViewEscape::escape($byteFormatter->format($snapshot->totalBytes)) ?></span>

<?php // The ceiling puts a second line beside the total, and the modifier centers both lines on it.?>
<div class="mem-total<?= $snapshot->ceilingBytes !== null ? ' mem-total--two-lines' : '' ?>">
    <span class="mem-total-value"><?= ViewEscape::escape($byteFormatter->format($snapshot->totalBytes)) ?></span>
    <span class="mem-total-label">
        across <?= ViewEscape::escape(CountFormatter::withNoun($snapshot->processCount(), 'process', 'processes')) ?><?php
        // Not a developer-only number. The total above says nothing on its own, because
        // the same 1.6 GB is comfortable on a server and fatal in a 2 GB container, and
        // the ceiling is what tells the reader which one they are looking at. It is the
        // cgroup's cap where there is one, so a NAS app UI's "memory limit" field shows
        // up here rather than only in the kill that follows it.
        if ($snapshot->ceilingBytes !== null): ?>
            <span class="mem-total-ceiling">of <?= ViewEscape::escape($byteFormatter->format($snapshot->ceilingBytes)) ?> available to Tabularr</span>
        <?php endif; ?>
    </span>
</div>

<?php // The PID is the one developer-only column: it identifies the process for a
// `kill` or a `/proc` read and answers nothing a reader of this panel asks.?>
<table class="data-table data-table--sm data-table--flush mem-processes">
    <thead>
    <tr>
        <th>Process</th>
        <?php if ($developmentMode): ?>
            <th class="data-table__num">PID</th>
        <?php endif; ?>
        <th class="data-table__num">Memory</th>
    </tr>
    </thead>
    <tbody>
    <?php foreach ($snapshot->processes as $process): ?>
        <tr<?= $process->role === ProcessRole::Web ? ' class="mem-row-self"' : '' ?>
                data-tooltip="<?= ViewEscape::escape($process->role->description()) ?>">
            <td class="data-table__muted">
                <?php // A task worker's detail is the run it holds, which the row reads as "Task worker: Library Scan (run #45934)".?>
                <?= ViewEscape::escape($process->role->label()) ?><?= $process->role === ProcessRole::TaskWorker && $process->detail !== '' ? ':' : '' ?>
                <?php if ($process->detail !== ''): ?>
                    <span class="mem-process-detail"><?= OptionName::marked($process->detail) ?></span>
                <?php endif; ?>
            </td>
            <?php if ($developmentMode): ?>
                <td class="data-table__num"><?= ViewEscape::escape($process->pid) ?></td>
            <?php endif; ?>
            <td class="data-table__num"><?= ViewEscape::escape($byteFormatter->format($process->bytes)) ?></td>
        </tr>
    <?php endforeach; ?>
    </tbody>
</table>

<?php // "PHP Request Memory" is the panel's most-explained and least-actionable
// section: a bar measuring the PHP allocator against memory_limit, plus two
// paragraphs on why the process totals above are far larger than it. Nobody who
// is not reading the source needs the distinction.?>
<?php if ($developmentMode && $web !== null && $web->arenaPeakBytes !== null): ?>
    <div class="mem-section-head">
        <h3 class="mem-subhead">PHP Request Memory</h3>
        <?php if ($web->limitBytes !== null): ?>
            <span class="mem-section-value"><?= ViewEscape::escape($webPercent) ?>% of limit</span>
        <?php endif; ?>
    </div>
    <?php if ($web->limitBytes !== null): ?>
        <?= Progress::html((float) ($pct ?? 0), tone: $barTone, extra: 'mem-bar') ?>
        <p class="mem-meta">
            <span>Peak <?= ViewEscape::escape($byteFormatter->format($web->arenaPeakBytes)) ?></span><?php if ($web->arenaBytes !== null): ?>
                <span>Now <?= ViewEscape::escape($byteFormatter->format($web->arenaBytes)) ?></span><?php endif; ?>
            <span>Limit <?= ViewEscape::escape($byteFormatter->format($web->limitBytes)) ?></span>
        </p>
    <?php else: ?>
        <p class="mem-meta">
            <span>Peak <?= ViewEscape::escape($byteFormatter->format($web->arenaPeakBytes)) ?></span>
            <span>No memory limit set</span>
        </p>
    <?php endif; ?>
    <?php // memory_limit bounds this thread's PHP allocator, not the process total
    // above (OPcache, SQLite page cache, FrankenPHP, the mapped binary). The
    // other processes set their own limit at runtime, so only the web server's
    // is visible here. The bar is the number, and the explanation stays in
    // source.?>
<?php endif; ?>

<?php if ($composition !== null): ?>
    <?php
    // Measured slices and the remainder are the parts of one whole, so they share the
    // stacked bar and each carries a swatch that keys its row to its segment. A ceiling
    // is not a part of anything measured, so it gets its own group below and no place
    // in the bar. Drawing a 390 MB cache limit as a segment is the "usage" misreading
    // the kind exists to prevent.
    $stacked = $composition->measured();
    $remainder = $composition->remainder();
    if ($remainder !== null) {
        $stacked[] = $remainder;
    }
    $ceilings = $composition->ceilings();
    $shareText = static function (float $share): string {
        if ($share <= 0.0) {
            return '0%';
        }
        return $share < 1.0 ? '<1%' : (string) (int) round($share) . '%';
    };
    // The four cells of a row, in the order the grid places them. Written as markup
    // with one escape per value rather than a concatenated echo, because
    // `ViewEchoesAreEscaped\OrDocumentedTest` proves an echo safe by construction, and
    // a single string built from a mix of literals, parameters and escaped values is
    // not something it, or a reader, can check at a glance.
    $renderCells = static function (
            MemoryComponent $component,
            ?string         $share,
    ) use ($byteFormatter): void { ?>
        <span class="mem-component-swatch" aria-hidden="true"></span>
        <span class="mem-component-label"><?= ViewEscape::escape($component->label) ?></span>
        <span class="mem-component-bytes"><?= ViewEscape::escape($byteFormatter->format($component->bytes)) ?></span>
        <?php if ($share !== null): ?>
            <span class="mem-component-share"><?= ViewEscape::escape($share) ?></span>
        <?php endif; ?>
    <?php };
    // The note is a disclosure rather than a title attribute, because the browser's
    // tooltip cannot be styled or widened and a two-sentence explanation renders as one
    // 600px line of system-font text. A row with nothing to say is a plain <div> rather
    // than a <details> that opens on nothing, which is why there are two branches over
    // one set of cells.
    // widgets.js keeps an opened row open across the panel's 5-second refresh, keyed
    // on data-mem-key.
    $renderRow = static function (
            MemoryComponent $component,
            string          $swatch,
            ?string         $share,
            string          $extraClass,
    ) use ($renderCells): void {
        $key = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($component->label)), '-');
        // A ceiling row passes no swatch: its marker is a dashed outline drawn in CSS,
        // so there is no custom property to set and no empty one to leave behind.
        $swatchStyle = $swatch !== '' ? ' style="--mem-swatch: ' . ViewEscape::escape($swatch) . '"' : '';
        if ($component->note === '') { ?>
            <div class="mem-component<?= ViewEscape::escape($extraClass) ?> mem-component--static"
                 data-mem-key="<?= ViewEscape::escape($key) ?>"<?= $swatchStyle ?>>
                <div class="mem-component-row"><?php $renderCells($component, $share); ?></div>
            </div>
            <?php return;
        } ?>
        <details class="mem-component<?= ViewEscape::escape($extraClass) ?>"
                 data-mem-key="<?= ViewEscape::escape($key) ?>"<?= $swatchStyle ?>>
            <summary class="mem-component-row"><?php $renderCells($component, $share); ?></summary>
            <p class="mem-component-note"><?= OptionName::marked($component->note) ?></p>
        </details>
    <?php };
    ?>
    <div class="mem-section-head">
        <h3 class="mem-subhead">Web Server Breakdown</h3>
        <span class="mem-section-value"><?= ViewEscape::escape($byteFormatter->format($composition->processBytes)) ?></span>
    </div>
    <?= Progress::segments(array_values(array_map(
        static fn(int $i, MemoryComponent $component): array => [
            'color' => $component->kind === MemoryComponentKind::Remainder
                ? 'var(--mem-swatch-rest)'
                : 'var(--mem-swatch-' . ($i % 6 + 1) . ')',
            'percent' => $component->percentOf($composition->processBytes),
        ],
        array_keys($stacked),
        $stacked,
    )), attributes: ['aria-hidden' => 'true'], extra: 'mem-stack') ?>
    <div class="mem-components">
        <?php foreach ($stacked as $i => $component): ?>
            <?php
            $isRemainder = $component->kind === MemoryComponentKind::Remainder;
            $renderRow(
                    $component,
                    $isRemainder ? 'var(--mem-swatch-rest)' : 'var(--mem-swatch-' . ($i % 6 + 1) . ')',
                    $shareText($component->percentOf($composition->processBytes)),
                    $isRemainder ? ' mem-component-remainder' : '',
            );
            ?>
        <?php endforeach; ?>
    </div>
    <?php if ($ceilings !== []): ?>
        <?php // "per worker" is a fact about the process, not about the row: every
        // FrankenPHP worker thread pays the ceiling once, so the qualifier sits on
        // the group where isMultiWorker says so, and is absent where it does not.?>
        <div class="mem-section-head mem-section-head--sub">
            <h4 class="mem-subhead mem-subhead--sub">Configured Ceilings</h4>
            <span class="mem-component-tag"><?= $composition->isMultiWorker ? 'limit, per worker' : 'limit, not usage' ?></span>
        </div>
        <div class="mem-components mem-components--ceiling">
            <?php foreach ($ceilings as $component): ?>
                <?php $renderRow($component, '', null, ' mem-component-ceiling'); ?>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
    <?php // Worker mode: per-thread rows (PHP heap, each SQLite page cache) exist once
    // per FrankenPHP worker; OPcache rows are shared and counted once.?>
<?php elseif ($breakdown_on): ?>
    <?php // The setting is on and this is why nothing came of it. Silence here reads
    // as a save that did not take. The /proc mechanism is not user-facing.?>
    <div class="mem-section-head">
        <h3 class="mem-subhead">Web Server Breakdown</h3>
    </div>
    <p class="mem-note">Not available on this platform.</p>
<?php endif; ?>

<?php // How the numbers were obtained, rather than what they are: which sampling
// metric, and the two runtime versions. Diagnostic paperwork for a bug report,
// never an answer to "is the app using too much memory?".?>
<?php if ($developmentMode): ?>
    <p class="mem-meta mem-runtime">
        <span class="mem-meta-line"
              data-tooltip="<?= ViewEscape::escape($snapshot->metric->caveat() !== '' ? $snapshot->metric->caveat() : $snapshot->metric->label()) ?>">Measured as <?= ViewEscape::escape($snapshot->metric->label()) ?></span>
        <span data-tooltip="PHP version: the runtime of this web process.">PHP <?= ViewEscape::escape($php_version) ?></span>
        <span data-tooltip="SQLite version: the library linked into PHP; every database this process opens uses it.">SQLite <?= ViewEscape::escape($sqlite_version) ?></span>
        <span data-tooltip="The process stays alive across requests, so cached memory accumulates.">Worker mode <?= $worker_mode ? 'enabled' : 'disabled' ?></span>
    </p>
<?php endif; ?>
<?php // The caveat stays in both modes, unlike the metric row it accompanies. It is not
// "how this was measured". It is the one case where the headline does not mean what
// it says: on a platform without /proc the total covers this process alone, and a
// figure that understates the app is worse than one nobody can explain.?>
<?php if ($caveat !== ''): ?>
    <p class="mem-note mem-note-caveat<?= $snapshot->metric === MemoryMetric::PhpArena ? ' mem-note-caveat--warning' : '' ?>"><?= ViewEscape::escape($caveat) ?></p>
<?php endif; ?>
<?php
// The total is the app's own processes only. ffmpeg / mkvmerge / mediainfo that it
// spawns are not counted, so a 2 GB transcode beside a 90 MB widget is incomplete
// rather than wrong. That is not something the person who opened this panel can act
// on, so it stays here rather than in the copy.
//
// The release button hands this worker's SQLite page cache back to the OS, and the
// numbers above refresh as soon as it is done. It reaches one worker, the one that
// serves the click, and clicking again will not reach another, because a worker is
// free the instant it answers and so takes the next click too. Draining the whole
// pool is the idle auto-release's job (memory.auto_release_enabled), which probes
// every worker at once. The toggle below is that setting, so the panel does not have
// to say so.
?>
<?php // Auto-Release is a setting, not a worker-mode action, so the toggle is always
// here. The manual button is worker-mode only: without workers the process dies
// with the request, there is nothing accumulated to release, and the button
// would be a no-op that reads like a working lever. Outcome (freed bytes +
// diagnostic note) is written into .mem-release-result by widgets.js, which
// also keeps it visible across this panel's 5-second refresh. The form posts
// only this one key to the General page's save route, which already ignores
// omitted fields, so this cannot blank trash_dir or anything else.?>
<div class="mem-release">
    <div class="mem-release-actions">
        <?php if ($worker_mode): ?>
            <button type="button" class="btn btn--sm"
                    hx-post="/ui/system/memory/release"
                    hx-swap="none"
                    hx-confirm="Tabularr lets go of the folder data it keeps in memory. Folder views may be slower until it is read again."
                    data-confirm-title="Release Cached Memory"
                    data-confirm-variant="warning"
                    data-confirm-ok="Release">
                Release Cached Memory
            </button>
        <?php endif; ?>
        <form class="mem-auto-release"
              method="post"
              hx-post="/settings/general/save"
              hx-swap="none"
              hx-trigger="change">
            <?= ToggleSwitch::html(
                $auto_release_enabled,
                ['data-action-change' => 'settings.toggle'],
                'Auto-Release',
                small: true,
                hidden: ['name' => 'memory.auto_release_enabled', 'value' => $auto_release_enabled ? '1' : '0'],
                label: ['data-tooltip' => $autoReleaseTooltip],
            ) ?>
        </form>
    </div>
    <?php if ($worker_mode): ?>
        <?= InlineStatus::html('', small: true, attributes: ['role' => 'status', 'aria-live' => 'polite'], extra: 'mem-release-result', tag: 'span') ?>
    <?php endif; ?>
</div>
