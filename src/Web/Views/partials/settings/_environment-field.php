<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\ViewEscape;

/**
 * A number setting an environment variable decides: read only, with the variable named under
 * it. It has no name, so it never posts.
 *
 * Expected variable:
 * @var array{value: int, label: string, variable: string} $environmentField
 */
?>
<div class="control-affix control-affix--readonly settings-readonly" data-tooltip="Read only">
    <input type="text" class="control" value="<?= (int) $environmentField['value'] ?>" readonly aria-label="<?= ViewEscape::escape($environmentField['label']) ?>">
    <span class="control-affix__lock" aria-label="Read only"><i class="<?= Icon::Locked->classes() ?>" aria-hidden="true"></i></span>
</div>
<?= Callout::open(icon: Icon::StatusInfo, small: true) ?>
    <span>Set by the environment variable <code><?= ViewEscape::escape($environmentField['variable']) ?></code>.</span>
<?= Callout::close() ?>
