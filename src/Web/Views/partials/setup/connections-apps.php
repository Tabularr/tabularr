<?php
declare(strict_types=1);

use App\Connections\Registry\Connection;
use App\Connections\Registry\ConnectionOutage;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\Detection\DetectedService;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\Logo;
use App\Web\Presenters\OrDivider;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ViewEscape;

/**
 * The Connections step's apps, which `/setup/connections/discover` answers: one row per
 * connected app with Edit, one row per app that answered on this computer with what it needs
 * to connect, or the empty state when there are neither. Choices for Every Connection comes
 * last, after Add Another Connection, because it holds for every connection rather than for
 * the app above it.
 *
 * A found Plex row signs in through plex.tv, and a found Jellyfin or Emby row signs in with an
 * administrator's username and password, and Jellyfin's also with Quick Connect. Each of the
 * three shows its sign-in, then the line with OR in its middle that the connection dialog draws
 * too, then an API key with its own Connect, so either one connects, and every other found row
 * takes its API key alone. A key's line says where the app shows or makes one and links to that
 * page. `app/setup-connections` connects each through the Connections
 * page's Test and upsert, and a sign-in on another page through the connection dialog.
 *
 * @var list<Connection> $apps
 * @var array<string, ConnectionOutage> $outages
 * @var list<string> $answering The ids of the connected apps that answered the monitor or the step.
 * @var list<string> $silent The ids of the connected apps that did not answer when the step asked.
 * @var list<DetectedService> $found
 * @var list<string> $names The name each found app's connection takes, in the order of `$found`.
 * @var array<string, array{label: string, site: string}> $accountSignIns The button of each type that signs in on another site in place of its key.
 * @var array<string, string> $addressSignIns The button of each type whose sign-in asks the server at its address, such as Use Quick Connect.
 * @var list<string> $loginTypes The types that sign in with a username and password.
 * @var string $browserHost The host the browser reached the app by, which a link to an app on this computer takes.
 * @var list<string> $connectedTypes The type of each connected app, which the comparison of the apps' settings shows first.
 * @var array{scan: array{connections: list<array{name: string, value: \App\Connections\Registry\ScanRequests}>, shared: \App\Connections\Registry\ScanRequests|null, warnings: array<string, string>, example: string}|null, changes: list<array{change: \App\Connections\Registry\ConnectionChange, connections: list<string>, on: list<string>, shared: bool|null}>} $everyConnection
 */

$address = static fn(string $host, int $port): string => (str_contains($host, ':') && !str_starts_with($host, '[') ? '[' . $host . ']' : $host) . ':' . $port;
$mark = static fn(string $type): string => Logo::html(ConnectionTypes::find($type)->logo ?? '', class: 'setup-conn__logo');
$keyLocations = ConnectionTypeCatalog::apiKeyLocations();
// A link opens in the browser, which may run on another computer than the app it names.
$linkAddress = static fn(string $host, int $port): string => $address(
    preg_match('/\A(127\.\d+\.\d+\.\d+|localhost|::1|\[::1\])\z/i', $host) === 1 && ($browserHost ?? '') !== '' ? (string) $browserHost : $host,
    $port,
);
?>
<div class="setup-stack setup-stack--tight">
    <?php if ($apps === [] && $found === []): ?>
        <?= EmptyState::open() ?>
            <?= Icon::Connection->html('empty-state__icon') ?>
            <?= EmptyState::textOpen() ?>
                <p class="empty-state__title">No apps answered on this computer</p>
                <p class="empty-state__hint">Tabularr looked for Plex, Sonarr, Radarr, Lidarr, Bazarr, Jellyfin, and Emby at their usual ports. An app in a container or on another computer is added by its address.</p>
            <?= EmptyState::textClose() ?>
            <button type="button" class="btn btn--primary setup-conns__add" data-action="setup.add-connection"><?= Icon::AddItem->html() ?> Add Connection</button>
        <?= EmptyState::close() ?>
    <?php endif; ?>

    <?php if ($apps !== []): ?>
        <section class="setup-section">
            <h3 class="setup-section__title">Your Apps</h3>
            <div class="setup-conns">
                <?php foreach ($apps as $app): ?>
                    <?php
                    $label = ConnectionTypeCatalog::label($app->type);
                    $fixed = ConnectionTypeCatalog::fixedBaseUrl($app->type);
                    $where = $fixed ?? $address($app->address, $app->port);
                    $hasApiKey = $app->apiKey !== '';
                    $badge = match (true) {
                        !$app->enabled => Badge::html('Off', BadgeTone::Muted, small: true),
                        isset($outages[$app->id]), in_array($app->id, $silent, true) => Badge::html('Not Answering', BadgeTone::Warning, small: true),
                        in_array($app->id, $answering, true) => Badge::html('Connected', BadgeTone::Accent, small: true, dot: true),
                        default => '',
                    };
                    ?>
                    <div class="card card--sm setup-conn">
                        <div class="setup-conn__head">
                            <?= $mark($app->type) ?>
                            <span class="setup-conn__text">
                                <span class="setup-conn__name"><?= ViewEscape::escape(ConnectionTypeCatalog::displayName($app->name, $app->type)) ?></span>
                                <span class="setup-conn__line"><?= ViewEscape::escape($label . ' at ' . $where . '.') ?></span>
                            </span>
                            <?php // The state holds its column when it is empty, so every Edit lines up.?>
                            <span class="setup-conn__state"><?= $badge ?></span>
                            <button type="button" class="btn btn--ghost btn--sm" data-action="setup.edit-connection"
                                    data-conn-id="<?= ViewEscape::escape($app->id) ?>"
                                    data-conn-name="<?= ViewEscape::escape($app->name) ?>"
                                    data-conn-type="<?= ViewEscape::escape($app->type) ?>"
                                    data-conn-enabled="<?= $app->enabled ? '1' : '0' ?>"
                                    data-conn-address="<?= ViewEscape::escape($app->address) ?>"
                                    data-conn-port="<?= (int) $app->port ?>"
                                    data-conn-ssl="<?= $app->ssl ? '1' : '0' ?>"
                                    data-conn-base-url="<?= ViewEscape::escape($app->baseUrl) ?>"
                                    data-conn-web-url="<?= ViewEscape::escape($app->webUrl) ?>"
                                    data-conn-has-api-key="<?= $hasApiKey ? '1' : '0' ?>"
                                    data-conn-key-from-sign-in="<?= $app->keyIsFromSignIn() ? '1' : '0' ?>"
                                    <?php if (ConnectionTypeCatalog::supportsScanRequests($app->type)): ?>
                                    data-conn-scan-requests="<?= ViewEscape::escape($app->scanRequests->value) ?>"
                                    <?php endif; ?>
                                    <?php if (ConnectionTypeCatalog::followsKinds($app->type) !== []): ?>
                                    data-conn-follows="<?= ViewEscape::jsonAttribute((object) $app->follows) ?>"
                                    <?php endif; ?>
                                    <?php if ($app->allowedChanges !== []): ?>
                                    data-conn-allowed-changes="<?= ViewEscape::escape(implode(' ', $app->toArray()['allowed_changes'] ?? [])) ?>"
                                    <?php endif; ?>
                                    aria-label="<?= ViewEscape::escape('Edit ' . ConnectionTypeCatalog::displayName($app->name, $app->type)) ?>">Edit</button>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($found !== []): ?>
        <section class="setup-section">
            <h3 class="setup-section__title">Found on This Computer</h3>
            <p class="setup-section__desc">Each one answered at its usual port. Change the address if yours differs, then connect it.</p>
            <div class="setup-conns">
                <?php foreach ($found as $index => $service): ?>
                    <?php
                    $label = ConnectionTypeCatalog::label($service->type);
                    $connectWith = match (true) {
                        isset($accountSignIns[$service->type]) => 'account',
                        in_array($service->type, $loginTypes, true) => 'login',
                        default => 'key',
                    };
                    $quickConnect = $connectWith === 'login' ? ($addressSignIns[$service->type] ?? null) : null;
                    // The id names the row rather than its place, so focus stays in it when the rows are drawn again.
                    $id = 'setup-found-' . preg_replace('/[^A-Za-z0-9]+/', '-', $service->type . ' ' . $address($service->address, $service->port));
                    $answered = $label . ($service->version !== '' ? ' ' . $service->version : '') . ' answered at ' . $address($service->address, $service->port)
                        . ($service->name !== '' ? ' as ' . $service->name : '') . '.';
                    $location = $keyLocations[$service->type] ?? null;
                    ?>
                    <?php // The script of the step sends the row. The form still posts, so a submit the
                    // script did not take never writes the password or the key into the page's address.?>
                    <form class="card card--sm setup-conn" method="post" data-setup-found
                          data-type="<?= ViewEscape::escape($service->type) ?>"
                          data-name="<?= ViewEscape::escape($names[$index] ?? $label) ?>"
                          data-ssl="<?= $service->ssl ? '1' : '0' ?>"
                          data-server-id="<?= ViewEscape::escape($service->id) ?>"
                          data-connect-with="<?= ViewEscape::escape($connectWith) ?>">
                        <div class="setup-conn__head">
                            <?= $mark($service->type) ?>
                            <span class="setup-conn__text">
                                <span class="setup-conn__name"><?= ViewEscape::escape($label) ?></span>
                                <span class="setup-conn__line"><?= ViewEscape::escape($answered) ?></span>
                                <?php $accountSite = $connectWith === 'account' ? ($accountSignIns[$service->type]['site'] ?? '') : ''; ?>
                                <?php if ($accountSite !== ''): ?>
                                    <?php // The desktop window opens the site's page in the web browser, which says only
                                    // that the sign-in succeeded, so the row says before the click where to go then.
                                    // setup.css shows the line only in the desktop window.?>
                                    <span class="setup-conn__line setup-conn__line--desktop"><?= ViewEscape::escape($accountSignIns[$service->type]['label'] . ' opens ' . $accountSite . ' in your web browser. Once ' . $accountSite . ' says that you signed in, come back to this window.') ?></span>
                                <?php endif; ?>
                            </span>
                            <span class="setup-conn__state"><?= Badge::html('Found', BadgeTone::Info, small: true) ?></span>
                        </div>
                        <?php // A row that signs in shows the sign-in first, then the line with OR in its
                        // middle, then the API key, so the person sees that either one connects. Each
                        // way has its own Connect, which app/setup-connections reads to know which
                        // way to take, and neither field is required, because the other way may be used.?>
                        <?php $choice = $connectWith !== 'key'; ?>
                        <div class="setup-conn__fields<?= $choice ? ' setup-conn__fields--choice' : '' ?>">
                            <div class="field<?= $choice ? ' setup-conn__address' : '' ?>">
                                <label for="<?= ViewEscape::escape($id) ?>-address">Address</label>
                                <input type="text" id="<?= ViewEscape::escape($id) ?>-address" name="address" class="control control--mono" required autocomplete="off" spellcheck="false"
                                       value="<?= ViewEscape::escape($address($service->address, $service->port)) ?>">
                            </div>
                            <?php if ($connectWith === 'account'): ?>
                                <div class="setup-conn__go setup-conn__line-start" data-setup-sign-in-field>
                                    <button type="button" class="btn btn--secondary" data-action="setup.account-sign-in"><?= Icon::Connection->html() ?> <?= ViewEscape::escape($accountSignIns[$service->type]['label'] ?? '') ?></button>
                                </div>
                            <?php elseif ($connectWith === 'login'): ?>
                                <?php // The username and the password post only to the sign-in, never to the save.?>
                                <div class="field setup-conn__line-start" data-setup-sign-in-field>
                                    <label for="<?= ViewEscape::escape($id) ?>-username">Username</label>
                                    <input type="text" id="<?= ViewEscape::escape($id) ?>-username" name="username" class="control" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore>
                                </div>
                                <div class="field" data-setup-sign-in-field>
                                    <label for="<?= ViewEscape::escape($id) ?>-password">Password</label>
                                    <input type="password" id="<?= ViewEscape::escape($id) ?>-password" name="password" class="control" autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore>
                                </div>
                                <div class="setup-conn__go" data-setup-sign-in-field>
                                    <button type="submit" class="btn btn--secondary" data-setup-connect="sign-in"><?= Icon::Connection->html() ?> Connect</button>
                                </div>
                            <?php endif; ?>
                            <?php if ($choice): ?>
                                <p class="field-help setup-conn__help" id="<?= ViewEscape::escape($id) ?>-sign-in-help" data-setup-sign-in-field>
                                    <?php if ($connectWith === 'account'): ?>
                                        <?= ViewEscape::escape($label . ' opens its sign-in page. Tabularr stores the key of the server you pick, and never your password.') ?>
                                    <?php else: ?>
                                        <?= ViewEscape::escape('Sign in as an administrator of ' . $label . '. When the connection is saved, Tabularr creates an API key named Tabularr and stores that key, never your password.') ?>
                                    <?php endif; ?>
                                    <?php if ($quickConnect !== null): ?>
                                        <button type="button" class="btn btn--link btn--sm" data-action="setup.quick-connect"><?= ViewEscape::escape($quickConnect) ?></button>
                                    <?php endif; ?>
                                </p>
                                <?= OrDivider::html() ?>
                            <?php endif; ?>
                            <?php // Read-only until a person focuses it, so a password manager fills nothing in, which app/fill-guard holds.?>
                            <div class="field<?= $choice ? ' setup-conn__key setup-conn__line-start' : '' ?>" data-setup-key-field>
                                <label for="<?= ViewEscape::escape($id) ?>-key">API Key</label>
                                <input type="password" id="<?= ViewEscape::escape($id) ?>-key" name="api_key" class="control control--mono"<?= $choice ? '' : ' required' ?> readonly data-fill-guard autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore<?= $location !== null ? ' aria-describedby="' . ViewEscape::escape($id) . '-key-help"' : '' ?>>
                            </div>
                            <div class="setup-conn__go" data-setup-key-field>
                                <button type="submit" class="btn btn--secondary" data-setup-connect="key"><?= Icon::Connection->html() ?> Connect</button>
                            </div>
                            <?php if ($location !== null): ?>
                                <?php // A media server makes a key on request, a media manager shows the one it has, and a key on another site is found there.?>
                                <p class="field-help setup-conn__help" id="<?= ViewEscape::escape($id) ?>-key-help" data-setup-key-field>
                                    <?= ViewEscape::escape(match (true) {
                                        !$location['on_service'] => 'Find the key under ' . $location['steps'] . '.',
                                        $location['creates'] => 'Create a key in ' . $label . ' under ' . $location['steps'] . '.',
                                        default => 'In ' . $label . ', the key is under ' . $location['steps']
                                            . ($location['earlier_steps'] === '' ? '' : ', and in ' . $label . ' ' . $location['earlier_versions'] . ' under ' . $location['earlier_steps']) . '.',
                                    }) ?>
                                    <?php if ($location['on_service']): ?>
                                        <a class="reference-link" href="<?= ViewEscape::escape(($service->ssl ? 'https://' : 'http://') . $linkAddress($service->address, $service->port) . $location['page']) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape('Open in ' . $label) ?></a>
                                    <?php else: ?>
                                        <a class="reference-link" href="<?= ViewEscape::escape($location['page']) ?>" target="_blank" rel="noopener noreferrer"><?= ViewEscape::escape('Visit ' . preg_replace('/\Awww\./', '', (string) parse_url($location['page'], PHP_URL_HOST))) ?></a>
                                    <?php endif; ?>
                                </p>
                            <?php endif; ?>
                            <?= InlineStatus::html('', StatusTone::Error, small: true, attributes: ['role' => 'alert', 'data-setup-found-status' => true], extra: 'setup-conn__help') ?>
                        </div>
                    </form>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($apps !== [] || $found !== []): ?>
        <div class="setup-add-more">
            <button type="button" class="btn <?= $apps === [] ? 'btn--secondary' : 'btn--ghost' ?>" data-action="setup.add-connection"><?= Icon::AddItem->html() ?> <?= $apps === [] ? 'Add Connection' : 'Add Another Connection' ?></button>
            <span><?= $apps === []
                ? 'An app in a container, on another computer, or on another port.'
                : 'Another Plex server, a Sonarr for 4K, Tdarr, and the rest.' ?></span>
        </div>
    <?php endif; ?>

    <?php // The choices hold for every connection, so they come last, after Add Another Connection,
    // where they cannot be read as the settings of the app above them.?>
    <?php if ($apps !== [] && ($everyConnection['scan'] !== null || $everyConnection['changes'] !== [])): ?>
        <?php include __DIR__ . '/every-connection.php'; ?>
    <?php endif; ?>
</div>
<?php $scanExampleTypes = $connectedTypes; ?>
<?php include __DIR__ . '/../settings/connections/scan-example.php'; ?>
<?php // The comparison under the Metadata section shows the connected apps first, so it follows them.?>
<?php $outOfBand = true; ?>
<?php include __DIR__ . '/matching-apps.php'; ?>
