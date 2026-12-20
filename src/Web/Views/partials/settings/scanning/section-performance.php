<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Core\Utils\SettingsPath;
use App\Web\Presenters\OptionName;

/**
 * Performance section of the Scanning settings page: whether a library scan reads MediaInfo at
 * all, how many mediainfo processes read files, how the phases of a scan overlap, and how many of the parallel lookups run at
 * once. Every row is advanced, so the section goes
 * with the Show Advanced switch. All variables and closures below are inherited from the
 * page.
 *
 * The worker count and the process count are the page's automatic fields. Each `'name' => '...'`
 * is spelled at its call site because `SettingsPageTest` proves the key is rendered by
 * scanning this file for that spelling, and the partial it includes is not scanned.
 *
 * @var callable(string): (string|null) $val Stored value for a config key (null when unset).
 * @var callable(string): string $def Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(mixed): bool $isBool Truthy-string test.
 * @var callable(string, bool): string $toggle Renders a toggle control.
 * @var callable(string ...): string $adv Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var array<string, array{isAuto: bool, resolved: ?\App\Config\Automatic\AutomaticValue, manualValue: string}> $automatic
 */
$workersState = $automatic['mediainfo_workers']
    ?? ['isAuto' => false, 'resolved' => null, 'manualValue' => Cast::toString($val('mediainfo_workers') ?? '')];
$workersField = [
    'name'     => 'mediainfo_workers',
    'value'    => $workersState['manualValue'],
    'isAuto'   => $workersState['isAuto'],
    'resolved' => $workersState['resolved'],
    'min'      => $bound('mediainfo_workers', 'min'),
    'max'      => $bound('mediainfo_workers', 'max'),
    'unit'     => 'workers',
];
$processState = $automatic['scan.parallel_enrichment_processes']
        ?? ['isAuto' => false, 'resolved' => null, 'manualValue' => Cast::toString($val('scan.parallel_enrichment_processes') ?? '')];
$processField = [
        'name' => 'scan.parallel_enrichment_processes',
        'value' => $processState['manualValue'],
        'isAuto' => $processState['isAuto'],
        'resolved' => $processState['resolved'],
        'min' => $bound('scan.parallel_enrichment_processes', 'min'),
        'max' => $bound('scan.parallel_enrichment_processes', 'max'),
];
?>
<section class="settings-section" id="performance"<?= $adv('scan.read_mediainfo', 'mediainfo_workers', 'scan.parallel_enrichment', 'scan.parallel_enrichment_processes') ?>>
    <?= $sectionHead('performance') ?>
    <div class="card">

        <div class="settings-row"<?= $adv('scan.read_mediainfo') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-scan-read-mediainfo">Read MediaInfo in Library Scans</strong>
                <span class="settings-row-desc">A library scan reads the MediaInfo of each file it adds, so the file's tracks and details show at once. When this is off, every library scan, Scan &amp; Update and the scans the folder watcher starts included, adds files without reading their MediaInfo, which helps on disks that read slowly, and the files wait until the task <?= OptionName::html('Read Missing MediaInfo') ?> or a scan with this setting on reads them. The <?= OptionName::html(SettingsPath::Libraries->value) ?> page shows how many files wait.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('scan.read_mediainfo', $isBool($val('scan.read_mediainfo') ?? $def('scan.read_mediainfo'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('mediainfo_workers') ?>>
            <div class="settings-row-key">
                <strong>MediaInfo Workers</strong>
                <span class="settings-row-desc">This many MediaInfo processes read files at once, in a library scan and in Read Detailed MediaInfo. <span class="option-name">Automatic</span> measures during each scan and each run of Read Detailed MediaInfo how many read the files fastest, because that depends on the disks more than on the processor, and a number set here stays fixed.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php $autoField = $workersField; include __DIR__ . '/../../_automatic-number-field.php'; ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('scan.parallel_enrichment') ?>>
            <div class="settings-row-key">
                <strong id="setting-title-scan-parallel-enrichment">Read Connections While Reading MediaInfo</strong>
                <span class="settings-row-desc">A scan with enough work contacts media managers and media servers while it reads MediaInfo. When this is off, it contacts them one after another once it has read the MediaInfo.</span>
            </div>
            <div class="settings-row-value">
                <?= $toggle('scan.parallel_enrichment', $isBool($val('scan.parallel_enrichment') ?? $def('scan.parallel_enrichment'))) ?>
            </div>
        </div>

        <div class="settings-row"<?= $adv('scan.parallel_enrichment_processes') ?>>
            <div class="settings-row-key">
                <strong>Connections Read at Once</strong>
                <span class="settings-row-desc">Each media manager and media server is contacted in its own process, which holds several hundred MB on a large library until it finishes. At most this many run at once, and the rest start as those finish. TMDB and TVDB each have a process of their own too, which starts at once and is not counted here. Automatic fits as many as the memory available when a scan starts them, after it sets aside memory for the scan and for the TMDB and TVDB processes.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php $autoField = $processField; include __DIR__ . '/../../_automatic-number-field.php'; ?>
            </div>
        </div>

    </div>
</section>
