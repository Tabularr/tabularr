<?php
declare(strict_types=1);

use App\Config\SettingsRegistry;
use App\Core\Utils\Cast;
use App\MetadataProvider\Calibration\CalibrationCause;
use App\MetadataProvider\Calibration\CalibrationOutcome;
use App\MetadataProvider\Calibration\CalibrationResult;
use App\MetadataProvider\Calibration\CalibrationRun;
use App\MetadataProvider\Calibration\CalibrationSummary;
use App\MetadataProvider\Calibration\CalibrationTruthState;
use App\MetadataProvider\Calibration\NameStyle;
use App\MetadataProvider\Matching\MatchQueryForm;
use App\MetadataProvider\Matching\MatchSignal;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The developer-only results page of Matcher Calibration: the run picker, the chosen run's
 * totals per name style and kind, the outcome curve, each signal alone, the causes of its
 * misses, and one page of its results for an outcome, a style and a kind.
 *
 * @var list<CalibrationRun> $runs
 * @var ?CalibrationRun $run
 * @var list<CalibrationResult> $results
 * @var CalibrationOutcome $outcome
 * @var string $style
 * @var string $kind
 * @var int $page
 * @var bool $rescored
 * @var string $csrfToken
 */
$runs = $runs ?? [];
$run = $run ?? null;
$results = $results ?? [];
$summaryStyles = Cast::toStringKeyedArray($run?->summary['styles'] ?? null);
$groups = [CalibrationSummary::ALL, 'movie', 'series'];
$link = static function (array $changes) use ($run, $outcome, $style, $kind): string {
    $query = array_merge(['run' => $run === null ? 0 : $run->id, 'outcome' => $outcome->value, 'style' => $style, 'kind' => $kind], $changes);

    return '/settings/developer/matcher-calibration?' . http_build_query(array_filter($query, static fn(mixed $value): bool => $value !== '' && $value !== 0));
};
$count = static fn(array $counts, string $key): int => Cast::toInt($counts[$key] ?? 0);
?>

<div class="settings-page settings-page--wide">
    <header class="settings-action-bar" data-page-head>
        <div class="settings-header-text">
            <h1 class="settings-action-bar-title">Matcher Calibration</h1>
            <p class="settings-header-sub">The metadata provider matcher, run with the IDs hidden from it and graded by them. Thresholds: accept <?= ViewEscape::escape(SettingsRegistry::METADATA_PROVIDER_MATCH_ACCEPT_SCORE) ?>, margin <?= ViewEscape::escape(SettingsRegistry::METADATA_PROVIDER_MATCH_MARGIN) ?>, title floor <?= ViewEscape::escape(SettingsRegistry::METADATA_PROVIDER_MATCH_TITLE_FLOOR) ?>.</p>
        </div>
        <?php if ($run !== null): ?>
            <div class="settings-action-bar-actions">
                <form method="post" action="/ui/developer/matcher-calibration/<?= ViewEscape::escape($run->id) ?>/rescore">
                    <input type="hidden" name="_csrf" value="<?= ViewEscape::escape($csrfToken) ?>">
                    <button class="btn btn--primary" type="submit">Rescore</button>
                </form>
            </div>
        <?php endif; ?>
    </header>

    <div class="settings-page-main">
        <?php if ($rescored): ?>
            <p class="data-table-caption">The rescore is queued. Reload this page when the task ends.</p>
        <?php endif; ?>

        <section class="settings-section">
            <h2>Runs</h2>
            <?php if ($runs === []): ?>
                <p class="data-table-caption">No calibration has run. Start one with <?= OptionName::html('Matcher Calibration') ?> in the task list, or <code>php bin/run.php --run matcher-calibration</code>.</p>
            <?php else: ?>
                <table class="data-table data-table--sm">
                    <thead><tr><th>Run</th><th>Provider</th><th>Level</th><th>Scope</th><th>Styles</th><th>State</th><th class="data-table__num">Titles</th><th class="data-table__num">Sent</th><th class="data-table__num">Recorded</th><th>Started</th></tr></thead>
                    <tbody>
                    <?php foreach ($runs as $listed): ?>
                        <tr>
                            <td class="data-table__fit"><a href="/settings/developer/matcher-calibration?run=<?= ViewEscape::escape($listed->id) ?>"><?= ViewEscape::escape($listed->id) ?></a><?= $listed->id === $run?->id ? ' (shown)' : '' ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape($listed->provider) ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape($listed->level->label()) ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape($listed->scope) ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape(implode(', ', array_map(static fn(NameStyle $s): string => $s->label(), $listed->styles))) ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape($listed->state) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($listed->titles) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($listed->sent) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($listed->recorded) ?></td>
                            <td class="data-table__fit"><?= ViewEscape::escape($listed->startedAt) ?> UTC</td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </section>

        <?php foreach ($summaryStyles as $styleKey => $styleSummary): ?>
            <?php
            $styleSummary = Cast::toStringKeyedArray($styleSummary);
            $outcomes = Cast::toStringKeyedArray($styleSummary['outcomes'] ?? null);
            $curve = Cast::toStringKeyedArray($styleSummary['curve'] ?? null);
            $floors = Cast::toStringKeyedArray(Cast::toStringKeyedArray($styleSummary['floors'] ?? null)[CalibrationSummary::ALL] ?? null);
            $forms = Cast::toStringKeyedArray($styleSummary['forms'] ?? null);
            $signals = Cast::toStringKeyedArray($styleSummary['signals'] ?? null);
            $causes = Cast::toStringKeyedArray($styleSummary['cause_counts'] ?? null);
            $examples = Cast::toStringKeyedArray($styleSummary['cause_examples'] ?? null);
            $states = Cast::toStringKeyedArray($styleSummary['truth_states'] ?? null);
            ?>
            <section class="settings-section">
                <h2><?= ViewEscape::escape(Cast::toString($styleSummary['label'] ?? $styleKey)) ?></h2>
                <p class="data-table-caption"><?= ViewEscape::escape(Cast::toInt($styleSummary['titles'] ?? 0)) ?> titles, <?= ViewEscape::escape(Cast::toInt($styleSummary['without_year'] ?? 0)) ?> searched again without their year. Answer key:
                    <?= ViewEscape::escape(implode(', ', array_map(static fn(string $state): string => (CalibrationTruthState::tryFrom($state)?->label() ?? $state) . ' ' . Cast::toInt($states[$state] ?? 0), array_keys($states)))) ?>.</p>

                <table class="data-table data-table--sm">
                    <thead><tr><th>Outcome</th><?php foreach ($groups as $group): ?><th class="data-table__num"><?= ViewEscape::escape(ucfirst($group)) ?></th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach (CalibrationOutcome::listOrder() as $listed): ?>
                        <tr>
                            <td class="data-table__fit"><a href="<?= ViewEscape::escape($link(['outcome' => $listed->value, 'style' => $styleKey, 'page' => 0])) ?>"><?= ViewEscape::escape($listed->label()) ?></a></td>
                            <?php foreach ($groups as $group): ?>
                                <td class="data-table__num"><?= ViewEscape::escape($count(Cast::toStringKeyedArray($outcomes[$group] ?? null), $listed->value)) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h3>Outcome Curve, All Titles</h3>
                <table class="data-table data-table--sm">
                    <thead><tr><th>Accept Score</th><th>Margin</th><th class="data-table__num">Right</th><th class="data-table__num">Wrong</th><th class="data-table__num">May Be Right</th><th class="data-table__num">Cannot Be Checked</th><th class="data-table__num">Duplicate Record</th><th class="data-table__num">Review, Top Three</th><th class="data-table__num">Review, Missing</th><th class="data-table__num">No Candidate</th></tr></thead>
                    <tbody>
                    <?php foreach (SettingsRegistry::METADATA_PROVIDER_CALIBRATION_CURVE_SCORES as $score): ?>
                        <?php foreach (SettingsRegistry::METADATA_PROVIDER_CALIBRATION_CURVE_MARGINS as $margin): ?>
                            <?php $point = Cast::toStringKeyedArray(Cast::toStringKeyedArray($curve[CalibrationSummary::ALL] ?? null)[CalibrationSummary::point($score, $margin)] ?? null); ?>
                            <tr>
                                <td class="data-table__fit"><?= ViewEscape::escape(sprintf('%.2f', $score)) ?></td>
                                <td class="data-table__fit"><?= ViewEscape::escape(sprintf('%.2f', $margin)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedRight->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedWrong->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedMaybeRight->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedUnchecked->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedDuplicate->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::ReviewTop3->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::ReviewMissing->value)) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::NoCandidate->value)) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h3>Title Floor, All Titles</h3>
                <table class="data-table data-table--sm">
                    <thead><tr><th>Title Floor</th><th class="data-table__num">Right</th><th class="data-table__num">Wrong</th><th class="data-table__num">May Be Right</th><th class="data-table__num">Cannot Be Checked</th><th class="data-table__num">Duplicate Record</th><th class="data-table__num">Review, Top Three</th><th class="data-table__num">Review, Missing</th></tr></thead>
                    <tbody>
                    <?php foreach ($floors as $floor => $point): ?>
                        <?php $point = Cast::toStringKeyedArray($point); ?>
                        <tr>
                            <td class="data-table__fit"><?= ViewEscape::escape($floor) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedRight->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedWrong->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedMaybeRight->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedUnchecked->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::AcceptedDuplicate->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::ReviewTop3->value)) ?></td>
                            <td class="data-table__num"><?= ViewEscape::escape($count($point, CalibrationOutcome::ReviewMissing->value)) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <?php if ($forms !== []): ?>
                    <h3>Names Found by a Retried Form</h3>
                    <table class="data-table">
                        <thead><tr><th>Form</th><th>Outcomes</th></tr></thead>
                        <tbody>
                        <?php foreach ($forms as $form => $byOutcome): ?>
                            <tr>
                                <td><?= ViewEscape::escape(MatchQueryForm::tryFrom($form)?->label() ?? $form) ?></td>
                                <td><?= ViewEscape::escape(implode(', ', array_map(static fn(string $listed, mixed $titles): string => (CalibrationOutcome::tryFrom($listed)?->label() ?? $listed) . ' ' . Cast::toInt($titles), array_keys(Cast::toStringKeyedArray($byOutcome)), Cast::toStringKeyedArray($byOutcome)))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                <?php endif; ?>

                <h3>Each Signal Alone, Titles with a Clear Truth</h3>
                <table class="data-table">
                    <thead><tr><th>Signal</th><?php foreach ($groups as $group): ?><th><?= ViewEscape::escape(ucfirst($group)) ?>: Right, Tied, Wrong, None</th><?php endforeach; ?></tr></thead>
                    <tbody>
                    <?php foreach (['score', ...array_map(static fn(MatchSignal $signal): string => $signal->value, MatchSignal::cases())] as $signal): ?>
                        <tr>
                            <td><?= ViewEscape::escape($signal === 'score' ? 'Full score' : ucfirst($signal)) ?></td>
                            <?php foreach ($groups as $group): ?>
                                <?php $cell = Cast::toStringKeyedArray(Cast::toStringKeyedArray($signals[$group] ?? null)[$signal] ?? null); ?>
                                <td><?= ViewEscape::escape(implode(', ', array_map(static fn(string $verdict): int => $count($cell, $verdict), ['right', 'tied', 'wrong', 'none']))) ?></td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>

                <h3>Causes</h3>
                <table class="data-table">
                    <thead><tr><th>Outcome</th><th>Cause</th><th class="data-table__num">Titles</th><th>Examples</th></tr></thead>
                    <tbody>
                    <?php foreach ($causes as $causeOutcome => $byCause): ?>
                        <?php foreach (Cast::toStringKeyedArray($byCause) as $cause => $titles): ?>
                            <tr>
                                <td><?= ViewEscape::escape(CalibrationOutcome::tryFrom($causeOutcome)?->label() ?? $causeOutcome) ?></td>
                                <td><?= ViewEscape::escape(CalibrationCause::tryFrom($cause)?->label() ?? $cause) ?></td>
                                <td class="data-table__num"><?= ViewEscape::escape(Cast::toInt($titles)) ?></td>
                                <td><?= ViewEscape::escape(implode(', ', array_map(Cast::toString(...), Cast::toList(Cast::toStringKeyedArray($examples[$causeOutcome] ?? null)[$cause] ?? null)))) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </section>
        <?php endforeach; ?>

        <?php if ($run !== null): ?>
            <section class="settings-section">
                <h2><?= ViewEscape::escape($outcome->label()) ?><?= $style !== '' ? ', ' . ViewEscape::escape(NameStyle::tryFrom($style)?->label() ?? $style) : '' ?><?= $kind !== '' ? ', ' . ViewEscape::escape($kind) : '' ?></h2>
                <p class="data-table-caption">
                    <?php foreach (['' => 'Every Kind', 'movie' => 'Movies', 'series' => 'Series'] as $value => $label): ?>
                        <a href="<?= ViewEscape::escape($link(['kind' => $value, 'page' => 0])) ?>"><?= ViewEscape::escape($label) ?></a>
                    <?php endforeach; ?>
                </p>
                <?php if ($results === []): ?>
                    <p class="data-table-caption">No titles have this outcome.</p>
                <?php else: ?>
                    <table class="data-table">
                        <thead><tr><th>Folder</th><th>Searched</th><th>Truth</th><th>Cause</th><th>Candidates: Id, Title, Year, Score, and Signals</th></tr></thead>
                        <tbody>
                        <?php foreach ($results as $result): ?>
                            <tr>
                                <td><?= ViewEscape::name($result->folderName) ?><br><span class="data-table__muted"><?= ViewEscape::escape($result->style->label()) ?>, <?= ViewEscape::escape($result->kind->value) ?></span></td>
                                <td><?= ViewEscape::name($result->queryName) ?><?= $result->queryYear === null ? '' : ' (' . ViewEscape::escape($result->queryYear) . ')' ?><?= $result->queryForm !== MatchQueryForm::AsWritten ? ', ' . ViewEscape::escape(strtolower($result->queryForm->label())) : '' ?><?= $result->withoutYear ? ', without year' : '' ?></td>
                                <td><?= ViewEscape::escape($result->truthState->label()) ?> <?= ViewEscape::escape($result->truthId) ?><br><?= ViewEscape::name($result->truthTitle) ?><?= $result->truthYear === null ? '' : ' (' . ViewEscape::escape($result->truthYear) . ')' ?><?= $result->sourceAnswer !== '' ? '<br>' . ViewEscape::escape($result->sourceAnswer) . ' named ' . ViewEscape::escape($result->sourceAnswerId) : '' ?></td>
                                <td><?= ViewEscape::escape(CalibrationCause::of($result)->label()) ?></td>
                                <td>
                                    <?php foreach ($result->candidates as $candidate): ?>
                                        <div class="data-table__line"><?= $candidate['id'] === $result->truthId ? '✓ ' : '' ?><?= ViewEscape::escape($candidate['id']) ?>: <?= ViewEscape::name($candidate['title']) ?><?= $candidate['year'] === null ? '' : ' (' . ViewEscape::escape($candidate['year']) . ')' ?>, score <?= ViewEscape::escape(sprintf('%.3f', $candidate['score'])) ?>
                                            <span class="data-table__muted"><?= ViewEscape::escape(implode(', ', array_map(static fn(string $signal, ?float $value): string => $signal . ' ' . ($value === null ? '–' : sprintf('%.2f', $value)), array_keys($candidate['signals']), $candidate['signals']))) ?></span><?php $linked = array_map(static fn(string $scheme, string $id): string => $scheme . ' ' . $id . ($result->namesId($scheme, $id) ? ' named' : ''), array_keys($candidate['ids']), $candidate['ids']); ?>
                                            <?php if ($linked !== []): ?><br><span class="data-table__muted">Links <?= ViewEscape::escape(implode(', ', $linked)) ?></span><?php endif; ?></div>
                                    <?php endforeach; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                    <p class="data-table-caption">
                        <?php if ($page > 1): ?><a href="<?= ViewEscape::escape($link(['page' => $page - 1])) ?>">Previous page</a><?php endif; ?>
                        <?php if (count($results) === SettingsRegistry::METADATA_PROVIDER_CALIBRATION_PAGE_ROWS): ?><a href="<?= ViewEscape::escape($link(['page' => $page + 1])) ?>">Next page</a><?php endif; ?>
                    </p>
                <?php endif; ?>
            </section>
        <?php endif; ?>
    </div>
</div>
