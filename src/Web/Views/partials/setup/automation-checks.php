<?php
declare(strict_types=1);

use App\Core\Net\IpRange;
use App\Core\Utils\ListWords;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\Logo;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The answer to Setup's address check: one line per app, naming each app that reached
 * Tabularr and, for one that did not, why.
 *
 * @var list<array{name: string, logo: string, address: string, reach: string, detail: string}> $results
 */
// Apps that got no answer from a loopback address, named once in the hint after the lines.
$loopbackApps = [];
?>
<?php foreach ($results as $result): ?>
    <?php
    $logo = Logo::html($result['logo'], class: 'kind-picker-logo');
    $name = ViewEscape::escape($result['name']);
    $address = ViewEscape::escape($result['address']);
    $detail = $result['detail'] === '' ? '' : ' <span class="setup-checks__detail">' . OptionName::marked($result['detail']) . '</span>';
    $host = strtolower((string) parse_url($result['address'], PHP_URL_HOST));
    $loopback = $host === 'localhost' || (IpRange::normalize(trim($host, '[]')) !== null && IpRange::isLoopbackAddress(trim($host, '[]')));
    ?>
    <?php if ($result['reach'] === 'reached'): ?>
        <span class="setup-checks__ok"><?= Icon::StatusSuccess->html() ?> <?= $logo ?> <?= $name ?> reached Tabularr</span>
    <?php elseif ($result['reach'] === 'no_answer'): ?>
        <span class="setup-checks__bad"><?= Icon::StatusFailed->html() ?> <?= $logo ?> <span><?= $name ?> got no answer from <?= $address ?>.<?= $detail ?></span></span>
        <?php if ($loopback) { $loopbackApps[] = $result['name']; } ?>
    <?php elseif ($result['reach'] === 'refused'): ?>
        <span class="setup-checks__bad"><?= Icon::StatusFailed->html() ?> <?= $logo ?> <span><?= $name ?> reached a server at <?= $address ?> that did not answer as Tabularr.<?= $detail ?></span></span>
    <?php elseif ($result['reach'] === 'unasked'): ?>
        <span class="setup-checks__bad"><?= Icon::StatusFailed->html() ?> <?= $logo ?> <span><?= OptionName::marked($result['detail']) ?></span></span>
    <?php else: ?>
        <span class="setup-checks__bad"><?= Icon::StatusFailed->html() ?> <?= $logo ?> <span><?= $name ?>: <?= OptionName::marked($result['detail']) ?></span></span>
    <?php endif; ?>
<?php endforeach; ?>
<?php if ($loopbackApps !== []): ?>
    <?php $named = ListWords::joined($loopbackApps, 'or'); ?>
    <?= Callout::html(ViewEscape::escape('When ' . $named . ' runs in a container or on another computer, localhost there is not this computer. Use the network address of the computer that runs Tabularr instead.'), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
<?php endif; ?>
