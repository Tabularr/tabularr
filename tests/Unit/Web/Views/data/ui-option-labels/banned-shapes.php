<?php
declare(strict_types=1);

/**
 * Fixture for UiOptionLabelsAreNamesTest. Every banned option shape and a banned
 * description appear here so the extractor is proved against known failures rather
 * than against the live tree alone.
 *
 * The lower half carries one banned help, confirm and tooltip shape per element and
 * attribute the help-text walk reads, including the one that hides its em dash inside
 * a PHP span, which a walk that drops those spans cannot see.
 *
 * The last three are the length cap and the help-icon rule: a hover too long to be one,
 * in both of its spellings, and an icon whose whole job is to carry help wearing the
 * native title the tooltip module replaced.
 */
$field = [
    'description' => 'Please just note that this is actually easily a powerful and seamless setting — genuinely.',
    'options' => [
        'paren' => 'Relative (3 hours ago)',
        'colon' => 'Absolute: ISO',
        'semicolon' => 'Local; format',
        'emdash' => 'Brackets — [MBv1]',
        'spacedash' => 'Custom - directory',
        'long' => 'Beside the file being processed recommended',
    ],
];

$combo = [
    'options' => [
        ['value' => 'ask', 'label' => 'Ask me each time (recommended)'],
    ],
];
$ok = getenv('UI_FIXTURE_OK') === '1';
?>
<select>
    <option>Relative (example)</option>
</select>
<script>
    const catalog = [{value: 'tiny', label: "Tiny (30 px)"}];
</script>

<span class="chip" title="Watched — click to unwatch">Watched</span>
<span class="chip" title="Auto-scanned on changes<?= $ok ? '' : ' — inactive on this host' ?>">Live</span>
<button type="button"
        hx-confirm="Delete this library? Just do it!"
        data-confirm-title="Delete library"
        data-confirm-ok="Delete"
        data-confirm-detail="This simply removes every row.">Delete</button>
<p class="field-help">Note that a missing directory is easily fixed — use the button.</p>
<span class="settings-row-desc">Please wait for the scan to finish!</span>
<p class="settings-section-desc">Basically a seamless way to rank sources.</p>
<p class="modal-form-desc">Simply pick a source — it just works!</p>

<span class="chip" title="Hide the files this run captured no output for. On a task whose no-op files had nothing to say, what is left is what the run did.">Hide No Logs</span>
<span class="chip" data-tooltip="Protect recently modified or actively-processed files. Uncheck to act on a file you added a moment ago.">Skip active files</span>
<span class="help-icon" title="Reveals the developer knobs on every page.">i</span>
