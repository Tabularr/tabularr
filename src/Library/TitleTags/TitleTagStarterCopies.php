<?php

declare(strict_types=1);

namespace App\Library\TitleTags;

use App\Core\Models\Result;

/**
 * What the import of a title tag file asks about the starter Auto Tagging rules, whose forms live
 * with the pages that offer them.
 *
 * An installation upgrades its unchanged copies of a starter rule to the starter's present form
 * once, at the first start after a starter changes. A file written before that upgrade can bring a
 * copy of an earlier form, and an import inserts only what is absent, so the copy would keep the
 * earlier form for good unless the import gives it the present one as it inserts it.
 */
interface TitleTagStarterCopies
{
    /**
     * How far this installation has upgraded its copies, which an export records so that the
     * import that reads the file knows which earlier forms a person could not have left there.
     *
     * @return Result<int>
     */
    public function upgradedVersion(): Result;

    /**
     * The settings to store for an imported rule that is still an unchanged copy of an earlier form
     * of a starter rule, which are the starter's present form, or null for any other rule.
     *
     * @param array<string, mixed> $config the rule's stored settings, decoded
     * @param int $upgradedVersion how far the installation that wrote the file had upgraded its
     *        copies, 0 when the file does not say
     * @return Result<array<string, mixed>|null>
     */
    public function presentFormOf(string $name, array $config, int $upgradedVersion): Result;
}
