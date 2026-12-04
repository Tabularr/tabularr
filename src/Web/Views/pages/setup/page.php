<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupStep;

/**
 * The guided setup's page: the step rail on the left, and the step with its pinned foot on
 * the right.
 *
 * @var SetupStep $step The place on screen.
 * @var bool $firstRun Whether this is the first run, which commits each step as it goes.
 * @var list<SetupLine> $lines The checklist, read from the settings.
 * @var array<string, array{done: bool, state: string}> $states Each place's state on the rail.
 * @var list<array{value: string, label: string, desc: string, checked: bool}> $themes
 * @var string $exitUrl Where Exit Setup goes.
 * @var string $returnTo The page that opened Setup, which every link inside it carries on, or ''.
 * @var array<string, mixed>|null $security The Security step's values, on that step alone.
 * @var array<string, mixed>|null $safety The Safety step's values, on that step alone.
 * @var array{schedules: array<string, mixed>, triggers: array<string, mixed>}|null $automation What Automation draws, on that step.
 * @var array{features: list<array<string, mixed>>, languages: list<mixed>}|null $features What Features draws, on that step.
 */
?>
<div class="setup-page setup-page--rail" data-setup-page data-setup-step="<?= ViewEscape::escape($step->value) ?>" data-setup-label="<?= ViewEscape::escape($step->label()) ?>">
    <?php include __DIR__ . '/../../partials/setup/rail.php'; ?>
    <section class="setup-page__main">
        <div class="setup-page__body">
            <?php if ($step === SetupStep::Welcome): ?>
                <?php include __DIR__ . '/../../partials/setup/welcome.php'; ?>
            <?php elseif ($step === SetupStep::Connections): ?>
                <?php include __DIR__ . '/../../partials/setup/connections.php'; ?>
            <?php elseif ($step === SetupStep::FirstScan): ?>
                <?php include __DIR__ . '/../../partials/setup/first-scan.php'; ?>
            <?php elseif ($step === SetupStep::Summary): ?>
                <?php include __DIR__ . '/../../partials/setup/summary.php'; ?>
            <?php elseif ($step === SetupStep::Libraries): ?>
                <?php include __DIR__ . '/../../partials/setup/libraries.php'; ?>
            <?php elseif ($step === SetupStep::Security && $security !== null): ?>
                <?php include __DIR__ . '/../../partials/setup/security.php'; ?>
            <?php elseif ($step === SetupStep::Safety && $safety !== null): ?>
                <?php include __DIR__ . '/../../partials/setup/safety.php'; ?>
            <?php elseif ($step === SetupStep::Automation && $automation !== null): ?>
                <?php include __DIR__ . '/../../partials/setup/automation.php'; ?>
            <?php elseif ($step === SetupStep::Features && $features !== null): ?>
                <?php include __DIR__ . '/../../partials/setup/features.php'; ?>
            <?php endif; ?>
        </div>
        <?php include __DIR__ . '/../../partials/setup/foot.php'; ?>
    </section>
</div>
