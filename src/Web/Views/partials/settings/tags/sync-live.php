<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionTypeCatalog;
use App\Library\TitleTags\Sync\TagSyncConnection;
use App\Library\TitleTags\Sync\TagSyncMode;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ServiceMark;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\TitleTagChip;
use App\Web\Presenters\ViewEscape;

/**
 * The parts of the sync settings dialog that follow its unsaved settings: the summary under
 * the filters, the name preview and the matching example.
 *
 * The dialog includes one `$part` at a time. The live route renders the summary for its
 * target and, with `$oob`, the other two out of band. A refused setting renders its reason
 * in the summary and leaves the other two as they were.
 *
 * A name preview with no names says why: a connection that was never read, or whose last read
 * failed with `readError`, offers Read Tags Now, which answers with `readJob`, the run's job, so
 * the line waits for that run, and one that was read has none.
 *
 * @param array<string, mixed> $live
 * @param string|null $part `summary`, `names` or `example`, or null for the live route's answer
 * @param bool $oob also render the name preview and the example out of band
 */

/** @var array<string, mixed> $live */
$part = is_string($part ?? null) ? $part : null;
$oob = (bool) ($oob ?? false);
$error = is_string($live['error'] ?? null) ? $live['error'] : null;
/** @var array{lead: string, skipped: string, skippedCount: int} $summary */
$summary = is_array($live['summary'] ?? null) ? $live['summary'] : ['lead' => '', 'skipped' => '', 'skippedCount' => 0];
/** @var list<array{name: string, label: string}> $samples */
$samples = is_array($live['samples'] ?? null) ? $live['samples'] : [];
/** @var array{name: string, connection: string, tagId: int}|null $example */
$example = is_array($live['example'] ?? null) ? $live['example'] : null;
/** @var array{label: string, color: ?string, icon: ?string}|null $exampleTag */
$exampleTag = is_array($live['exampleTag'] ?? null) ? $live['exampleTag'] : null;
$mode = ($live['mode'] ?? null) instanceof TagSyncMode ? $live['mode'] : TagSyncMode::Off;
$connection = ($live['connection'] ?? null) instanceof TagSyncConnection ? $live['connection'] : null;

$summaryHtml = static function () use ($error, $summary, $mode, $connection): string {
    if ($error !== null) {
        return Callout::html(OptionName::marked($error), CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['role' => 'alert']);
    }
    $html = '<p class="ttag-sync-summary-line">' . Icon::StatusSuccess->html() . ' <span>' . ViewEscape::escape($summary['lead']);
    if ($summary['skipped'] !== '') {
        $html .= ' ' . ViewEscape::escape($summary['skipped']);
    }
    $html .= '</span>';
    if ($summary['skippedCount'] > 0 && $mode !== TagSyncMode::Off && $connection !== null) {
        $html .= ' <button type="button" class="btn btn--ghost btn--sm"'
            . ' hx-post="/ui/tags/sync/' . (int) $connection->connectionId . '/preview"'
            . ' hx-vals=\'{"from":"settings","show":"skipped"}\''
            . ' hx-target="#ttag-sync-preview-layer" hx-swap="innerHTML">Show Skipped</button>';
    }

    return $html . '</p>';
};

$neverRead = ($live['neverRead'] ?? false) === true;
$readJob = is_int($live['readJob'] ?? null) ? $live['readJob'] : null;
$readRefused = is_string($live['readRefused'] ?? null) ? $live['readRefused'] : '';
$readError = is_string($live['readError'] ?? null) ? $live['readError'] : '';

$namesHtml = static function () use ($samples, $connection, $neverRead, $readJob, $readRefused, $readError): string {
    if ($samples !== []) {
        $html = '<div class="ttag-sync-names">';
        foreach ($samples as $sample) {
            $html .= '<div class="ttag-sync-name"><span class="ttag-sync-name-value">' . ViewEscape::escape($sample['name']) . '</span>'
                . '<span class="ttag-sync-arrow" aria-hidden="true">' . Icon::ChangedTo->html() . '</span>'
                . '<span class="ttag-sync-name-label">' . ViewEscape::escape($sample['label']) . '</span></div>';
        }

        return $html . '</div>';
    }
    $name = $connection === null ? 'this connection' : $connection->name;
    $tags = $connection === null ? 'tags' : ConnectionTypeCatalog::tagNoun($connection->type, 2);
    $tag = $connection === null ? 'tag' : ConnectionTypeCatalog::tagNoun($connection->type);
    $counted = sprintf('The titles that carry each %s are counted once a library scan has found them, so before the first library scan each %s counts no titles.', $tag, $tag);
    if ($readJob !== null && $readJob > 0) {
        return '<p class="ttag-sync-hint" data-ttag-read-job="' . (int) $readJob . '"'
            . ' data-ttag-read-failed="' . ViewEscape::escape(sprintf('Tabularr could not read the %s of %s. The Sync Title Tags run on the Tasks page says why.', $tags, $name)) . '"'
            . ' aria-busy="true">' . Spinner::html() . ' '
            . ViewEscape::escape(sprintf('Tabularr is reading the %s of %s now. They show here when the read ends.', $tags, $name)) . '</p>';
    }
    if (!$neverRead || $connection === null) {
        return '<p class="ttag-sync-hint">' . ViewEscape::escape(sprintf('%s has no %s. %s', $name, $tags, $counted)) . '</p>';
    }
    $html = '<div><p class="ttag-sync-hint">'
        . ViewEscape::escape(sprintf(
            $readError === ''
                ? 'Tabularr has not read the %s of %s yet. %s reads them once in the background and imports none of them, whatever the mode. %s'
                : 'Tabularr could not read the %s of %s when it last tried. %s tries again in the background and imports none of them, whatever the mode. %s',
            $tags,
            $name,
            'Read ' . ucfirst($tags) . ' Now',
            $counted,
        )) . '</p>';
    foreach ([$readRefused, $readRefused === '' ? $readError : ''] as $reason) {
        if ($reason !== '') {
            $html .= Callout::html(OptionName::marked($reason), CalloutTone::Warning, Icon::StatusWarning, small: true, attributes: ['role' => 'alert']);
        }
    }

    return $html . '<button type="button" class="btn btn--ghost btn--sm" hx-post="/ui/tags/sync/' . (int) $connection->connectionId . '/read"'
        . ' hx-target="#ttag-sync-names" hx-swap="innerHTML" hx-disabled-elt="this">'
        . Icon::Rescan->html() . ' Read ' . ViewEscape::escape(ucfirst($tags)) . ' Now</button></div>';
};

$exampleHtml = static function () use ($example, $exampleTag, $connection): string {
    if ($example === null || $connection === null) {
        return '';
    }
    $tag = ['label' => $exampleTag['label'] ?? $example['name'], 'color' => $exampleTag['color'] ?? '', 'icon' => $exampleTag['icon'] ?? ''];

    return '<p class="ttag-sync-example"><span class="ttag-app-link">' . ServiceMark::html($connection->type, 'sm')
        . '<code>' . ViewEscape::escape($example['name']) . '</code></span> joins '
        . TitleTagChip::render($tag) . ', which ' . ViewEscape::escape($example['connection']) . ' links.</p>';
};

if ($part === 'summary') {
    echo $summaryHtml();
} elseif ($part === 'names') {
    echo $namesHtml();
} elseif ($part === 'example') {
    echo $exampleHtml();
} else {
    echo $summaryHtml();
    if ($oob && $error === null) {
        echo '<div id="ttag-sync-names" hx-swap-oob="innerHTML">' . $namesHtml() . '</div>';
        echo '<div id="ttag-sync-example" hx-swap-oob="innerHTML">' . $exampleHtml() . '</div>';
    }
}
