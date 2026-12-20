<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The warnings under one setting, or under the custom rules. The element stays while it is
 * empty, so a change to another setting can fill it out of band.
 *
 * @var string $warningsKey
 * @var array<string, list<string>> $warnings
 * @var bool $warningsOob
 */

$warningLines = $warnings[$warningsKey] ?? [];
?>
<div id="tpb-warnings-<?= ViewEscape::escape($warningsKey) ?>" class="tpb-warnings" role="status"<?= ($warningsOob ?? false) ? ' hx-swap-oob="true"' : '' ?><?= $warningLines === [] ? ' hidden' : '' ?>>
    <?php foreach ($warningLines as $warningLine): ?>
        <?= Callout::open(CalloutTone::Warning, Icon::StatusWarning, small: true) ?><span><?= OptionName::marked($warningLine) ?></span><?= Callout::close() ?>
    <?php endforeach; ?>
</div>
