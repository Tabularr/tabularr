<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * A preset builder's review before a preset from a file, a link, the website's Send, or Online is saved,
 * and the review of a newer version before an update. `app/preset-review` draws it.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<div id="<?= ViewEscape::escape($builderKind) ?>-builder-review" class="preset-review" aria-live="polite"></div>
