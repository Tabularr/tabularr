<?php

declare(strict_types=1);

namespace App\Web\Controllers;

use App\Config\Config;
use App\Config\SettingsRegistry;
use App\Config\SettingsStoreReader;
use App\Core\Database\DatabaseDamageMarker;
use App\Core\Database\RuntimeDatabase;
use App\Core\Events\EventDomain;
use App\Core\Events\EventEntry;
use App\Core\Events\EventRepository;
use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Logging\LogText;
use App\Core\Models\ReaderMessage;
use App\Core\Models\Result;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SettingsPath;
use App\Realtime\Mercure\MercureSettings;
use App\Realtime\Mercure\MercureTopics;
use App\Web\Config\SettingsPage;
use App\Web\Http\Request;
use App\Web\Http\Response;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;

/**
 * The Events settings page, which shows the history of what the app did, over
 * `runtime.events`.
 */
final class SettingsEventsController
{
    /** How much of a reported element a native title warning keeps, in characters. */
    private const int NATIVE_TITLE_ELEMENT_LENGTH = 300;

    public function __construct(
        private readonly EventRepository $repository,
        private readonly ViewRenderer $viewRenderer,
        private readonly CsrfService $csrfService,
        private readonly MercureSettings $mercureSettings,
        private readonly ResultHandler $resultHandler,
        private readonly LoggerInterface $logger,
        private readonly Config $config,
        private readonly SettingsStoreReader $settingsStoreReader,
        private readonly DatabaseDamageMarker $damageMarker,
    ) {}

    public function index(Request $request): Response
    {
        $state = $this->tableState($request);
        $content = $this->viewRenderer->render('pages/settings/events.php', array_merge($state, [
            'values' => $this->settingsStoreReader->loadForPage(SettingsPage::Events->keys()),
            'defaults' => SettingsRegistry::definitions(),
            'showAdvancedSettings' => $this->config->settingBool('ui.show_advanced_settings'),
        ]));

        $html = $this->viewRenderer->render('layout.php', [
            'pageTitle'  => 'Events',
            'activeNav'  => 'events',
            'contentHtml'    => $content,
            'csrfToken'  => $this->csrfService->ensureSessionToken(),
            'mercureUrl' => $this->mercureSettings->subscribeUrl([
                MercureTopics::tasks(),
                MercureTopics::mem(),
                MercureTopics::events(),
            ]),
        ]);

        return Response::html($html);
    }

    /**
     * Records a native title a page drew outside a clipped value, which app/tooltip reports
     * while development_mode is on.
     *
     * The report is a warning, so it reaches this page beside the server's own warnings, and a
     * browser check sees a title built at run time from a server message or a provider's text,
     * which no source scan can read. The element is cut to a few hundred characters, so one
     * report cannot fill the log. Without development_mode the route does not exist, as every
     * developer surface.
     */
    public function reportNativeTitle(Request $request): Response
    {
        if (!$this->config->fileSettingBool('development_mode')) {
            // An expected condition rather than a fault, so a notice, as every developer surface.
            $this->logger->notice('Developer surface requested while development_mode is off path=' . LogText::path($request->getPath()), LogCategory::forClass(self::class));

            return Response::json(['ok' => false, 'error' => 'Route not found'], 404);
        }
        $element = $request->getStringInput('element');
        if (mb_strlen($element) > self::NATIVE_TITLE_ELEMENT_LENGTH) {
            $element = mb_substr($element, 0, self::NATIVE_TITLE_ELEMENT_LENGTH) . '…';
        }
        $this->logger->warning(
            'A page drew a native title outside a clipped value, which belongs in a data-tooltip or app/value-title: '
            . 'page=' . mb_substr($request->getStringInput('page'), 0, 200) . ' element=' . $element,
            LogCategory::forClass(self::class),
        );

        return Response::json(['ok' => true]);
    }

    public function table(Request $request): Response
    {
        return Response::html($this->viewRenderer->render(
            'partials/events-table.php',
            $this->tableState($request),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function tableState(Request $request): array
    {
        $minLevel = $request->getStringQuery('level', 'info');
        $domainValue = $request->getStringQuery('domain', '');
        $domain = EventDomain::tryFrom($domainValue);
        $search = $request->getStringQuery('q', '');
        $page = max(1, $request->getIntQuery('page', 1));
        $perPage = $request->getIntQuery('per_page', SettingsRegistry::EVENTS_DEFAULT_PER_PAGE);
        if ($perPage < 1) {
            $perPage = SettingsRegistry::EVENTS_DEFAULT_PER_PAGE;
        }
        if ($perPage > SettingsRegistry::EVENTS_MAX_PER_PAGE) {
            $perPage = SettingsRegistry::EVENTS_MAX_PER_PAGE;
        }

        $offset = ($page - 1) * $perPage;
        $pageResult = $this->repository->page($minLevel, $domain, $search, $perPage, $offset);
        $this->resultHandler->log($pageResult, __METHOD__);
        $rows = [];
        $total = 0;
        $readProblem = '';
        if ($pageResult->isFailure()) {
            $this->logger->warning('Failed to load events: ' . $pageResult->getMessage(), LogCategory::forClass(self::class));
            $readProblem = $this->readProblem($pageResult);
        } else {
            /** @var array{rows: list<EventEntry>, total: int} $payload */
            $payload = $pageResult->getValue();
            $rows = $payload['rows'];
            $total = $payload['total'];
        }

        $totalPages = $total > 0 ? (int) ceil($total / $perPage) : 1;

        return [
            'rows' => $rows,
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'totalPages' => $totalPages,
            'minLevel' => $minLevel,
            'domain' => $domain === null ? '' : $domain->value,
            'search' => $search,
            'filtered' => $domain !== null || trim($search) !== '' || $minLevel !== 'info',
            'readProblem' => $readProblem,
        ];
    }

    /**
     * The sentence the table shows in place of its rows when the read of the events failed,
     * which says why and what to do, so a failed read never looks like a search that found nothing.
     *
     * A failed query with SQLite's damage codes has already written the damage marker by the
     * time the Result comes back, and the advice follows what the marker names, as the Status
     * page's row does. A start sets runtime.db aside only when the marker names it alone, so a
     * marker that also names the main database, which a failed query on their shared
     * connection writes, asks for Optimize Databases first, which checks each file and narrows
     * the marker. The marker is read only when this failure is damage itself, because a marker
     * outlives the failure that wrote it until a check or a restore clears it, and a busy read
     * beside an old one is still only busy. Any other failure, such as a database another
     * process holds, says what {@see ReaderMessage} says of it, which keeps SQLite's own words
     * in the log, and asks for the check that tells more when that is no more than that the
     * database reported an error.
     *
     * @param Result<mixed> $failure
     */
    private function readProblem(Result $failure): string
    {
        $damage = ReaderMessage::isDamage($failure) ? $this->damageMarker->read() : null;
        $names = $damage === null ? [] : array_values(array_unique(array_map(basename(...), $damage['databases'])));
        $others = array_values(array_diff($names, [RuntimeDatabase::DB_FILE_NAME]));
        $restart = NameMark::fromStars(' the start sets the damaged runtime.db aside and starts a new one, which begins with an empty *Events* page.');
        if (in_array(RuntimeDatabase::DB_FILE_NAME, $names, true) && $others === []) {
            return 'The events could not be read, because SQLite reported damage in runtime.db, the file that holds them,'
                . ' so this list does not show what the filters would find.'
                . ' Restart Tabularr to repair it:' . $restart;
        }
        // Optimize Databases checks each file by itself, so a report its check wrote names the
        // damaged files, and each gets what repairs it.
        if (in_array(RuntimeDatabase::DB_FILE_NAME, $names, true) && $damage !== null && $damage['checked']) {
            return NameMark::fromStars('The events could not be read, because *Optimize Databases* found damage in runtime.db, the file that holds them,')
                . ' and in ' . implode(' and ', $others) . ', so this list does not show what the filters would find.'
                . ' Restore a recent backup on the ' . NameMark::of(SettingsPath::Backups->value) . ' page to repair ' . implode(' and ', $others) . ','
                . ' and restart Tabularr to repair runtime.db:' . $restart;
        }
        if (in_array(RuntimeDatabase::DB_FILE_NAME, $names, true)) {
            return 'The events could not be read, because SQLite reported damage in runtime.db, the file that holds them,'
                . ' or in ' . implode(' or ', $others) . ', which shares its connection,'
                . ' so this list does not show what the filters would find.'
                . ' Run Optimize Databases on the ' . NameMark::of(SettingsPath::Database->value) . ' page, which checks each file by itself'
                . ' and names the damaged one. When it names runtime.db, restart Tabularr:' . $restart;
        }

        $reason = ReaderMessage::of($failure);

        return 'The events could not be read from runtime.db, the file that holds them, so this list does not show what the filters would find. '
            . $reason
            . ($reason === ReaderMessage::DATABASE_ERROR
                ? NameMark::fromStars(' If the next search fails too, run *Optimize Databases* on the ') . NameMark::of(SettingsPath::Database->value)
                    . ' page, which checks each database file and says what repairs it.'
                : '');
    }
}
