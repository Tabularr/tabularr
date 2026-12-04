<?php
declare(strict_types=1);

use App\Web\Presenters\ViewEscape;

/**
 * Where the preset a builder edits came from. `app/preset-source` fills it for an imported one.
 *
 * @var 'column'|'filter'|'style' $builderKind
 */
?>
<div id="<?= ViewEscape::escape($builderKind) ?>-builder-source" class="shared-builder-source" hidden></div>
