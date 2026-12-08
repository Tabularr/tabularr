<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;

/**
 * Search Match: a search of one metadata provider for a title, by a name and year, by an ID or by
 * the address of the title's page on the provider's site. The candidates land under the form.
 *
 * Under the field, "Try searching for:" offers each other name Tabularr has for the title, and
 * `app/review-matches-search` fills the field with the name a person chooses and searches at once.
 *
 * @param int          $titleId   The title searched for.
 * @param string       $service   The provider type, such as `tmdb`.
 * @param string       $label     The provider's name, such as TMDB.
 * @param string       $titleKind `movie` or `series`.
 * @param string       $from      `review` on Metadata Matches, else `detail`.
 * @param list<string> $names     The other names Tabularr has for the title.
 */

$titleId = Cast::toInt($titleId ?? 0);
$service = Cast::toString($service ?? '');
$label = Cast::toString($label ?? '');
$from = Cast::toString($from ?? 'detail');
/** @var list<string> $names */
$names = is_array($names ?? null) ? array_values(array_unique(array_filter(array_map(static fn(mixed $name): string => trim(Cast::toString($name)), $names), static fn(string $name): bool => $name !== ''))) : [];
$fieldId = 'pm-rematch-' . $from . '-' . $titleId . '-' . $service;
?>
<?php // While the provider is asked, the button shows the busy spinner in place of its icon, keeps its own look, and
// cannot be pressed again, until the candidates or the reason no answer came arrive.?>
<form class="pm-rematch" hx-get="/partials/title/<?= $titleId ?>/rematch" hx-target="next .pm-rematch-results" hx-swap="innerHTML"
      hx-disabled-elt="find button" hx-indicator="find button">
    <input type="hidden" name="service" value="<?= ViewEscape::escape($service) ?>">
    <input type="hidden" name="kind" value="<?= ViewEscape::escape(Cast::toString($titleKind ?? '')) ?>">
    <input type="hidden" name="from" value="<?= ViewEscape::escape($from) ?>">
    <input type="search" class="control control--sm pm-rematch-input" id="<?= ViewEscape::escape($fieldId) ?>" name="q"
           placeholder="Name and year, ID, or <?= ViewEscape::escape($label) ?> address" aria-label="Search <?= ViewEscape::escape($label) ?> for this title">
    <button type="submit" class="btn btn--sm btn--holds-press"><?= Icon::SearchMatch->html('pm-rematch-icon') ?><?= Icon::BusySpinner->html('fa-spin pm-rematch-busy') ?> Search Match</button>
</form>
<?php if ($names !== []): ?>
    <p class="pm-try"><span class="pm-try-lead">Try searching for:</span> <?php foreach ($names as $name): ?><button type="button" class="pm-try-name" data-action="provider-match.try-name" data-try-field="<?= ViewEscape::escape($fieldId) ?>"><?= ViewEscape::name($name) ?></button><?php endforeach; ?></p>
<?php endif; ?>
<div class="pm-rematch-results" aria-live="polite"></div>
