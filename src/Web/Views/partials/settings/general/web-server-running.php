<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/**
 * The sentence under Web Workers or PHP Threads that says what the running server was started
 * with while a restart changes it. The element is rendered hidden when there is nothing to say,
 * because the General page's save sends it back out of band and HTMX swaps only an id that is in
 * the document, so a save shows or clears the sentence without a reload.
 *
 * @var string      $runningId The element's id.
 * @var string|null $sentence  The sentence from {@see \App\Config\Deployment\StartedWebServerSize}, or null.
 * @var bool        $oob       When true, add hx-swap-oob so this fragment replaces the page's element.
 */

$runningId = Cast::toString($runningId ?? '');
$sentence = isset($sentence) ? Cast::toString($sentence) : '';
$oob = !empty($oob);
?>
<div id="<?= ViewEscape::escape($runningId) ?>" class="settings-row-extra"<?php if ($oob): ?> hx-swap-oob="true"<?php endif; ?><?php if ($sentence === ''): ?> hidden<?php endif; ?>>
    <?php if ($sentence !== ''): ?>
        <?= Callout::html(OptionName::marked($sentence), CalloutTone::Info, Icon::StatusInfo, small: true) ?>
    <?php endif; ?>
</div>
