<?php

declare(strict_types=1);

use FeedbackSite\Inbox\Message;
use FeedbackSite\View\MessageView;
use Site\View\Html;

/**
 * One whole message, drawn as text with its line breaks. A stranger wrote it, so nothing in it is a link.
 *
 * @var MessageView $view
 */
$bar     = $view->bar;
$message = $view->message;
?>
<div class="wrap fb-inbox">
    <div class="fb-inbox-head">
        <div>
            <div class="kicker caps"><a href="/inbox">Inbox</a></div>
            <h1><?= Html::e($message->kind->label()) ?></h1>
        </div>
<?php require __DIR__ . '/inbox-bar.php'; ?>
    </div>

    <dl class="fb-inbox-facts">
        <dt>Received</dt>
        <dd><?= Html::e($message->receivedAt) ?> UTC</dd>
        <dt>Reply address</dt>
        <dd><?php if ($message->reply === ''): ?><span class="fb-inbox-none">None</span><?php else: ?><a href="<?= Html::e($view->mailto()) ?>"><bdi><?= Html::e(Message::shown($message->reply)) ?></bdi></a><?php endif; ?></dd>
        <dt>Tabularr Details</dt>
        <dd><?php if ($message->app === ''): ?><span class="fb-inbox-none">None</span><?php else: ?><bdi><?= Html::e(Message::shown($message->app)) ?></bdi><?php endif; ?></dd>
    </dl>

    <div class="fb-inbox-text" dir="auto"><?= Html::e(Message::shown($message->message)) ?></div>

    <p><a class="btn small" href="/inbox">Back to the Inbox</a></p>
</div>
