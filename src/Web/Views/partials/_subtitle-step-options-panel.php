<?php

declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\ViewEscape;

/** @var array{fields: list<array<string, mixed>>, values: array<string, mixed>} $options */
/** @var string $optionsPanelId */
/** @var string $optionsPanelLabel */
/** @var string $optionsPanelNote */
/** @var string|null $cspNonce */
?>
<aside class="sm-options-panel sm-step-options" id="<?= ViewEscape::escape($optionsPanelId) ?>" aria-label="<?= ViewEscape::escape($optionsPanelLabel) ?>" data-step-options hidden>
    <h4><?= ViewEscape::escape($optionsPanelLabel) ?></h4>
    <script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-step-options-schema><?= ViewEscape::jsonElement(['fields' => $options['fields'], 'values' => $options['values']]) ?></script>
    <div class="sm-step-options-fields" data-step-options-fields data-step-keep="options-fields"></div>
    <?php if ($optionsPanelNote !== ''): ?><p class="sm-step-options-note"><?= OptionName::marked($optionsPanelNote) ?></p><?php endif; ?>
</aside>
