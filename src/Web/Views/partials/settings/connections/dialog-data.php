<?php
declare(strict_types=1);

use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Core\Utils\Cast;
use App\Web\Presenters\DetailsKeptWords;
use App\Web\Presenters\ScanRequestsWords;
use App\Web\Presenters\ViewEscape;

/**
 * What the connection dialog knows about each type, from {@see ConnectionTypeCatalog} rather than
 * restated in JS, as a JSON block `app/settings-connections` reads. The Connections page and the
 * setup's Connections step both open the dialog, so both include it.
 *
 * Each map keyed by type is an object even when it is empty, because the script looks a type up
 * in it. Membership of `scanRequestDefaults` is also whether the dialog shows Scan Requests. The
 * folder watching warnings depend on the connected apps, so `scan-example.php` gives them
 * beside the list of connections, which every save draws again. `startingChanges` names the
 * permissions a new connection starts with on, as setup's Choices for Every Connection saved them,
 * which the dialog checks on a new connection of a type that offers them. `scanRequestOptions` and
 * `detailsKeptOptions` are the choices of those two menus by type, each with its description,
 * because the descriptions name the chosen service.
 *
 * @var string|null $cspNonce
 * @var list<string>|null $startingChanges
 */
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" id="connection-dialog-data"><?= ViewEscape::jsonElement([
    'defaultPorts'        => (object) ConnectionTypeCatalog::defaultPorts(),
    'scanRequestDefaults' => (object) ConnectionTypeCatalog::scanRequestDefaults(),
    'scanRequestOptions'  => (object) ScanRequestsWords::optionsByType(),
    'detailsKeptOptions'  => (object) DetailsKeptWords::optionsByType(),
    'changes' => (object) ConnectionTypeCatalog::changesByType(),
    'mediaServerTypes'    => ConnectionRole::MediaServer->types(),
    'basePathExamples'    => (object) ConnectionTypeCatalog::basePathExamples(),
    'keylessTypes'        => ConnectionTypeCatalog::keylessTypes(),
    'fixedUrlTypes'       => (object) ConnectionTypeCatalog::fixedBaseUrlTypes(),
    'follows'             => (object) ConnectionTypeCatalog::followsByType(),
    'startingChanges'     => $startingChanges ?? [],
]) ?></script>
