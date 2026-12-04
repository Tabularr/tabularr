<?php
declare(strict_types=1);

use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The theme the server stored, published for `app/theme-switch` to read.
 *
 * The General page renders it with the theme it just showed the reader, and that page's
 * save sends it back out of band with the theme it validated, so the page in view follows
 * the choice without a reload. The swapped element is the whole message, because a script
 * sent with it would be an inline script in a response, which the Content Security Policy
 * refuses (docs/SECURITY.md).
 *
 * The attribute is `data-applied-theme` rather than `data-theme`. A theme stylesheet
 * selects on `[data-theme="..."]` anywhere in the document, so the second spelling would
 * make this element a theme root for a subtree it has no business coloring.
 *
 * @var string $appliedTheme The theme id, as ThemeDiscovery validated it.
 * @var bool $oob When true, add hx-swap-oob so this fragment replaces the page's element.
 */

$oobAttr = !empty($oob) ? ' hx-swap-oob="true"' : '';
?>
<span id="settings-applied-theme"<?= $oobAttr ?> hidden
      data-applied-theme="<?= ViewEscape::escape(Cast::toString($appliedTheme ?? '')) ?>"></span>
