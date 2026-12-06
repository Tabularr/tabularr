<?php
declare(strict_types=1);

use App\Core\Utils\CountFormatter;
use App\MediaServer\ProviderSetup\ProviderLibrary;
use App\MediaServer\ProviderSetup\ProviderLibraryStand;
use App\MediaServer\ProviderSetup\ProviderPrimaryWords;
use App\Web\Help\HelpSubject;
use App\Web\Presenters\InlineStatus;
use App\Web\Presenters\LearnMore;
use App\Web\Presenters\OptionName;
use App\Web\Presenters\StatusTone;
use App\Web\Presenters\ValueTitle;
use App\Web\Presenters\ViewEscape;

/**
 * A Plex server's libraries of TV shows and of movies with a box each, none checked at first,
 * GET /partials/settings/plex-provider/libraries.
 *
 * The Agent column shows the agent's title as Plex shows it. Only a library on Plex Series or Plex
 * Movie can be checked. A library on Tabularr's agent already cannot be checked, because checking it would
 * only refresh it, and Add to Plex brings a new address to its agent without that, so it gets a line
 * that says so. A library whose agent has Tabularr as its primary provider gets the warning beside
 * it, and one with Tabularr dragged above the primary provider the short note. The Library column
 * keeps the larger share of the width, because a library's name can be long.
 *
 * @var list<ProviderLibrary> $libraries
 * @var string $problem Why the libraries could not be read, or ''.
 * @var string $refusal Why the app may not change them, or ''.
 */
/** @var list<ProviderLibrary> $libraries */
$libraries = $libraries ?? [];
$problem = (string) ($problem ?? '');
$refusal = (string) ($refusal ?? '');
$othersListed = array_any($libraries, static fn(ProviderLibrary $library): bool => in_array($library->stand, [ProviderLibraryStand::OtherAgent, ProviderLibraryStand::OldAgent], true));
?>
<?php if ($problem !== ''): ?>
    <?= InlineStatus::error($problem) ?>
<?php elseif ($libraries === []): ?>
    <p class="field-help">This server has no library of TV shows or movies.</p>
<?php else: ?>
    <table class="data-table data-table--sm">
        <thead>
        <tr>
            <th class="data-table__fit"></th>
            <th class="plex-provider-library-name">Library</th>
            <th class="data-table__fit">Type</th>
            <th class="data-table__num">Titles</th>
            <th>Agent</th>
        </tr>
        </thead>
        <tbody>
        <?php foreach ($libraries as $library): ?>
            <?php
            $added = $library->stand === ProviderLibraryStand::Added;
            $open = $library->stand->canTakeTheAgent();
            $note = match (true) {
                $library->stand === ProviderLibraryStand::ProviderPrimary => InlineStatus::html(ProviderPrimaryWords::besideLibrary($library->agent), StatusTone::Warning, small: true),
                $library->providerAhead                                     => InlineStatus::html(ProviderPrimaryWords::draggedAbove($library->movies), StatusTone::Neutral, small: true),
                default                                                     => '',
            };
            if ($added) {
                $note = InlineStatus::html('This library already uses the agent ' . $library->agent . ', so it does not need to be checked.', StatusTone::Neutral, small: true) . $note;
            }
            ?>
            <tr<?= $open ? '' : ' class="is-disabled"' ?>>
                <td class="data-table__fit">
                    <input type="checkbox" value="<?= ViewEscape::escape($library->key) ?>" aria-label="<?= ViewEscape::escape($library->title) ?>" data-plex-provider-library data-action-change="plex-provider.sync"
                           <?= $added ? 'data-plex-provider-added' : '' ?><?= !$open || $added || $refusal !== '' ? ' disabled' : '' ?>>
                </td>
                <td class="data-table__fill"<?= ValueTitle::attribute($library->title) ?>><?= ViewEscape::name($library->title) ?></td>
                <td class="data-table__fit data-table__muted"><?= $library->movies ? 'Movies' : 'TV Shows' ?></td>
                <td class="data-table__num"><?= $library->series === null ? '' : ViewEscape::escape(CountFormatter::format($library->series)) ?></td>
                <td class="data-table__fit data-table__muted"><?= ViewEscape::escape($library->agent) ?></td>
            </tr>
            <?php if ($note !== ''): ?>
                <tr class="data-table__detail data-table__detail--inline"><td></td><td colspan="4"><?= $note ?></td></tr>
            <?php endif; ?>
        <?php endforeach; ?>
        </tbody>
    </table>
    <?php if ($othersListed): ?>
        <p class="field-help">A library on another agent cannot be checked, because moving it from that agent to Tabularr's agent makes Plex match every item again, which changes its IDs, can take away chosen posters, and can move watched marks between libraries. To give such a library Tabularr's agent, run <?= OptionName::html('Save Watch History') ?> first. Then, in Plex, choose Manage Library and then Edit Library in the library's menu, open Advanced, set Agent to Plex Series, or to Plex Movie for a library of movies, and let Plex refresh the library. It can be checked here once it is on one of them. <?= LearnMore::html(HelpSubject::PlexAgents->topic(), $helpTopics ?? null) ?></p>
    <?php endif; ?>
<?php endif; ?>
<?php if ($refusal !== ''): ?>
    <?= InlineStatus::html($refusal, StatusTone::Warning, attributes: ['data-plex-provider-refused' => true]) ?>
<?php endif; ?>
