<?php
declare(strict_types=1);

use App\Config\Deployment\WebServerSize;
use App\Core\Utils\Cast;
use App\Web\Config\Icon;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\SettingsUnitChip;
use App\Web\Presenters\ViewEscape;

/**
 * Web Server section of the General settings page: the web workers and the PHP threads. Both
 * rows are advanced, so the section goes with the Show advanced switch. A field an environment
 * variable decides is read only and posts nothing, because the variable wins at every start. All
 * variables and closures below are inherited from the page.
 *
 * @var callable(string): (string|null) $val    Stored value for a config key (null when unset).
 * @var callable(string): string        $def    Official default for a config key.
 * @var callable(string, string, string=): (int|string) $bound A registry min/max bound for a
 *      number field, as an int, or the given fallback when the key declares none.
 * @var callable(string ...): string    $adv    Marks a row advanced (' data-advanced' or '').
 * @var callable(string, string=): string $sectionHead Renders a section header from `$shellSections`.
 * @var WebServerSize|null $webServerSize
 * @var bool $workerMode
 */
$webServerSize = ($webServerSize ?? null) instanceof WebServerSize ? $webServerSize : null;
$workerMode = (bool) ($workerMode ?? true);
?>
<section class="settings-section" id="web-server"<?= $adv('server.worker_count', 'server.php_threads') ?>>
    <?= $sectionHead('web-server') ?>
    <div class="card">

        <div class="settings-row" data-setting-key="server.worker_count"<?= $adv('server.worker_count') ?>>
            <div class="settings-row-key">
                <strong>Web Workers</strong>
                <span class="settings-row-desc">Tabularr answers this many pages and actions at once, and the rest wait for a worker. More workers help when many pages load at once and the processor has cores to spare, and they slow every page when it has none. Each added worker uses about 100 MB of memory. A change takes effect when Tabularr restarts, and the <code>TABULARR_WEB_WORKERS</code> environment variable, when it is set, overrides this setting.</span>
                <?php if (!$workerMode): ?>
                    <div class="settings-row-extra">
                        <?= Callout::html('Worker mode is off in config.json, so there are no web workers and the PHP threads answer every page.', CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                    </div>
                <?php endif; ?>
                <?php foreach ($webServerSize->notes ?? [] as $note): ?>
                    <div class="settings-row-extra">
                        <?= Callout::html(ViewEscape::escape($note), CalloutTone::Warning, Icon::StatusWarning, small: true) ?>
                    </div>
                <?php endforeach; ?>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php if ($webServerSize?->workersFromEnvironment === true): ?>
                    <?php $environmentField = ['value' => $webServerSize->workers, 'label' => 'Web Workers', 'variable' => WebServerSize::WORKERS_VARIABLE]; include __DIR__ . '/../_environment-field.php'; ?>
                <?php else: ?>
                    <div class="control-affix control-affix--with-unit">
                        <input type="number" class="control" name="server.worker_count" step="1" required
                               min="<?= $bound('server.worker_count', 'min') ?>"
                               max="<?= $bound('server.worker_count', 'max') ?>"
                               value="<?= ViewEscape::escape(Cast::toString($val('server.worker_count') ?? $def('server.worker_count'))) ?>">
                        <?= SettingsUnitChip::html('workers') ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

        <div class="settings-row" data-setting-key="server.php_threads"<?= $adv('server.php_threads') ?>>
            <div class="settings-row-key">
                <strong>PHP Threads</strong>
                <span class="settings-row-desc">PHP threads run beside the web workers and answer no pages, so adding more makes nothing faster, and each idle thread uses almost no memory. When worker mode is off in config.json, the PHP threads answer every page instead. A change takes effect when Tabularr restarts, and the <code>TABULARR_PHP_THREADS</code> environment variable, when it is set, overrides this setting.</span>
            </div>
            <div class="settings-row-value settings-row-value--stack">
                <?php if ($webServerSize?->threadsFromEnvironment === true): ?>
                    <?php $environmentField = ['value' => $webServerSize->phpThreads, 'label' => 'PHP Threads', 'variable' => WebServerSize::THREADS_VARIABLE]; include __DIR__ . '/../_environment-field.php'; ?>
                <?php else: ?>
                    <div class="control-affix control-affix--with-unit">
                        <input type="number" class="control" name="server.php_threads" step="1" required
                               min="<?= $bound('server.php_threads', 'min') ?>"
                               max="<?= $bound('server.php_threads', 'max') ?>"
                               value="<?= ViewEscape::escape(Cast::toString($val('server.php_threads') ?? $def('server.php_threads'))) ?>">
                        <?= SettingsUnitChip::html('threads') ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>

    </div>
</section>
