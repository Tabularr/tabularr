<?php

declare(strict_types=1);

use FeedbackSite\Inbox\InboxPages;
use FeedbackSite\Inbox\Message;
use FeedbackSite\View\InboxView;
use Site\View\Html;

/**
 * A page of the Inbox: the download, the list newest first, and the pages. Each row opens its message.
 * A stranger wrote every text in the table, so each is isolated from the text around it.
 *
 * @var InboxView $view
 */
$bar = $view->bar;
?>
<div class="wrap fb-inbox">
    <div class="fb-inbox-head">
        <div>
            <div class="kicker caps">Feedback</div>
            <h1>Inbox</h1>
            <p class="fb-inbox-count"><?= Html::e($view->count()) ?></p>
        </div>
<?php require __DIR__ . '/inbox-bar.php'; ?>
    </div>

    <form class="fb-inbox-download" method="get" action="/inbox/download">
        <span class="fb-inbox-label">Download as CSV</span>
        <label for="days">Last</label>
        <input class="fb-input" id="days" name="days" type="number" inputmode="numeric" min="1" max="<?= Html::e(InboxPages::MOST_DAYS) ?>" value="<?= Html::e(InboxView::DAYS) ?>" required>
        <label for="days">days</label>
        <button class="btn small" type="submit">Download</button>
        <a class="btn small" href="/inbox/download">Download All</a>
    </form>

<?php if ($view->messages === []): ?>
    <p class="fb-inbox-empty">When someone sends the form, the message shows here.</p>
<?php else: ?>
    <table class="fb-inbox-table">
        <thead>
            <tr><th scope="col" class="fb-inbox-when">Received</th><th scope="col" class="fb-inbox-kind">Kind</th><th scope="col" class="fb-inbox-reply">Reply address</th><th scope="col">Message</th></tr>
        </thead>
        <tbody>
<?php foreach ($view->messages as $message): ?>
            <tr>
                <td class="fb-inbox-when"><?= Html::e($message->when()) ?></td>
                <td class="fb-inbox-kind"><?= Html::e($message->kind->label()) ?></td>
                <td class="fb-inbox-reply"><?php if ($message->reply === ''): ?><span class="fb-inbox-none">None</span><?php else: ?><bdi><?= Html::e(Message::shown($message->reply)) ?></bdi><?php endif; ?></td>
                <td class="fb-inbox-start"><a href="/inbox/<?= Html::e($message->id) ?>"><bdi><?= Html::e($message->start(InboxView::START)) ?></bdi></a></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
<?php endif; ?>
<?php if ($view->pages > 1): ?>
    <nav class="fb-inbox-pages" aria-label="Pages">
<?php if ($view->newer() !== null): ?>
        <a class="btn small" href="<?= Html::e($view->newer()) ?>">Newer</a>
<?php endif; ?>
        <span>Page <?= Html::e(number_format($view->page)) ?> of <?= Html::e(number_format($view->pages)) ?></span>
<?php if ($view->older() !== null): ?>
        <a class="btn small" href="<?= Html::e($view->older()) ?>">Older</a>
<?php endif; ?>
    </nav>
<?php endif; ?>
</div>
