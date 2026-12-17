<?php
declare(strict_types=1);

use App\Config\ServiceIconCatalog;
use App\Connections\Registry\ConnectionChange;
use App\Connections\Registry\ConnectionFolderTimes;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeCatalog;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\DetailsKept;
use App\Connections\Registry\ScanRequests;
use App\Core\AppVersion;
use App\Core\Utils\Cast;
use App\Core\Utils\ListWords;
use App\Core\Utils\TitleCase;
use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\ConnectionChangeHelp;
use App\Web\Presenters\DetailsKeptWords;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\ModalChrome;
use App\Web\Presenters\OptionLines;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\OrDivider;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ToggleSwitch;
use App\Web\Presenters\ViewEscape;

/**
 * The add or edit connection dialog of the Connections settings page.
 * A new connection starts on the kind picker, a page of kinds and then that kind's
 * services, and a chosen service opens the form with its type in a hidden input. An edit
 * opens on the form, since the type never changes. `app/settings-connections` fills the
 * form from the chosen row's `.connection-row-name` dataset, the type decides the port and
 * the wording under it, and the form posts to the upsert endpoint, which answers with the
 * table into `#connection-list`. A type with a fixed internet base URL hides and disables every `data-network-field`, because it has no address,
 * port or path, and a type that never sits under a URL path hides Base URL Path the same way.
 * Every `data-connection-type-label` takes the chosen service's name. The API key field opens
 * blank on an edit, and its reveal button requests the stored value explicitly. A new media
 * server's save goes on to the library paths step below the form. It renders only markup, so
 * it inherits nothing from the page.
 *
 * The finder above the kind picker lists the services found on this computer or on a host the
 * user names, and one of them opens the form filled in. Under the key, the dialog names where
 * the chosen service shows its key. A media server that offers a sign-in, such as Sign In with
 * Plex or a Jellyfin administrator's username and password, shows it in an Account row, then a
 * line with OR in its middle, then the API Key row, so the person sees that either one connects.
 * A key a sign-in gets stays on the server, and the form posts only its grant in `api_key_grant`.
 * A sign-in that finds the address, as Plex's does, sits in the Account row under Display Name,
 * and one that needs the address sits in the Account row after Web URL, and the OR line and the
 * key row follow the row in use. The username and the password have no name, so the form never
 * posts them, and only the sign-in sends them.
 * `app/connection-autofill` runs all three from the `connection-autofill-data` block.
 *
 * @var array<string, array{label: string, returns_here: bool, needs_address: bool, site: string}> $connection_sign_ins
 * @var list<string> $connection_login_types The types that sign in with a username and password.
 */

/** What each kind does for the app, on its card and above its services. */
$kindLines = [
    ConnectionRole::MediaManager->name => 'Supply titles, folders, and episode or track lists, and rescan after Tabularr changes their files.',
    ConnectionRole::SubtitleManager->name => 'Report the subtitles they download, with the provider and the score of each, so the New Subtitles page shows where a subtitle came from.',
    ConnectionRole::MediaServer->name => 'Supply posters and server metadata, take scan requests, and report playback so tasks skip a file in use.',
    ConnectionRole::Processing->name => 'Report the files they are converting, so tasks leave those files alone.',
    ConnectionRole::MetadataProvider->name => 'Look up titles on the internet, by the IDs your other services hold or by title and year.',
];
/** The kinds a subtitle manager type follows a media manager of, with the label of that media manager. */
$followsRows = [];
// The services that follow one, which names the choice that leaves it to their settings.
$followsService = ListWords::joined(array_map(ConnectionTypeCatalog::label(...), array_keys(ConnectionTypeCatalog::followsByType())), 'or');
// The choice that leaves the connection to the service's own settings, such as "As Set in Bazarr".
$followsAsSet = 'As Set in ' . $followsService;
foreach (ConnectionTypeCatalog::followsByType() as $followsKinds) {
    foreach ($followsKinds as $followsKind) {
        $followsRows[$followsKind['kind']] ??= $followsKind['label'];
    }
}
$connectionSignIns = is_array($connection_sign_ins ?? null) ? $connection_sign_ins : [];
$loginTypes = is_array($connection_login_types ?? null) ? array_values(array_filter($connection_login_types, 'is_string')) : [];
// What the Account row says for each type that signs in, which is only what the sign-in needs,
// because the OR line under the row already says that the key below connects too. The key's own
// line says where a key is.
$signInHelp = [];
// The desktop window opens a sign-in on another site in the web browser, whose page says only
// that the sign-in succeeded, so the row says there, before the click, to come back to the window.
$signInHelpInBrowser = [];
foreach (array_unique([...array_keys($connectionSignIns), ...$loginTypes]) as $signInType) {
    $signInLabel = ConnectionTypeCatalog::label($signInType);
    $choice = $connectionSignIns[$signInType] ?? null;
    $signInHelp[$signInType] = match (true) {
        $choice !== null && !$choice['needs_address'] => $choice['label'] . ' opens the ' . $signInLabel . ' sign-in page, where you choose your server. Tabularr fills in its address and stores its key, never your password.',
        in_array($signInType, $loginTypes, true) => 'Sign in as an administrator of the ' . $signInLabel . ' server at the address above, with your username and password'
            . ($choice !== null ? ' or with ' . preg_replace('/\AUse /', '', $choice['label']) : '')
            . '. When you save the connection, Tabularr creates an API key named Tabularr and stores that key, never your password.',
        default => 'Sign in to the ' . $signInLabel . ' server at the address above. When you save the connection, Tabularr stores the key it gets, never your password.',
    };
    if ($choice !== null && $choice['returns_here'] && !$choice['needs_address'] && $choice['site'] !== '') {
        $signInHelpInBrowser[$signInType] = $choice['label'] . ' opens ' . $choice['site'] . ' in your web browser. Once ' . $choice['site']
            . ' says that you signed in, come back to this window, where you choose your server. Tabularr fills in its address and stores its key, never your password.';
    }
}
$kindPickerId = 'connection-kind-picker';
$kindPickerFill = true;
$kindPickerLead = 'Choose the kind of service to connect.';
$kindPickerKinds = [];
foreach (ConnectionRole::cases() as $role) {
    $services = [];
    foreach ($role->types() as $type) {
        $descriptor = ConnectionTypes::find($type);
        if ($descriptor === null) {
            continue;
        }
        // A tile's note names what a media manager holds, which tells the three apart. No other
        // tile has one, because the form after it says whether its key is needed.
        $note = $descriptor->libraryKind?->titlePluralLabel() ?? '';
        $services[] = [
            'value' => $type,
            'label' => $descriptor->label,
            'note'  => $note,
            'logo'  => ServiceIconCatalog::logo($type),
        ];
    }
    $kindPickerKinds[] = [
        'key'      => strtolower($role->name),
        'name'     => $role->pluralLabel(),
        'singular' => $role->label(),
        'title'    => 'Add ' . TitleCase::apply($role->label()),
        'line'     => $kindLines[$role->name],
        'services' => $services,
    ];
}
?>
<div id="connection-modal" class="modal-backdrop" hidden>
    <div class="modal-content modal-size--lg connection-modal-content" role="dialog" aria-modal="true"
         aria-labelledby="connection-modal-title">
        <div class="modal-header">
            <div class="modal-header__main modal-header__main--icon">
                <?php // The plug while a kind or a service is being chosen, and the chosen
                // service's logo from its tile once the form shows.?>
                <div id="connection-modal-mark"><?= ModalChrome::titleIcon(Icon::Connection) ?></div>
                <?= ModalChrome::title('Add Connection', id: 'connection-modal-title') ?>
                <p class="modal-header__subtitle" id="connection-modal-subtitle" hidden></p>
            </div>
            <?= ModalChrome::help(HelpDialog::Connection, $helpTopics ?? null) ?>
            <?= ModalChrome::close(attributes: ['id' => 'close-connection-modal']) ?>
        </div>
        <div class="modal-body">
            <?php // Shown on the kinds page of a new connection. It asks this computer when the
            // dialog opens, and a host typed below when Search is pressed.?>
            <section id="connection-finder" class="connection-finder" aria-labelledby="connection-finder-title" hidden>
                <div class="connection-finder__head">
                    <h3 class="connection-finder__title" id="connection-finder-title">Found Services</h3>
                    <form id="connection-finder-form" class="connection-finder__host">
                        <label class="sr-only" for="connection-finder-host">Host to Search</label>
                        <input type="text" id="connection-finder-host" class="control" autocomplete="off" spellcheck="false"
                               placeholder="Another host" aria-describedby="connection-finder-status">
                        <button type="submit" class="btn btn--ghost">Search</button>
                    </form>
                </div>
                <p class="field-help" id="connection-finder-status" role="status" aria-live="polite"></p>
                <div id="connection-finder-results" class="connection-finder__results"></div>
            </section>
            <?php include __DIR__ . '/../../kind-picker.php'; ?>
            <form id="connection-form" class="modal-form-grid modal-form-grid--described modal-form-grid--balanced"
                  hx-post="/settings/connections/upsert"
                  hx-target="#connection-list"
                  hx-swap="innerHTML"
                  data-hx-after-request="connections.settle-form"
                  data-form-id="connection-form"
                  data-modal-id="connection-modal"
                  data-message-id="connection-modal-message"
                  data-refresh-on-save="#connection-edit-index" method="post">
                <input type="hidden" id="connection-edit-index" name="_prev_id" value="">
                <input type="hidden" id="connection-id" name="id" value="">
                <?php // The missing connection Add Again brings back with its data.?>
                <input type="hidden" id="connection-missing-key" name="_missing_key" value="">
                <?php // The kind picker sets the type before the form shows. It decides the
                // port, the key row and half the wording below, and never changes after
                // saving.?>
                <input type="hidden" id="connection-type" name="type" value="">
                <?php // The name sets the ID of a new connection, so a name whose ID another
                // connection holds is refused at Save and marked here. The help says so
                // before the first Save.?>
                <div class="field modal-form-row">
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-name">Display Name</label>
                        <p class="modal-form-desc" id="connection-name-help">
                            <span data-connection-name-help="new">Names the connection in lists and sets its ID, which never changes. A second <span data-connection-type-label></span> needs a name of its own, such as <span data-connection-type-label></span> 4K.</span>
                            <span data-connection-name-help="edit" hidden>Renaming keeps the connection's ID, so its links and history stay.</span>
                        </p>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" id="connection-name" name="name" class="control" required
                               autocomplete="off" aria-describedby="connection-name-error connection-name-help">
                        <?= InlineStatus::html('', StatusTone::Error, small: true, attributes: ['id' => 'connection-name-error', 'role' => 'alert']) ?>
                    </div>
                </div>
                <?php // app/connection-autofill moves #connection-sign-in here for a sign-in that
                // finds the address, and shows the row.?>
                <div class="field modal-form-row" id="connection-sign-in-row" hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label"><span data-connection-type-label></span> Account</span>
                        <p class="modal-form-desc" data-connection-sign-in-help></p>
                        <p class="modal-form-desc" data-connection-sign-in-replaces hidden>Signing in again at this address deletes the key that Tabularr created when you signed in before, so a program you copied that key into stops connecting.</p>
                    </div>
                    <div class="modal-form-control" id="connection-sign-in-first"></div>
                </div>
                <div class="field modal-form-row" data-network-field>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-address">Address or Host</label>
                        <p class="modal-form-desc" id="connection-address-hint">A hostname or IP address, without http:// or a port.</p>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" id="connection-address" name="address" required
                               aria-describedby="connection-address-hint">
                    </div>
                </div>
                <?php // No prefilled value, because a wrong number already in the field
                // looks like something the app knows. The chosen type fills it in. See
                // settings-connections.js and ConnectionTypeCatalog.?>
                <div class="field modal-form-row" data-network-field>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-port">Port</label>
                    </div>
                    <div class="modal-form-control">
                        <input type="number" id="connection-port" name="port" required min="1" max="65535">
                    </div>
                </div>
                <?php // The example comes from ConnectionTypeCatalog::basePathExamples(), which
                // also leaves out a type that never sits under a path, such as Plex.?>
                <div class="field modal-form-row" data-network-field data-base-path-field>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-base-url">Base URL Path</label>
                        <p class="modal-form-desc" id="connection-base-url-hint">Fill this in only when you open <span data-connection-type-label></span> at an address like <code data-connection-base-path-example></code>. Most setups leave it blank.</p>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" id="connection-base-url" name="base_url"
                               aria-describedby="connection-base-url-hint">
                    </div>
                </div>
                <?php // The field feeds the "Open in Sonarr" links on a title, and it
                // needs a whole URL. A bare hostname is pasted straight into an href and
                // the browser reads it as a path, producing links like
                // http://localhost:7676/media-server.example.com/movie/127544.?>
                <div class="field modal-form-row" data-network-field>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-web-url">Web URL</label>
                        <p class="modal-form-desc" id="connection-web-url-hint">
                            Tabularr builds its "open this title in …" links from the address you
                            open this service at in a browser. Include <code>http://</code> or
                            <code>https://</code>, and the port, unless you reach the service through a
                            proxy on the default port. Leave it blank to use the address above.
                        </p>
                    </div>
                    <div class="modal-form-control">
                        <input type="text" id="connection-web-url" name="web_url"
                               aria-describedby="connection-web-url-hint"
                               hx-post="/settings/connections/validate-web-url"
                               hx-trigger="input changed delay:500ms"
                               <?php // `type` and `api_key` ride along so the check can go past
                               // syntax and ask whether this URL leads to the kind of service
                               // the connection claims. A Sonarr and a Radarr sit on one host
                               // a port apart, and pointing a connection at its neighbor
                               // produces links that open the wrong app. See
                               // WebUrlIdentityProbe, which never blocks the save. Only a key
                               // typed into the field travels, never the stored one, because
                               // this calls a URL the request names.?>
                               hx-params="web_url,type,api_key"
                               hx-target="#connection-web-url-status"
                               hx-swap="innerHTML">
                        <div class="dir-status" id="connection-web-url-status"></div>
                    </div>
                </div>
                <?php // app/connection-autofill moves #connection-sign-in here for a sign-in that
                // asks the server at the address above, and shows the row.?>
                <div class="field modal-form-row" id="connection-sign-in-row-after" hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label"><span data-connection-type-label></span> Account</span>
                        <p class="modal-form-desc" data-connection-sign-in-help></p>
                        <p class="modal-form-desc" data-connection-sign-in-replaces hidden>Signing in again at this address deletes the key that Tabularr created when you signed in before, so a program you copied that key into stops connecting.</p>
                    </div>
                    <div class="modal-form-control" id="connection-sign-in-after"></div>
                </div>
                <?php // The line with OR between the shown Account row and the API Key row, so a
                // person sees that either one connects. app/connection-autofill moves it and the
                // key row right under the Account row in use, which for Plex is the row under
                // Display Name, and brings both back here for a type that signs in nowhere.?>
                <?= OrDivider::html(['id' => 'connection-sign-in-or', 'hidden' => true]) ?>
                <?php // The field opens blank even when the connection has a key. The reveal
                // button requests one key through a CSRF-protected POST, and the server reads
                // the stored key by connection id when this arrives blank. The Remove button
                // is how a key is cleared, since blank means "keep". A type that has no
                // keys hides the row.?>
                <div class="field modal-form-row" id="connection-api-key-row">
                    <?php // The badge and the field's placeholder say at a glance that a type this
                    // build carries a key for needs none of its own. settings-connections.js
                    // shows both with the help line below.?>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-api-key">
                            API Key
                            <?= Badge::html('Optional', BadgeTone::Success, small: true, attributes: ['data-api-key-help' => 'build-key', 'hidden' => true]) ?>
                        </label>
                        <p class="modal-form-desc" data-api-key-help="build-key" hidden>Blank uses the key this build carries.</p>
                        <p class="modal-form-desc" data-api-key-help="own-key" hidden>This build carries no key for this service, so it needs one of your own.</p>
                        <?php // Where the chosen service shows its key, from its descriptor. The link
                        // opens that page at the address entered above, or on the provider's site.?>
                        <p class="modal-form-desc" id="connection-api-key-location" hidden>
                            <span id="connection-api-key-location-text"></span>
                            <a id="connection-api-key-location-link" class="reference-link" target="_blank" rel="noopener noreferrer" hidden></a>
                        </p>
                    </div>
                    <div class="modal-form-control">
                        <?php // A browser fills a saved sign-in into a password field it takes for a
                        // sign-in, so the field says it takes a new secret, and some browsers fill
                        // one even so. The field is read-only until a person focuses it, because no
                        // browser fills a read-only field, which app/fill-guard holds. Its
                        // placeholder says whether a key is saved or signed in, without the key.?>
                        <div class="control-join has-end">
                            <input type="password" id="connection-api-key" name="api_key" class="control" readonly data-fill-guard
                                   autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore
                                   aria-describedby="connection-api-key-hint">
                            <button type="button" id="connection-api-key-reveal"
                                    class="btn btn--icon control-join__end"
                                    data-tooltip="Show API key" aria-label="Show API key" aria-pressed="false">
                                <i class="<?= Icon::RevealHidden->classes() ?>" aria-hidden="true"></i>
                            </button>
                        </div>
                        <input type="hidden" id="connection-api-key-cleared" name="api_key_cleared" value="0">
                        <input type="hidden" id="connection-api-key-grant" name="api_key_grant" value="">
                        <p class="field-help" id="connection-api-key-hint" hidden>
                            <span id="connection-api-key-hint-text">A key is saved. Leave this blank to keep it.</span>
                            <button type="button" id="connection-api-key-clear" class="connection-secret-clear">
                                Remove the Saved Key
                            </button>
                        </p>
                        <?php // The chosen service's sign-in, which app/connection-autofill moves into
                        // an Account row. Its key stays on the server, and the form carries the
                        // grant naming it in api_key_grant above.?>
                        <div class="connection-sign-in" id="connection-sign-in" hidden>
                            <div class="connection-sign-in__password" id="connection-sign-in-password" hidden>
                                <div class="connection-sign-in__field">
                                    <label class="connection-sign-in__label" for="connection-sign-in-username">Username</label>
                                    <input type="text" id="connection-sign-in-username" class="control" autocomplete="off" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore>
                                </div>
                                <div class="connection-sign-in__field">
                                    <label class="connection-sign-in__label" for="connection-sign-in-secret">Password</label>
                                    <input type="password" id="connection-sign-in-secret" class="control" autocomplete="new-password" spellcheck="false" data-1p-ignore data-lpignore="true" data-bwignore>
                                </div>
                            </div>
                            <div class="connection-sign-in__actions">
                                <button type="button" class="btn btn--ghost" id="connection-sign-in-password-submit" data-action="connections.sign-in-password" hidden>Sign In</button>
                                <button type="button" class="btn btn--ghost" id="connection-sign-in-start" data-action="connections.sign-in-start"></button>
                                <button type="button" class="btn btn--ghost" id="connection-sign-in-continue" data-action="connections.sign-in-finish" hidden>Continue</button>
                            </div>
                            <p class="field-help connection-sign-in__code" id="connection-sign-in-code" hidden>
                                Enter <code class="connection-sign-in__code-value" id="connection-sign-in-code-value"></code> under Quick Connect in <span data-connection-type-label></span>, then select <?= OptionName::html('Continue') ?>.
                                <a id="connection-sign-in-approve" class="reference-link" target="_blank" rel="noopener noreferrer">Open Quick Connect</a>
                            </p>
                            <p class="field-help" id="connection-sign-in-status" role="status" aria-live="polite" hidden></p>
                            <div class="connection-sign-in__servers" id="connection-sign-in-servers" role="group" aria-label="Servers" hidden></div>
                        </div>
                    </div>
                </div>
                <?php // Each switch is preceded by a hidden "0" of the same name. An unchecked
                // checkbox posts nothing, and the controller reads an absent `enabled` as
                // true, so without the hidden input turning Enabled off and saving would
                // turn the connection back on. The hidden input makes the field always
                // present, and the checked switch overwrites it because it comes later in the
                // form.?>
                <div class="field modal-form-row modal-form-row--check modal-form-row--switch">
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="connection-enabled-label">Enabled</span>
                        <p class="modal-form-desc" id="connection-enabled-help">Off keeps the connection and its data, and <?= ViewEscape::escape(AppVersion::NAME) ?> asks nothing of the service.</p>
                    </div>
                    <div class="modal-form-control">
                        <?= ToggleSwitch::html(true, ['id' => 'connection-enabled', 'name' => 'enabled', 'value' => '1', 'aria-labelledby' => 'connection-enabled-label', 'aria-describedby' => 'connection-enabled-help'], small: true, hidden: ['name' => 'enabled', 'value' => '0']) ?>
                    </div>
                </div>
                <div class="field modal-form-row modal-form-row--check modal-form-row--switch" data-network-field>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="connection-ssl-label">Use SSL</span>
                        <p class="modal-form-desc" id="connection-ssl-help">Tabularr connects with https://. Turn this on for a service that answers only on https://.</p>
                    </div>
                    <div class="modal-form-control">
                        <?= ToggleSwitch::html(false, ['id' => 'connection-ssl', 'name' => 'ssl', 'value' => '1', 'aria-labelledby' => 'connection-ssl-label', 'aria-describedby' => 'connection-ssl-help'], small: true, hidden: ['name' => 'ssl', 'value' => '0']) ?>
                    </div>
                </div>
                <?php // The label and the help name the chosen service. One help set is a media
                // server's and one a media manager's, and the script shows the one that fits. A
                // media server's follow-up reads have no control, so its help says what they do.?>
                <div class="field modal-form-row" id="connection-scan-requests-row" hidden>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-scan-requests-input"><span data-connection-type-label></span> Scan Requests</label>
                        <p class="modal-form-desc" data-scan-requests-help="media_server">Asks <span data-connection-type-label></span> to scan a folder when its files change, so new files appear in <span data-connection-type-label></span> without waiting for its own scan. <?= ViewEscape::escape(AppVersion::NAME) ?> then reads each changed title again until <span data-connection-type-label></span> lists its new files.</p>
                        <p class="modal-form-desc" data-scan-requests-help="media_server"><?= OptionLines::html('', [
                            ScanRequests::App->label() => 'covers moves, renames, deletes, and task output.',
                            ScanRequests::All->label() => 'also covers the changes from outside Tabularr that a library scan finds, when the scan changes videos, audio, or subtitles in 25 of its folders or fewer.',
                        ]) ?></p>
                        <p class="modal-form-desc" data-scan-requests-help="media_manager" hidden>Asks <span data-connection-type-label></span> to rescan a title when its files change, so <span data-connection-type-label></span> keeps pointing at the right files.</p>
                        <p class="modal-form-desc" data-scan-requests-help="media_manager" hidden><?= OptionLines::html('', [
                            ScanRequests::App->label() => 'covers moves, renames, deletes, task output, folder path updates, and trashed files.',
                            ScanRequests::All->label() => 'also covers changed files a library scan finds that the media manager has not listed.',
                        ]) ?></p>
                    </div>
                    <div class="modal-form-control">
                        <div id="connection-scan-requests" data-combo="<?= ViewEscape::jsonAttribute([
                            'name' => 'scan_requests',
                            'value' => 'off',
                            'disabled' => true,
                            'options' => array_map(static fn(ScanRequests $choice): array => [
                                'value' => $choice->value, 'label' => $choice->label(),
                            ], ScanRequests::cases()),
                        ]) ?>"></div>
                        <p class="field-help" id="connection-folder-watch-warning" role="status" hidden></p>
                    </div>
                </div>
                <?php // Whether Tabularr sets the modified time of a title folder it moved or renamed. The
                // script shows the row for the types that offer it, which the row names, and enables its
                // field only then, so any other type posts nothing. It is on unless a person turns it off.?>
                <div class="field modal-form-row modal-form-row--check modal-form-row--switch" id="connection-folder-times-row"
                     data-folder-times-types="<?= ViewEscape::escape(implode(' ', ConnectionTypeCatalog::folderTimesTypes())) ?>" hidden>
                    <div class="modal-form-key">
                        <span class="modal-form-label" id="connection-folder-times-label"><?= ViewEscape::escape(ConnectionFolderTimes::LABEL) ?></span>
                        <p class="modal-form-desc" id="connection-folder-times-help"><?= ViewEscape::escape(ConnectionFolderTimes::DESCRIPTION) ?></p>
                    </div>
                    <div class="modal-form-control">
                        <?= ToggleSwitch::html(
                            true,
                            ['id' => 'connection-folder-times', 'name' => ConnectionFolderTimes::FIELD, 'value' => '1', 'disabled' => true, 'aria-labelledby' => 'connection-folder-times-label', 'aria-describedby' => 'connection-folder-times-help'],
                            small: true,
                            hidden: ['name' => ConnectionFolderTimes::FIELD, 'value' => '0', 'disabled' => true],
                        ) ?>
                    </div>
                </div>
                <?php // How much of the provider's answer the connection keeps. The script shows the row
                // for the types that offer it, which the row names, and enables its field only then,
                // so any other type posts nothing.?>
                <div class="field modal-form-row" id="connection-details-kept-row"
                     data-details-types="<?= ViewEscape::escape(implode(' ', ConnectionTypeCatalog::detailsTypes())) ?>" hidden>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="connection-details-kept-input"><?= ViewEscape::escape(DetailsKept::SETTING) ?></label>
                        <?php // Each provider keeps different lists, so each has its own choices and its own
                        // closed list of what Detailed adds, which the script shows for the chosen type.
                        foreach (ConnectionTypeCatalog::detailsTypes() as $detailsType): ?>
                        <div data-details-help="<?= ViewEscape::escape($detailsType) ?>" hidden>
                            <p class="modal-form-desc"><?= DetailsKeptWords::choicesHtml($detailsType) ?></p>
                            <?= DetailsKeptWords::addsHtml($detailsType, 'modal-form-desc') ?>
                        </div>
                        <?php endforeach; ?>
                        <p class="modal-form-desc"><?= ViewEscape::escape(DetailsKeptWords::LATER) ?></p>
                    </div>
                    <div class="modal-form-control">
                        <div id="connection-details-kept" data-combo="<?= ViewEscape::jsonAttribute([
                            'name' => 'details_kept',
                            'value' => DetailsKept::Standard->value,
                            'disabled' => true,
                            'options' => array_map(static fn(DetailsKept $choice): array => [
                                'value' => $choice->value, 'label' => $choice->label(),
                            ], DetailsKept::cases()),
                        ]) ?>"></div>
                    </div>
                </div>
                <?php // The media manager connection a subtitle manager follows, one row for each kind a
                // type follows. The script shows the rows of the chosen type, offers the connections
                // of the kind's media manager types, and enables the field only then, so any other
                // type posts nothing. A passing test fills a row left to the service's settings
                // with the connection those settings name.
                foreach ($followsRows as $followsKind => $followsLabel):
                    $followsId = 'connection-follows-' . $followsKind; ?>
                <div class="field modal-form-row" data-follows-kind="<?= ViewEscape::escape($followsKind) ?>" hidden>
                    <div class="modal-form-key">
                        <label class="modal-form-label" for="<?= ViewEscape::escape($followsId) ?>-input"><?= ViewEscape::escape($followsLabel) ?> Connection</label>
                        <p class="modal-form-desc">The <?= ViewEscape::escape($followsLabel) ?> connection that <span data-connection-type-label></span> follows, whose IDs <span data-connection-type-label></span> uses for each video. Testing the connection fills it in from the settings of <span data-connection-type-label></span>. When the IDs of a video differ, the New Subtitles page shows no provider and no score for its subtitles and says that <span data-connection-type-label></span> follows another <?= ViewEscape::escape($followsLabel) ?>.</p>
                        <p class="modal-form-desc"><?= OptionLines::html('', [
                            $followsAsSet => 'uses the ' . $followsLabel . ' that the settings of ' . $followsService . ' name, when it is one of your connections.',
                            'None' => 'finds each subtitle in the history of ' . $followsService . ' by its file path alone.',
                        ]) ?></p>
                    </div>
                    <div class="modal-form-control">
                        <div id="<?= ViewEscape::escape($followsId) ?>" data-combo="<?= ViewEscape::jsonAttribute([
                            'name' => 'follows_' . $followsKind,
                            'value' => '',
                            'disabled' => true,
                            'options' => [['value' => '', 'label' => $followsAsSet]],
                        ]) ?>"></div>
                    </div>
                </div>
                <?php endforeach; ?>
                <?php // The connection's permissions, one switch each for what Tabularr may change in
                // the service. Each is off until it is turned on, and the script shows the heading
                // and the switches the chosen service offers. The heading is a div, so the form's first heading rule
                // leaves its divider.?>
                <div class="modal-form-section" id="connection-changes-row" role="heading" aria-level="3" hidden>
                    <span><span data-connection-type-label></span> Permissions</span>
                    <span class="modal-form-section-note"><?= ViewEscape::escape(AppVersion::NAME) ?> changes nothing in <span data-connection-type-label></span> until you allow it here. <?= LearnMore::html(HelpSubject::ConnectionPermissions->topic(), $helpTopics ?? null, 'What does each permission change?') ?></span>
                </div>
                <?php foreach (ConnectionChange::cases() as $change): ?>
                    <?php $changeId = 'connection-change-' . $change->value; ?>
                    <div class="field modal-form-row modal-form-row--check modal-form-row--switch" data-connection-change="<?= ViewEscape::escape($change->value) ?>" hidden>
                        <div class="modal-form-key">
                            <span class="modal-form-label" id="<?= ViewEscape::escape($changeId) ?>-label"><?= ViewEscape::escape($change->label()) ?></span>
                            <p class="modal-form-desc" id="<?= ViewEscape::escape($changeId) ?>-help"><?= ConnectionChangeHelp::sentenceHtml($change) ?></p>
                        </div>
                        <div class="modal-form-control">
                            <?= ToggleSwitch::html(
                                false,
                                ['name' => $change->field(), 'value' => '1', 'disabled' => true, 'aria-labelledby' => $changeId . '-label', 'aria-describedby' => $changeId . '-help'],
                                small: true,
                                hidden: ['name' => $change->field(), 'value' => '0', 'disabled' => true],
                            ) ?>
                        </div>
                    </div>
                <?php endforeach; ?>
            </form>
            <?php // The second step after a new media server is saved, which asks which library
            // paths the server also has. A new server joins no library path by itself, so this
            // offers each path, checked from what its own library folders say. The scan clause
            // shows only while Scan Requests is on. app/settings-connections fills it from
            // POST /settings/connections/library-paths, and Add posts the checked paths.?>
            <div id="connection-library-paths-step" class="connection-library-paths-step" hidden>
                <p class="modal-form-desc" id="connection-library-paths-help">For the folders you check, <?= ViewEscape::escape(AppVersion::NAME) ?> shows <span data-connection-type-label></span>'s posters and metadata<span data-library-paths-scans hidden>, and asks <span data-connection-type-label></span> to scan when their files change</span>. Folders <span data-connection-type-label></span> already has are checked.</p>
                <p id="connection-library-paths-status" class="field-help" role="status" aria-live="polite" hidden></p>
                <div id="connection-library-paths" class="connection-library-paths" role="group"
                     aria-labelledby="connection-modal-title" aria-describedby="connection-library-paths-help"></div>
            </div>
        </div>
        <div class="modal-footer modal-footer--split">
            <?php // Back undoes the last choice while a connection is being added: from the
            // form to its service, and from a kind's services to the kinds.?>
            <button class="btn btn--ghost" id="connection-back" type="button" hidden>
                <i class="<?= Icon::Back->classes() ?>" aria-hidden="true"></i> Back
            </button>
            <div class="modal-footer__actions">
                <?= InlineStatus::html('', attributes: ['id' => 'connection-modal-message', 'role' => 'status', 'aria-live' => 'polite'], tag: 'span') ?>
                <?php /*
                     No Delete button here. Deleting a connection lives in the row's action
                     menu on the table behind you rather than inside a dialog headed
                     "Edit Connection". See table.php.
                */ ?>
                <button class="btn btn--ghost" id="connection-cancel" type="button" hidden>Cancel</button>
                <button class="btn btn--ghost" id="test-connection-btn" type="button">
                    <i class="<?= Icon::Connection->classes() ?>" aria-hidden="true"></i> Test Connection
                </button>
                <button class="btn btn--primary" id="save-connection-btn" type="submit" form="connection-form">Save Connection</button>
                <button class="btn btn--ghost" id="connection-library-paths-skip" type="button" hidden>Skip</button>
                <button class="btn btn--primary" id="connection-library-paths-add" type="button" hidden>Add</button>
            </div>
        </div>
    </div>
</div>
<script nonce="<?= ViewEscape::escape(Cast::toString($cspNonce ?? '')) ?>" type="application/json"
        id="connection-autofill-data"><?= ViewEscape::jsonElement([
            'keyLocations' => ConnectionTypeCatalog::apiKeyLocations(),
            'signIns'      => $connectionSignIns,
            'loginTypes'   => $loginTypes,
            'signInHelp'   => $signInHelp,
            'signInHelpInBrowser' => $signInHelpInBrowser,
        ]) ?></script>
