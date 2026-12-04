<?php

declare(strict_types=1);

namespace Site\View;

/**
 * The license and no warranty text of the download page.
 *
 * README and the release post's template in docs/VERSIONING.md carry the same words, and
 * `LicenseDeclarationTest` holds the three together.
 */
final class LicenseText
{
    public const array PARAGRAPHS = [
        'Tabularr is free and open source software, licensed under the GNU Affero General Public License, version 3 or later, with the additional terms in NOTICE. It comes with no warranty, to the extent the law allows.',
        'Tabularr can rename, change, and delete files. Keep backups of anything you cannot replace.',
    ];

    private function __construct() {}
}
