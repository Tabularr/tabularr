<?php
declare(strict_types=1);

use App\Web\Help\HelpPage;
use App\Web\Presenters\OptionName;

/**
 * One help page in the help panel: its lede and its body.
 *
 * The panel's header shows the title. The body is the build's HTML and prints as it is,
 * because `tools/build-help.php` escaped every word of it, and its heading ids are the
 * website's, so the panel opens at the anchor a topic names.
 *
 * @var HelpPage $page
 * @var string $bodyHtml The page's body, built and escaped by `tools/build-help.php`.
 */
?>
<p class="help-panel-lede"><?= OptionName::marked($page->entry->description) ?></p>
<div class="help-body">
    <?= $bodyHtml ?>
</div>
