<?php

declare(strict_types=1);

use App\Core\Utils\ListWords;
use App\MediaServer\WatchHistory\UnreadWatchAccount;
use App\Web\Config\Icon;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ViewEscape;

/**
 * Every account whose watch history an order change moves and the app cannot put back.
 *
 * @var array{names: list<string>, unread: list<UnreadWatchAccount>}|null $accounts
 * @var string $problem Why the accounts could not be read, or ''.
 */
$unread = $accounts['unread'] ?? [];
$failed = array_any($unread, static fn(UnreadWatchAccount $account): bool => $account->failed);
?>
<?php if ($problem !== ''): ?>
    <?= Callout::html('The accounts could not be read. ' . ViewEscape::escape($problem), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
<?php elseif ($unread !== []): ?>
    <?= Callout::html(ViewEscape::escape('The watch history of ' . ListWords::joined(array_map(static fn(UnreadWatchAccount $account): string => $account->name, $unread)) . ' can be neither saved nor put back. ' . implode(' ', array_values(array_unique(array_map(static fn(UnreadWatchAccount $account): string => $account->reason, $unread)))) . ($failed ? ' With Preserve Watch History checked, no order is set until they can be read.' : '')) . ' ' . LearnMore::html(HelpSubject::EpisodeOrderUnreadAccounts->topic(), $helpTopics ?? null, count($unread) === 1 ? 'Why can this account not be put back?' : 'Why can these accounts not be put back?'), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
<?php elseif ($accounts !== null && $accounts['names'] !== []): ?>
    <p class="field-help"><?= ViewEscape::escape('Accounts covered: ' . ListWords::joined($accounts['names']) . '.') ?></p>
<?php endif; ?>
