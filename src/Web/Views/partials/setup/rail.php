<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Config\Icon;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupStep;

/**
 * The step rail, which is the checklist while you go. Every entry opens its place at any time,
 * and its second line is that place's state read from the settings. Exit Setup sits at its foot.
 * The rail draws itself again from `/setup/live` when a scan starts or ends and when the page's
 * live connection opens, as {@see SetupStep::SCAN_TRIGGER} lists, so the First Scan entry never
 * reads as running after the scan ended.
 *
 * @var SetupStep $step
 * @var bool $firstRun
 * @var array<string, array{done: bool, state: string}> $states
 * @var string $exitUrl Where Exit Setup goes: the page that opened Setup, or the media page.
 * @var string $returnTo The page that opened Setup, which every link inside Setup carries on, or ''.
 * @var string $markHtml Each entry's mark, built below from an Icon or the escaped step number.
 */
?>
<nav id="setup-rail" class="setup-rail" aria-label="Setup steps" data-live-morph hx-get="<?= ViewEscape::escape($step->liveUrl(SetupStep::LIVE_RAIL, $firstRun, $returnTo)) ?>" hx-target="this" hx-disinherit="hx-target" hx-trigger="<?= ViewEscape::escape(SetupStep::SCAN_TRIGGER) ?>" hx-swap="outerHTML">
    <p class="setup-rail__title"><?= Icon::Setup->html() ?> <span><?= ViewEscape::escape(AppDestination::Setup->label()) ?></span></p>
    <?php foreach (SetupStep::cases() as $place): ?>
        <?php
        $placeState = $states[$place->value] ?? ['done' => false, 'state' => ''];
        $isActive = $place === $step;
        $isDone = $placeState['done'];
        $icon = $place->icon();
        $classes = 'setup-rail__step' . ($isDone ? ' is-done' : '') . ($isActive ? ' is-active' : '') . ($icon !== null ? ' setup-rail__step--icon' : '');
        $markHtml = ViewEscape::escape((string) $place->number());
        if ($isDone && !$isActive) {
            $markHtml = Icon::StatusCompleted->html();
        }
        if ($icon !== null) {
            $markHtml = $icon->html();
        }
        $stateText = match (true) {
            $placeState['state'] !== '' => $placeState['state'],
            $isActive => 'In progress',
            $place === SetupStep::Summary => 'What is set, and where',
            default => 'Not set up',
        };
        ?>
        <a class="<?= $classes ?>" href="<?= ViewEscape::escape($place->url($firstRun, $returnTo)) ?>" data-setup-leave data-icon-name="<?= ViewEscape::escape($place->label()) ?>"<?= $isActive ? ' aria-current="step"' : '' ?>>
            <span class="setup-rail__num"><?= $markHtml ?></span>
            <span class="setup-rail__name"><?= ViewEscape::escape($place->label()) ?></span>
            <span class="setup-rail__state" data-icon-state><?= ViewEscape::escape($stateText) ?></span>
        </a>
    <?php endforeach; ?>
    <div class="setup-rail__foot">
        <a class="btn btn--ghost btn--sm" href="<?= ViewEscape::escape($exitUrl) ?>" data-setup-leave aria-label="Exit Setup" data-icon-name="Exit Setup"><?= Icon::ExitSetup->html() ?> <span class="setup-rail__exit">Exit Setup</span></a>
    </div>
</nav>
