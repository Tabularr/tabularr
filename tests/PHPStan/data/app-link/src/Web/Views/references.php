<?php
declare(strict_types=1);

use App\Web\Config\AppDestination;
use App\Web\Config\SettingsDestination;
use App\Web\Presenters\AppLink;
?>
<p>
<a href="/settings/status?setting=status.health#health">Status</a>
<a href='/settings/trash'>Trash</a>
<a href="/tasks?job=42">Dashboard</a>
<a href="/staged">Staged files</a>
<a
 href="/settings/security">Security</a>
</p>
<?php
$job = 42;
$title = 'Example';
echo '<a href="/settings/logs">Logs</a>';
echo "<a href='/settings/tasks'>{$title}</a>";
echo '<a href="/settings/tags?view=group:' . $job . '">Group</a>';
?>
<?= AppLink::html(SettingsDestination::Status, section: 'health') ?>
<a href="<?= htmlspecialchars(AppLink::url(AppDestination::Staged), ENT_QUOTES, 'UTF-8') ?>">Staged files</a>
<a href="/settings/trash/table">Table endpoint</a>
<a href="/settings/status/health">Health endpoint</a>
<a href="https://example.com/settings/status">External page</a>
<button hx-post="/settings/tasks">Save</button>
<div data-href="/settings/status">Data</div>
<!-- <a href="/settings/status">Comment</a> -->
<a href="/settings/search">Search endpoint</a>
<?php
$attributes = ['href' => '/settings/libraries'];
$allowedAttributes = ['href' => AppLink::url(SettingsDestination::Libraries)];
?>
<a href="<?= '/settings/status' ?>">PHP literal</a>
