<?php

declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\OptionName;

/**
 * The body of the Tag Sets view: the preset browser of tag sets, with Tabularr's own under Included
 * and people's under Online, which `app/preset-browser` draws.
 *
 * @param list<array{id: string, name: string, category: string, description: string, keywords: list<string>}> $includedSets
 * @param string $includedError why the included sets could not be read
 */

/** @var list<array{id: string, name: string, category: string, description: string, keywords: list<string>}> $includedSets */
$includedSets = is_array($includedSets ?? null) ? $includedSets : [];
$includedError = is_string($includedError ?? null) ? $includedError : '';
?>
<div id="ttag-sets" class="ttag-sets" data-ttag-sets>
    <?php if ($includedError !== ''): ?>
        <?= Callout::html(OptionName::marked('The tag sets that come with Tabularr could not be read. ' . $includedError), CalloutTone::Danger, Icon::StatusError, attributes: ['role' => 'alert']) ?>
    <?php endif; ?>
    <?php include __DIR__ . '/../../media-table/builder-preset-browser-page.php'; ?>
</div>
