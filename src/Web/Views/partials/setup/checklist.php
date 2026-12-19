<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\SetupLine;
use App\Web\Setup\SetupMark;

/**
 * The setup checklist: one line per part of the setup with its state, read from the
 * settings, and a button that opens the settings page holding it.
 *
 * @var list<SetupLine> $lines
 */
?>
<ul class="setup-checklist">
    <?php foreach ($lines as $line): ?>
        <li class="setup-check<?= $line->mark === SetupMark::Done ? ' is-done' : ($line->mark === SetupMark::Warn ? ' is-warn' : '') ?>">
            <span class="setup-check__mark"><?= match ($line->mark) {
                SetupMark::Done => Icon::StatusCompleted->html(),
                SetupMark::Warn => Icon::SetupAttention->html(),
                SetupMark::Todo => '',
            } ?></span>
            <span class="setup-check__name"><?= ViewEscape::name($line->name) ?></span>
            <span class="setup-check__state"><?= ViewEscape::escape($line->value) ?><?php if ($line->detail !== ''): ?><small><?= OptionName::marked($line->detail) ?></small><?php endif; ?></span>
            <a class="btn btn--ghost btn--sm" href="<?= ViewEscape::escape($line->destinationUrl()) ?>"><?= ViewEscape::escape($line->destinationLabel()) ?> <?= Icon::Forward->html() ?></a>
        </li>
    <?php endforeach; ?>
</ul>
