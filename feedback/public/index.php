<?php

declare(strict_types=1);

/**
 * The feedback website's one front controller. Every path that is not a file reaches it.
 *
 * It runs only in a built tree, which carries its classes and its data beside the web root.
 * `feedback/bin/build.php` writes one. The state folder beside them holds the files it writes, and the
 * database that `private/config.json` names holds the messages. The config's GitHub App opens the Inbox.
 */

use FeedbackSite\FeedbackApp;
use FeedbackSite\Host\FeedbackConfig;
use FeedbackSite\Http\FormRequest;
use FeedbackSite\Inbox\CurlTransport;
use FeedbackSite\Inbox\GitHub;
use FeedbackSite\Inbox\InboxPages;
use FeedbackSite\Inbox\MariaDbMessages;
use FeedbackSite\Inbox\SessionFile;
use FeedbackSite\Limits\Ledger;
use FeedbackSite\Shell;
use FeedbackSite\Store\Database;
use FeedbackSite\Store\MariaDbMessageStore;
use FeedbackSite\Store\MessageStore;
use Site\View\SiteUrls;

// Nothing typed reaches a log: no error is shown, and a trace holds no argument.
ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

$root = dirname(__DIR__);
require_once $root . '/autoload.php';

// The development router hands over a store that writes to a folder.
$store  = $store ?? null;
$config = $store instanceof MessageStore ? null : FeedbackConfig::load($root);
$request  = FormRequest::fromGlobals();
$now      = time();
$shell    = new Shell($root . '/site/templates', $root . '/templates', Shell::load($root), new SiteUrls(SiteUrls::FEEDBACK, $request->machine));
$database = $config instanceof FeedbackConfig ? new Database($config) : null;
(new FeedbackApp(
    $shell,
    new Ledger($root . '/state'),
    $store instanceof MessageStore ? $store : ($database === null ? null : new MariaDbMessageStore($database)),
    $now,
    $config instanceof FeedbackConfig && $database !== null && $config->hasInbox()
        ? new InboxPages($config, new SessionFile($root . '/state', $now), new MariaDbMessages($database), new GitHub($config, new CurlTransport()), $shell, $now)
        : null,
))->handle($request)->send();
