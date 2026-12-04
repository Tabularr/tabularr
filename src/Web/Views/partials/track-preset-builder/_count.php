<?php

declare(strict_types=1);

use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ViewEscape;

/**
 * One menu badge: how many settings of a track type are not on Leave as Is, or how many
 * custom rules the preset has. It is empty at zero.
 *
 * @var string $countKey
 * @var int $countValue
 * @var bool $countOob
 */

$countAttributes = ['id' => 'tpb-count-' . $countKey];
if ($countOob ?? false) {
    $countAttributes['hx-swap-oob'] = 'true';
}
?>
<?= $countValue > 0
    ? Badge::html((string) $countValue, BadgeTone::Accent, small: true, attributes: $countAttributes)
    : '<span id="tpb-count-' . ViewEscape::escape($countKey) . '"' . (($countOob ?? false) ? ' hx-swap-oob="true"' : '') . ' hidden></span>' ?>
