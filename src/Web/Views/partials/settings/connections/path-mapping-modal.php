<?php
declare(strict_types=1);

use App\Web\Config\Icon;
use App\Web\Help\HelpDialog;
use App\Web\Presenters\Callout;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\ModalChrome;

/**
 * The path mappings dialog of the Connections settings page: where each folder on this
 * machine appears to the chosen service. `app/settings-connections` seeds the rows with
 * the folders the service reports, offers a sibling connection's rules when this one has
 * none, tests the rules against the index, and posts the rows to the save endpoint as
 * JSON, so the dialog holds no HTMX of its own.
 *
 * @var string $csrfEsc The session CSRF token, escaped for an attribute.
 */

$csrfEsc = $csrfEsc ?? '';
?>
<div id="connection-path-mapping-modal" class="modal-backdrop" hidden>
    <?php // `--lg` (900px), not `--md` (640px). Each row holds two absolute paths
    // side by side, and real ones are long: `//RaiDrive-Administrator/media/Videos/German`
    // is 44 characters. `--lg` also carries the shared drag/resize behavior
    // (modal-resize.js), so a path longer than any sensible default width is
    // still reachable.?>
    <div class="modal-content modal-size--lg path-mapping-modal-content" role="dialog" aria-modal="true"
         aria-labelledby="connection-path-mapping-title">
        <div class="modal-header">
            <?= ModalChrome::title('Path Mappings', id: 'connection-path-mapping-title') ?>
            <?= ModalChrome::help(HelpDialog::ConnectionPathMappings, $helpTopics ?? null) ?>
            <?= ModalChrome::close('Close path mappings', ['id' => 'close-connection-path-mapping-modal']) ?>
        </div>
        <form id="connection-path-mapping-form" class="modal-form" method="post">
            <input type="hidden" name="_csrf" value="<?= $csrfEsc ?>">
            <input type="hidden" id="path-mapping-connection-key" name="connection_key" value="">
            <div class="modal-body">
                <?php // Two sentences: what a row means, and what an unpaired folder costs.
                // The cost sentence stays, because nobody guesses it. Without a pair a Servarr
                // connection still matches titles on the {tmdb-…} token in the folder name,
                // so the library fills up and only the per-file columns stay blank, which
                // reads as "not enriched yet" rather than "misconfigured". Measured: 1025
                // files fetched, 0 matched. A media server matches nothing at all.?>
                <?= Callout::open(icon: Icon::StatusInfo, small: true, extra: 'path-mapping-help') ?>
                    <div>
                        <p>
                            Pair each folder <strong data-path-mapping-service>the other service</strong>
                            reports with the same folder as Tabularr sees it. A folder both see at the
                            same path needs no row.
                        </p>
                        <p>
                            Without these pairs, Tabularr cannot match the files the service reports,
                            so their details stay empty.
                        </p>
                    </div>
                <?= Callout::close() ?>
                <?php // The discovery note: what the probe found, or why it could not ask.
                // A service that is off is a normal state and does not block the editor.
                // The rows stay usable and this line says the seeding did not happen. It is
                // filled in after the dialog is already open, so it announces itself: the
                // folders arrive from a round trip to the service, not from the click that
                // opened this.?>
                <div class="path-mapping-discovery" id="path-mapping-discovery-note" role="status" aria-live="polite" hidden></div>
                <?php // Same-address suggestion. The shared fact is the host filesystem, not
                // a named preset: five connections to one box almost always see one tree,
                // and one production config had the identical three rules pasted into all
                // five. Offered only to a connection with no rules of its own, and only as
                // a click, because Dockerized services on one host do see different
                // container paths, so this is never inherited without being asked.?>
                <?= Callout::open(icon: Icon::StatusInfo, small: true, attributes: ['id' => 'path-mapping-suggestion', 'hidden' => true], extra: 'path-mapping-suggestion') ?>
                    <div>
                        <span id="path-mapping-suggestion-text"></span>
                        <button type="button" class="btn btn--ghost btn--sm" id="path-mapping-apply-suggestion">
                            Use Them Here
                        </button>
                    </div>
                <?= Callout::close() ?>
                <?php // Local first. See addPathMappingRow(). The user arrives here
                // holding the local path (they typed it into a library minutes ago);
                // the reported path is handed to them, by this dialog or by the other
                // service's own UI. The known value leads, the given one follows.?>
                <div class="path-mapping-columns" aria-hidden="true">
                    <span>Path Tabularr uses</span>
                    <span></span>
                    <span data-path-mapping-remote-heading>Path the other service reports</span>
                    <span></span>
                </div>
                <?php // The local half's suggestion list: every configured library path AND
                // each of its ancestors, because a mapping is usually made at the MOUNT
                // (Z:) rather than at the library path (Z:/Videos/Anime), because one rule
                // at the mount covers every library beneath it. Filled by
                // settings-connections.js from /settings/connections/path-mappings/folders.?>
                <datalist id="path-mapping-local-options"></datalist>
                <div id="connection-path-mapping-rows" class="path-mapping-rows"></div>
                <?php // Detect asks the service which folders it reports and fills in suggested
                // rows. It is a button rather than something every open does, because a
                // filled-in row looks exactly like a stored one. See detectPathMappings().?>
                <div class="path-mapping-actions">
                    <button id="add-connection-path-mapping" class="btn btn--ghost" type="button">
                        <i class="<?= Icon::AddItem->classes() ?>" aria-hidden="true"></i>
                        Add Mapping
                    </button>
                    <button id="detect-connection-path-mappings" class="btn btn--ghost" type="button">
                        <i class="<?= Icon::Search->classes() ?>" aria-hidden="true"></i>
                        Detect Mappings
                    </button>
                </div>
                <?php // Reported folders the editor did not turn into rows. A service
                // usually reports far more than this app indexes, and a production Radarr
                // reports forty language folders to a library holding three. One line,
                // with a way to overrule the guess.?>
                <div class="path-mapping-deferred" id="path-mapping-deferred" hidden></div>
                <?php // "Test Mappings" is a request with a verdict; a reader who cannot
                // see the panel appear still has to be told what it said.?>
                <div class="path-mapping-report" id="path-mapping-report" role="status" aria-live="polite" hidden></div>
            </div>
            <div class="modal-footer">
                <?= InlineStatus::html('', attributes: ['id' => 'connection-path-mapping-message', 'role' => 'status', 'aria-live' => 'polite']) ?>
                <?php // A rule that translates nothing looks like a rule that translates
                // everything, and the consequence shows up days later in a scan log.
                // This asks the index directly: how many files does each rule reach??>
                <button class="btn btn--ghost" id="test-connection-path-mappings" type="button">
                    <i class="fa-solid fa-vial" aria-hidden="true"></i> Test Mappings
                </button>
                <button class="btn btn--primary" id="save-connection-path-mapping" type="submit">
                    Save Mappings
                </button>
            </div>
        </form>
    </div>
</div>
