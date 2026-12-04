<?php
declare(strict_types=1);

use App\Connections\Registry\FolderWatchStatus;
use App\Connections\Registry\ScanRequests;
use App\Core\Utils\Cast;
use App\Web\Presenters\ViewEscape;

/**
 * The connection dialog's folder watching warnings, which name a change from outside Tabularr
 * by {@see ScanRequests::importExample()}, as a JSON block `app/settings-connections` reads
 * each time the dialog shows a warning. The Connections page's table
 * and the Setup Connections step's list of apps include it, because every save answers with one
 * of them again, so the dialog names the media managers that are connected now.
 *
 * @var list<string> $scanExampleTypes The type of each connection, in the stored order.
 * @var string|null $cspNonce
 */
?>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json" data-connection-scan-example><?= ViewEscape::jsonElement([
    'warnings' => (object) FolderWatchStatus::warningsByChoice(ScanRequests::importExample($scanExampleTypes)),
]) ?></script>
