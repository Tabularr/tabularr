<?php

declare(strict_types=1);

use App\Web\Presenters\SiteIdLink;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * One side of the IDs on Other Sites row of a title's Details or comparison, or of an ID row of
 * the differences a Confirm lists: each ID the side holds, one on each line, with the site's name
 * as a link to the title's page there, the ID as text, and the copy button that copies the ID, or
 * the side's text, such as None, where it holds no ID. An ID whose site has no page for it is
 * written without a link, and one whose provider answered it no longer holds it says so.
 *
 * @var list<array{label: string, id: string, url: string, gone?: bool}> $idLinks The side's IDs, each with its site's name and its page's address.
 * @var string $idText The side's text, shown when it holds no ID.
 * @var bool $idCut Whether the cell cuts a long text, which then names itself whole in its title.
 */

$idLinks = is_array($idLinks ?? null) ? $idLinks : [];
$idText = (string) ($idText ?? '');
$idCut = ($idCut ?? false) === true;
?>
<?php if ($idLinks === [] && $idCut): ?><span<?= ValueTitle::attribute($idText) ?>><?= ViewEscape::escape($idText) ?></span><?php elseif ($idLinks === []): ?><?= ViewEscape::escape($idText) ?><?php else: ?><?php foreach ($idLinks as $idLink): ?><span class="pm-id-line"><?= SiteIdLink::withCopy($idLink['label'], $idLink['id'], $idLink['url'], ($idLink['gone'] ?? false) === true, wholeLine: true) ?></span><?php endforeach; ?><?php endif; ?>
