<?php
declare(strict_types=1);

use App\Config\Model\LibraryDefaultView;
use App\Config\Model\MediaKind;
use App\Web\Config\Icon;
use App\Web\Presenters\Badge;
use App\Web\Presenters\BadgeTone;
use App\Web\Presenters\Callout;
use App\Web\Presenters\CalloutTone;
use App\Web\Presenters\EmptyState;
use App\Web\Presenters\LibraryDefaultViewControl;
use App\Web\Presenters\Logo;
use App\Web\Presenters\Spinner;
use App\Web\Presenters\ViewEscape;
use App\Web\Setup\FolderState;
use App\Web\Setup\LibraryRowWords;
use App\Web\Setup\LibrarySuggestionSet;
use App\Web\Setup\SuggestedLibrary;
use App\Web\Setup\SuggestedPath;

/**
 * The Libraries step's list: the libraries already configured, then the ones the connections
 * suggest, each a roomy choice card with its checkbox, its kind, the logos of the apps it is linked
 * to, and each folder with its check. A configured library's checkbox is checked and disabled, so its card
 * takes the choice card's disabled look. The checkbox is the card's first child and its body the
 * second, because the card draws its checked edge from the checkbox's state, and the body holds
 * a grid of its own, and the body is a `div` rather than the card being a `label`, because the folders and the box that chooses a
 * folder cannot sit inside a label; the head line is the checkbox's label instead. A folder this computer does not have carries the box that
 * chooses it, which writes a path mapping on save. Each suggestion's Default View starts on the
 * view of its folders' media type, its plan names that view, and `app/setup-libraries` writes a
 * view the person chooses into the plan. The lead swaps into the step's heading.
 * A suggestion starts checked on a first run only.
 *
 * @var LibrarySuggestionSet $set
 * @var bool $firstRun
 * @var array<string, array{name: string, logo: string}> $apps
 * @var string $notesHtml Each note as a warning callout, built below from escaped text.
 * @var string $kindIconHtml A row's kind icon, built below from an Icon.
 */

/** Each linked app's logo, named by its connection's name. */
$logos = static function (string ...$ids) use ($apps): string {
    $html = '';
    foreach ($ids as $id) {
        $app = $apps[$id] ?? null;
        if ($app !== null) {
            $html .= '<span data-tooltip="' . ViewEscape::escape($app['name']) . '">' . Logo::html($app['logo'], $app['name'], 'setup-lib__logo') . '</span>';
        }
    }

    return $html;
};

/** A folder's line, with its check loading once the row is on the page, one line after another. */
$pathLine = static function (string $path): string {
    return '<li class="setup-path"><span class="setup-path__value">' . ViewEscape::escape($path) . '</span>'
        . '<span class="setup-path__check" hx-post="/setup/libraries/folder" hx-trigger="load" hx-params="path" hx-sync="closest .setup-libs:queue all"'
        . ' hx-vals="' . ViewEscape::jsonAttribute(['path' => $path]) . '" hx-swap="innerHTML">'
        . '<span class="setup-path__icon">' . Spinner::html() . '</span><span class="setup-path__meta">Counting files</span></span></li>';
};

/** The box that chooses, on this computer, a folder a connection names and this computer lacks. */
$mappingBox = static function (SuggestedPath $path, string $key, bool $checked) use ($apps): string {
    $app = $apps[$path->mappingConnection ?? ''] ?? ['name' => 'The connection', 'logo' => ''];
    $folder = $path->folder->folder;
    $name = 'map[' . $key . ']';

    return '<li class="setup-map">'
        . '<span class="setup-map__title">' . ViewEscape::escape($app['name']) . ' Path Mapping</span>'
        . '<span class="setup-map__note">' . ViewEscape::escape($app['name'] . ' names this folder ' . $folder
            . ', and this computer has no folder there. Choose the same folder as this computer names it.') . '</span>'
        . '<span class="setup-map__row">'
        . '<span class="setup-map__from">' . ViewEscape::escape($folder) . '</span>'
        . Icon::Forward->html('setup-map__arrow')
        . '<span class="control-join" data-directory-control>'
        . '<input type="text" dir="auto" class="control control--mono" name="' . ViewEscape::escape($name) . '"'
        . ' aria-label="' . ViewEscape::escape('Folder on this computer for ' . $folder) . '" placeholder="Folder on this computer"'
        . ' hx-post="/setup/libraries/folder" hx-trigger="input changed delay:500ms" hx-params="' . ViewEscape::escape($name) . ',new"'
        . ' hx-vals="' . ViewEscape::jsonAttribute(['new' => '1']) . '" hx-target="next .setup-path__check" hx-swap="innerHTML"'
        . ($checked ? '' : ' disabled') . ' data-setup-map>'
        . '<button type="button" class="btn btn--icon control-join__end" data-directory-picker hidden data-directory-scope="library-path"'
        . ' aria-label="Choose Folder" data-tooltip="Choose a folder">' . Icon::BrowseFolder->html() . '</button>'
        . '</span>'
        . '<span class="setup-path__check"></span>'
        . '</span></li>';
};

$lead = '';
if ($set->answered !== [] && $set->suggested !== []) {
    $lead = 'These folders came from ' . LibraryRowWords::sentence($set->answered)
        . ($set->groupedBy !== '' ? ', grouped into the libraries ' . $set->groupedBy . ' keeps.' : ', one library for each root folder.')
        . ' Each checked library is created with the apps on its right already linked.';
}
$showTitles = $set->configured !== [];
$notesHtml = '';
foreach ($set->notes as $note) {
    $notesHtml .= Callout::html($note, CalloutTone::Warning, Icon::StatusWarning, small: true);
}
?>
<?php if ($lead !== ''): ?>
    <p id="setup-libraries-lead" hx-swap-oob="true"><?= ViewEscape::escape($lead) ?></p>
<?php endif; ?>
<div class="setup-libs" data-on-mount="setup.libraries-ready">
    <?= $notesHtml ?>

    <?php if ($set->configured !== []): ?>
        <section class="setup-section">
            <h3 class="setup-section__title">Your Libraries</h3>
            <div class="setup-libs__list">
                <?php foreach ($set->configured as $library): ?>
                    <?php ['kinds' => $kinds, 'apps' => $linked] = LibraryRowWords::ofLibrary($library); $kindIconHtml = LibraryRowWords::icon($kinds)->html(); ?>
                    <div class="choice-card choice-card--with-desc choice-card--roomy setup-lib">
                        <input type="checkbox" checked disabled aria-label="<?= ViewEscape::escape($library->name . ' is a library') ?>">
                        <div class="choice-card__body"><div class="setup-lib__grid">
                            <span class="setup-lib__head">
                                <span class="icon-tile icon-tile--sm" aria-hidden="true"><?= $kindIconHtml ?></span>
                                <span class="setup-lib__title"><span class="choice-card__title"><?= ViewEscape::name($library->name) ?></span><?= Badge::html(LibraryRowWords::kind($kinds), BadgeTone::Muted) ?></span>
                                <span class="setup-lib__apps" aria-label="Linked apps"><?= $logos(...$linked) ?></span>
                            </span>
                            <ul class="setup-lib__paths">
                                <?php foreach ($library->paths as $libraryPath): ?>
                                    <?= $pathLine($libraryPath->path) ?>
                                <?php endforeach; ?>
                            </ul>
                        </div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>

    <?php if ($set->suggested !== []): ?>
        <section class="setup-section">
            <?php if ($showTitles): ?>
                <h3 class="setup-section__title">Found in Your Apps</h3>
            <?php endif; ?>
            <div class="setup-libs__list">
                <?php foreach ($set->suggested as $index => $suggestion): ?>
                    <?php
                    /** @var SuggestedLibrary $suggestion */
                    $plan = ['name' => $suggestion->name, 'paths' => []];
                    foreach ($suggestion->paths as $pathIndex => $path) {
                        $plan['paths'][] = [
                            'key'        => $index . '-' . $pathIndex,
                            'folder'     => $path->folder->folder,
                            'local'      => $path->mappingConnection === null ? $path->folder->local : '',
                            'media_type' => $path->mediaType,
                            'manager'    => $path->manager,
                            'servers'    => $path->servers,
                            'mapping'    => $path->mappingConnection,
                        ];
                    }
                    // The view of the folders' media type, which the card's Default View shows and the person can change.
                    $types = array_values(array_unique(array_column($plan['paths'], 'media_type')));
                    $view = LibraryDefaultView::forMediaKind(count($types) === 1 ? MediaKind::tryFrom($types[0]) : null);
                    $plan['default_view'] = $view->value;
                    $kinds = $suggestion->kinds();
                    $checkboxId = 'setup-lib-' . $index;
                    $checked = $firstRun && $suggestion->checked;
                    $kindIconHtml = LibraryRowWords::icon($kinds)->html();
                    ?>
                    <div class="choice-card choice-card--with-desc choice-card--roomy setup-lib" data-setup-library data-setup-proposal-row>
                        <input type="checkbox" id="<?= ViewEscape::escape($checkboxId) ?>" name="library[]" value="<?= ViewEscape::jsonAttribute($plan) ?>"<?= $checked ? ' checked' : '' ?> data-action-change="setup.library-check" data-setup-proposal>
                        <div class="choice-card__body"><div class="setup-lib__grid">
                            <label class="setup-lib__head" for="<?= ViewEscape::escape($checkboxId) ?>">
                                <span class="icon-tile icon-tile--sm" aria-hidden="true"><?= $kindIconHtml ?></span>
                                <span class="setup-lib__title"><span class="choice-card__title"><?= ViewEscape::name($suggestion->name) ?></span><?= Badge::html(LibraryRowWords::kind($kinds), BadgeTone::Muted) ?></span>
                                <span class="setup-lib__apps" aria-label="Linked apps"><?= $logos(...$suggestion->apps()) ?></span>
                            </label>
                            <ul class="setup-lib__paths">
                                <?php foreach ($suggestion->paths as $pathIndex => $path): ?>
                                    <?php if ($path->mappingConnection !== null): ?>
                                        <?= $mappingBox($path, $index . '-' . $pathIndex, $checked) ?>
                                    <?php elseif ($path->folder->state === FolderState::Silent): ?>
                                        <li class="setup-path"><span class="setup-path__value"><?= ViewEscape::escape($path->folder->local) ?></span><span class="setup-path__check"><span class="setup-path__icon is-missing"><?= Icon::StatusWarning->html() ?></span><span class="setup-path__meta">Not answering yet</span></span></li>
                                    <?php else: ?>
                                        <?= $pathLine($path->folder->local) ?>
                                    <?php endif; ?>
                                <?php endforeach; ?>
                            </ul>
                            <div class="setup-lib__view" data-action-change="setup.library-view">
                                <span class="setup-lib__view-label" id="<?= ViewEscape::escape($checkboxId . '-view-label') ?>">Default View</span>
                                <?= LibraryDefaultViewControl::html($checkboxId . '-view', $checkboxId . '-view', $view, $checkboxId . '-view-label', ['data-setup-view' => true]) ?>
                            </div>
                            <?php if ($suggestion->note !== ''): ?>
                                <p class="choice-card__desc setup-lib__note"><?= ViewEscape::escape($suggestion->note) ?></p>
                            <?php endif; ?>
                        </div></div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
    <?php elseif ($set->asked === 0): ?>
        <?= EmptyState::html('No apps to read folders from', 'Connect Plex, Jellyfin, Emby, Sonarr, Radarr, or Lidarr in the Connections step, or turn one on, and its folders show here. Or add a library by hand.', Icon::LibrariesPage) ?>
    <?php elseif ($set->answered === []): ?>
        <?= EmptyState::html('No app sent its folders', 'Check the apps named above, then open this step again. Or add a library by hand.', Icon::LibrariesPage) ?>
    <?php elseif ($set->configured !== [] && $set->reportedFolders): ?>
        <?= EmptyState::line('Every folder ' . LibraryRowWords::sentence($set->answered) . ' reported is in a library already, or overlaps one.', Icon::StatusInfo) ?>
    <?php elseif ($set->configured !== []): ?>
        <?= EmptyState::line(LibraryRowWords::sentence($set->answered) . ' answered and named no folder.', Icon::StatusInfo) ?>
    <?php else: ?>
        <?= EmptyState::html('Your apps reported no folders', LibraryRowWords::sentence($set->answered) . ' answered and named no folder. Add a library by hand.', Icon::LibrariesPage) ?>
    <?php endif; ?>
</div>
