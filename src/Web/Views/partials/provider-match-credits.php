<?php

declare(strict_types=1);

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Web\Presenters\ProviderCredit;
use App\Web\Presenters\ViewEscape;

/**
 * One "Candidates from" line for each metadata provider whose terms ask for a direct link
 * wherever its data shows. A line shows while its region lists that provider's candidates, and
 * `app/provider-match-credits` keeps it so after Search Match fills its results or a decision
 * removes a row. A candidate carries no credit of its own.
 *
 * @param list<string> $listedTypes The provider types whose candidates the region lists as drawn.
 */

/** @var list<string> $listedTypes */
$listedTypes = is_array($listedTypes ?? null) ? $listedTypes : [];
foreach (ConnectionRole::MetadataProvider->types() as $creditedType) {
    $creditUrl = ConnectionTypeCatalog::attributionUrl($creditedType);
    if ($creditUrl === null) {
        continue;
    }
    ?>
    <p class="pm-credit" data-candidates-credit="<?= ViewEscape::escape($creditedType) ?>"<?= in_array($creditedType, $listedTypes, true) ? '' : ' hidden' ?>>
        <?= ProviderCredit::html('Candidates', ConnectionTypeCatalog::attributionName($creditedType) ?? '', ConnectionTypeCatalog::attributionLogo($creditedType) ?? '', '', $creditUrl) ?>
    </p>
    <?php
}
