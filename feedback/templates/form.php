<?php

declare(strict_types=1);

use FeedbackSite\Form\Field;
use FeedbackSite\Form\Submission;
use FeedbackSite\View\FormView;
use Site\View\Html;

/**
 * The feedback form, with what is kept beside it. A refused form shows why, with what was typed, and
 * opens at the reason.
 *
 * @var FormView $view
 */
?>
<section class="page-head center">
    <div class="wrap">
        <div class="kicker caps">Feedback</div>
        <h1>Send feedback</h1>
        <p>A problem, an idea, or anything else about Tabularr. It needs no account.</p>
    </div>
</section>

<div class="wrap">
    <div class="fb">
        <form class="fb-form" method="post" action="/#reason">
<?php if ($view->refusal !== null): ?>
            <div class="fb-refused" id="reason" role="alert" tabindex="-1"><strong><?= Html::e($view->refusalTitle()) ?></strong><p><?= Html::e($view->refusalText()) ?><?php if ($view->refusal->offersAnIssue()): ?>, or <a href="<?= Html::e(FormView::ISSUES) ?>">open an issue on GitHub</a><?php endif; ?>.</p></div>
<?php endif; ?>
            <input type="hidden" name="<?= Html::e(Submission::TOKEN) ?>" value="<?= Html::e($view->token) ?>">
            <fieldset class="fb-field">
                <legend>Kind</legend>
                <div class="fb-kinds">
<?php foreach ($view->kinds() as $kind): ?>
                    <label class="fb-kind"><input type="radio" name="kind" value="<?= Html::e($kind->value) ?>"<?php if ($kind === $view->values->kind): ?> checked<?php endif; ?>><span><?= Html::e($kind->label()) ?></span></label>
<?php endforeach; ?>
                </div>
            </fieldset>
            <div class="fb-field">
                <label for="message">Message</label>
                <?php /* HTML drops the first line break of the field, so one is written for it to drop. */ ?>
                <textarea class="fb-input" id="message" name="message" maxlength="<?= Html::e(Field::Message->limit()) ?>" required aria-describedby="message-hint"<?php if ($view->isWrong(Field::Message)): ?> aria-invalid="true"<?php endif; ?>>
<?= Html::e($view->values->message) ?></textarea>
<?php if ($view->isWrong(Field::Message)): ?>
                <p class="fb-error"><?= Html::e($view->refusal?->correction() ?? '') ?></p>
<?php endif; ?>
                <p class="fb-hint" id="message-hint">Up to 5,000 characters. Leave out passwords, API keys, and anything else that is private.</p>
            </div>
            <div class="fb-field">
                <label for="reply">Reply address<span class="fb-optional">Optional</span></label>
                <input class="fb-input" id="reply" name="reply" type="email" maxlength="<?= Html::e(Field::Reply->limit()) ?>" autocomplete="email" value="<?= Html::e($view->values->reply) ?>" aria-describedby="reply-hint"<?php if ($view->isWrong(Field::Reply)): ?> aria-invalid="true"<?php endif; ?>>
<?php if ($view->isWrong(Field::Reply)): ?>
                <p class="fb-error"><?= Html::e($view->refusal?->correction() ?? '') ?></p>
<?php endif; ?>
                <p class="fb-hint" id="reply-hint">An email address, used only to reply to this message.</p>
            </div>
            <div class="fb-field">
                <label for="app">Tabularr Details<span class="fb-optional">Optional</span></label>
                <div class="fb-clearable">
                    <input class="fb-input" id="app" name="app" type="text" maxlength="<?= Html::e(Field::App->limit()) ?>" autocomplete="off" spellcheck="false" value="<?= Html::e($view->values->app) ?>" aria-describedby="app-hint"<?php if ($view->isWrong(Field::App)): ?> aria-invalid="true"<?php endif; ?>>
                    <button class="btn" type="button" id="app-clear" hidden>Clear</button>
                </div>
<?php if ($view->isWrong(Field::App)): ?>
                <p class="fb-error"><?= Html::e($view->refusal?->correction() ?? '') ?></p>
<?php endif; ?>
                <p class="fb-hint" id="app-hint">The version, the system, and the install kind. The link from Send Feedback in Tabularr fills this in, and no server receives it until you send the form.</p>
            </div>
            <div class="fb-trap" aria-hidden="true"><label for="extra">Leave this empty</label><input id="extra" name="<?= Html::e(Submission::TRAP) ?>" type="text" tabindex="-1" autocomplete="off"></div>
            <button class="btn primary" type="submit">Send feedback</button>
        </form>

        <aside class="fb-side">
            <div class="callout caution">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3 2.5 20h19L12 3zM12 10v4M12 17.5v.01"/></svg>
                <div><p><strong>A security problem goes to GitHub.</strong> <a href="<?= Html::e(FormView::SECURITY) ?>">Report it privately there</a>, where it stays private until a fix is out.</p></div>
            </div>
            <div>
                <h2>What is kept</h2>
                <dl>
                    <dt>Your message</dt>
                    <dd>The kind, the message, and the two optional fields, with the time they arrived. Only Tabularr’s maintainer reads them, on this website, and they are deleted 12 months after they arrived. Your internet address is not kept with them.</dd>
                    <dt>The access log</dt>
                    <dd>The company that hosts this website logs each visit, with its internet address, its time, the page, and the browser’s name, as any web server does. Nothing you type is in that log.</dd>
                    <dt>The spam limit</dt>
                    <dd>A scrambled form of your internet address counts your messages for one day. The first visit anyone makes on a later day deletes it.</dd>
                    <dt>Cookies</dt>
                    <dd>The form sets none, and loads nothing from another website.</dd>
                </dl>
            </div>
        </aside>
    </div>
</div>
