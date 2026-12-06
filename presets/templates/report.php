<?php

declare(strict_types=1);

use PresetSite\Accounts\Session;
use PresetSite\Reports\Report;
use PresetSite\View\ReportView;
use Site\View\Html;
use Site\View\SiteUrls;

/**
 * Reports a preset. It needs no account.
 *
 * @var ReportView $view
 */
?>
<div class="wrap ps-narrow ps-account">
    <h1>Report <?= Html::e($view->name) ?></h1>
    <p>A person from the project reads each report and looks at the preset. Three reports from different people hide it until then.</p>
    <p>Report a security problem through <a href="<?= Html::e(SiteUrls::GITHUB . '/security/advisories/new') ?>">GitHub’s private reporting</a> instead, where it stays private until a fix is out.</p>
<?php if ($view->isReadOnly): ?>
    <p class="ps-note">The website is read only at the moment, so no report can be taken. Write to contact@tabularr.com.</p>
<?php else: ?>
<?php if ($view->problem !== ''): ?>
    <p class="ps-note ps-note--bad" role="alert"><strong>It was not reported.</strong> <?= Html::e($view->problem) ?></p>
<?php endif; ?>
    <form class="ps-form" method="post" action="<?= Html::e($view->url()) ?>">
        <input type="hidden" name="<?= Html::e(Session::FORM) ?>" value="<?= Html::e($view->formToken()) ?>">
        <div class="ps-form-row">
            <label for="ps-reason">What is wrong</label>
            <select id="ps-reason" name="<?= Html::e(Report::REASON) ?>" required>
                <option value="">Choose one</option>
<?php foreach ($view->reasons() as $reason): ?>
                <option value="<?= Html::e($reason->value) ?>"<?php if ($reason === $view->report->reason): ?> selected<?php endif; ?>><?= Html::e($reason->sentence()) ?></option>
<?php endforeach; ?>
            </select>
        </div>
        <div class="ps-form-row">
            <label for="ps-said">More about it, which can be left out</label>
            <textarea id="ps-said" name="<?= Html::e(Report::SAID) ?>" rows="5" maxlength="<?= Html::e(Report::LENGTH) ?>"><?= Html::e($view->report->said) ?></textarea>
        </div>
        <div class="ps-form-row">
            <label for="ps-email">Your email address, which can be left out</label>
            <input id="ps-email" name="<?= Html::e(Report::EMAIL) ?>" inputmode="email" autocomplete="email" maxlength="<?= Html::e(Report::EMAIL_LENGTH) ?>" value="<?= Html::e($view->report->email) ?>">
            <p class="ps-small">It is used for a question about the report alone, and deleted when the report is closed. The report itself is kept for 12 months after that. The <a href="<?= Html::e($view->privacy) ?>">privacy page</a> says everything that is kept.</p>
        </div>
        <div class="ps-row"><button class="btn primary" type="submit">Report it</button><a class="btn" href="<?= Html::e($view->back()) ?>">Back</a></div>
    </form>
<?php endif; ?>
</div>
