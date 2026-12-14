<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\AppSettingsRepository;
use App\Config\Config;
use App\Config\Loading\ConfigSettingsHydrator;
use App\Config\Model\Library;
use App\Config\Model\LibraryDefaultView;
use App\Config\Model\LibraryPath;
use App\Config\Model\MediaKind;
use App\Config\Registry\LibraryRegistry;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\HeldLibrary;
use App\Core\Background\BackgroundSupervisor;
use App\Core\Cache\CacheNamespace;
use App\Core\Cache\VersionedCache;
use App\Core\Files\DiskOps;
use App\Core\Files\DiskQuestions;
use App\Core\Files\UnreachableRootGuard;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\Core\Utils\ResultHandler;
use App\Web\Controllers\SetupController;
use App\Web\Controllers\SetupLibrariesController;
use App\Web\Http\Request;
use App\Web\Services\ConnectionRootFolderProbe;
use App\Web\Setup\FolderCheck;
use App\Web\Setup\FolderState;
use App\Web\Setup\LibrarySuggestionSet;
use App\Web\Setup\SetupConnections;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The Libraries step on a disposable install: the suggestions it lists, the path check, and
 * the save that creates the checked libraries and writes a chosen folder's path mapping.
 * Every connection names an address that resolves nowhere, and the folder reads are scripted.
 */
final class SetupLibrariesTest extends SettingsControllerFixture
{
    use AssertsResults;

    /** Whether the child that counts a folder's files answers. */
    private bool $diskAnswers = true;

    protected function setUp(): void
    {
        // A library save starts the background runner, which a test must not leave running.
        putenv(BackgroundSupervisor::DISABLED_ENV . '=1');
        parent::setUp();
        // A child's start is not what these tests are about, so the count is answered here.
        $disk = self::createStub(DiskQuestions::class);
        $disk->method('ask')->willReturnCallback(fn(array $groups): array => array_map(
            fn(mixed $questions): array => $this->diskAnswers
                ? ['answers' => [DiskOps::answer(...self::question(is_array($questions) ? $questions[0] ?? null : null))], 'finished' => true]
                : ['answers' => [], 'finished' => false],
            $groups,
        ));
        $this->replace(DiskQuestions::class, $disk);
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                'plex' => ['id' => 'plex', 'name' => 'Plex', 'type' => 'plex', 'enabled' => true,
                    'address' => 'plex.invalid', 'port' => 32400, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                'sonarr' => ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        putenv(BackgroundSupervisor::DISABLED_ENV);
    }

    /** The step's page holds the form whose baseline is empty and loads its list after it is drawn. */
    public function testTheStepPageLoadsItsListAfterItIsDrawn(): void
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/libraries', ['run' => 'first'], [], [], ['step' => 'libraries']));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('data-save-url="/setup/libraries/create" data-setup-baseline=""', $html);
        self::assertStringContainsString('hx-get="/setup/libraries/suggestions?run=first"', $html);
        self::assertStringContainsString('data-action="setup.commit"', $html);
    }

    /**
     * With no media manager or media server, no app has folders to suggest, so Add Library leads
     * the step, and the list says nothing about apps. With an app, the suggestions lead.
     */
    public function testWithNoAppAddLibraryLeadsTheStep(): void
    {
        $html = $this->librariesPage();
        self::assertLessThan(strpos($html, 'data-action="setup.add-library"'), strpos($html, 'id="setup-libraries-list"'), 'With apps, their suggestions come first.');
        self::assertStringContainsString('Asking your apps for their folders', $html);

        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [];

            return $document;
        });
        $html = $this->librariesPage();
        self::assertGreaterThan(strpos($html, 'data-action="setup.add-library"'), strpos($html, 'id="setup-libraries-list"'), 'With no app, Add Library comes first.');
        self::assertStringNotContainsString('your apps', $html);
        self::assertSame(1, substr_count($html, 'data-action="setup.add-library"'));

        $this->service(SetupLibrariesController::class)->suggestions(new Request('GET', '/setup/libraries/suggestions'));
        $list = $this->realRenderer->render('partials/setup/library-suggestions.php', Cast::toStringKeyedArray($this->rendered['partials/setup/library-suggestions.php']));
        self::assertStringNotContainsString('No apps to read folders from', $list);
        self::assertStringNotContainsString('empty-state', $list);
    }

    private function librariesPage(): string
    {
        $this->service(SetupController::class)->show(new Request('GET', '/setup/libraries', [], [], [], ['step' => 'libraries']));

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    /**
     * A library is added inside the step, in a dialog of its own that sits outside the step's
     * form, so a person never leaves Setup for the Libraries page and the dialog's fields never
     * count as the step's unsaved changes.
     */
    public function testTheStepAddsALibraryInADialogOfItsOwnWithoutLeavingSetup(): void
    {
        $this->service(SetupController::class)->show(new Request('GET', '/setup/libraries', [], [], [], ['step' => 'libraries']));
        $html = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));

        self::assertStringNotContainsString('/settings/libraries?add=1', $html);
        self::assertStringContainsString('data-action="setup.add-library"', $html);
        self::assertStringContainsString('id="setup-library-modal"', $html);
        $form = substr($html, (int) strpos($html, '<form class="setup-stack" data-setup-form'), (int) strpos($html, '</form>') - (int) strpos($html, '<form class="setup-stack" data-setup-form'));
        self::assertStringNotContainsString('id="setup-library-modal"', $form, 'The dialog sits outside the step form.');
        foreach (['Library Name', 'Media Type', 'Folder'] as $label) {
            self::assertStringContainsString('>' . $label . '</label>', $html);
        }
        // Other is offered as the path dialog in Settings offers it, and the dialog is as wide as
        // that one, so the folder box and its note have room.
        self::assertStringContainsString('{&quot;value&quot;:&quot;unknown&quot;,&quot;label&quot;:&quot;Other&quot;}', $html);
        self::assertStringContainsString('<div class="modal-content modal-size--lg" role="dialog" aria-modal="true" aria-labelledby="setup-library-modal-title">', $html);
        // A library the dialog adds is a checked card in the step's form until the step creates it.
        self::assertStringContainsString('<section class="setup-section" data-setup-added hidden>', $form);
        self::assertStringContainsString('<template id="setup-added-library-template"', $html);
    }

    /** The dialog's library, a name, a kind, and a folder with no app linked, is created by the step's save. */
    public function testALibraryFromTheDialogIsCreatedWithNoAppLinked(): void
    {
        mkdir($this->root . '/media/films', recursive: true);
        $films = ['name' => 'Films', 'paths' => [[
            'key' => 'new', 'folder' => '', 'local' => $this->root . '/media/films', 'media_type' => 'movie', 'manager' => '', 'servers' => [], 'mapping' => '',
        ]]];

        [$status, $refusal] = $this->create([$films], []);

        self::assertSame([200, ''], [$status, $refusal]);
        $library = $this->service(LibraryRegistry::class)->getLibraries()[0] ?? null;
        self::assertNotNull($library);
        self::assertSame(['films', 'Films', $this->root . '/media/films', 'movie', null, []], [$library->id, $library->name, $library->paths[0]->path, $library->paths[0]->mediaType, $library->paths[0]->connectionId, $library->paths[0]->mediaServers]);
    }

    /**
     * A library takes the Default View its plan posts, which the dialog's and each suggestion's
     * Default View control show and the person can change. A plan that names no view, or one
     * that is not a view, takes the view of its media type: Flat for movies, Folder for TV
     * shows, and Last Used for any other type or for folders of several types.
     */
    public function testALibraryTakesThePostedDefaultViewOrTheViewOfItsMediaType(): void
    {
        $plans = [];
        foreach (['Films' => ['movie', null], 'Shows' => ['series', 'tree'], 'Songs' => ['music', null], 'Misc' => ['unknown', 'nonsense']] as $name => [$type, $view]) {
            mkdir($this->root . '/media/' . $name, recursive: true);
            $plans[] = ['name' => $name, 'paths' => [[
                'key' => 'new', 'folder' => '', 'local' => $this->root . '/media/' . $name, 'media_type' => $type, 'manager' => '', 'servers' => [], 'mapping' => '',
            ]]] + ($view === null ? [] : ['default_view' => $view]);
        }
        foreach (['Reported' => 'movie', 'Mixed' => 'series'] as $name => $type) {
            mkdir($this->root . '/media/' . $name, recursive: true);
        }
        $plans[] = ['name' => 'Reported', 'paths' => [[
            'key' => '0-0', 'folder' => $this->root . '/media/Reported', 'local' => $this->root . '/media/Reported', 'media_type' => 'movie', 'manager' => '', 'servers' => [], 'mapping' => '',
        ]]];
        mkdir($this->root . '/media/Mixed2', recursive: true);
        $plans[] = ['name' => 'Mixed', 'paths' => [
            ['key' => '1-0', 'folder' => $this->root . '/media/Mixed', 'local' => $this->root . '/media/Mixed', 'media_type' => 'series', 'manager' => '', 'servers' => [], 'mapping' => ''],
            ['key' => '1-1', 'folder' => $this->root . '/media/Mixed2', 'local' => $this->root . '/media/Mixed2', 'media_type' => 'movie', 'manager' => '', 'servers' => [], 'mapping' => ''],
        ]];

        [$status, $refusal] = $this->create($plans, []);

        self::assertSame([200, ''], [$status, $refusal]);
        $views = [];
        foreach ($this->service(LibraryRegistry::class)->getLibraries() as $library) {
            $views[$library->name] = $library->defaultView;
        }
        self::assertSame([
            'Films'    => LibraryDefaultView::Flat,
            'Shows'    => LibraryDefaultView::Tree,
            'Songs'    => LibraryDefaultView::LastUsed,
            'Misc'     => LibraryDefaultView::LastUsed,
            'Reported' => LibraryDefaultView::Flat,
            'Mixed'    => LibraryDefaultView::LastUsed,
        ], $views);
    }

    /**
     * Each suggestion shows its Default View with the control the Add Library dialogs use,
     * set to the view of its type, and its plan names that view, so the save adds what the
     * card shows. The step's own dialog has the same control under Media Type.
     */
    public function testEachSuggestionAndTheDialogShowTheDefaultView(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        $this->scriptLibraries([
            Result::successWithArray([new HeldLibrary('TV Shows', MediaKind::Series, [$this->root . '/media/tv'])]),
            Result::successWithArray([]),
        ]);

        $html = $this->suggestions();

        self::assertStringContainsString('&quot;default_view&quot;:&quot;folder&quot;', $html);
        self::assertMatchesRegularExpression('/<input type="radio" class="segmented-control__input" id="setup-lib-0-view-folder" name="setup-lib-0-view" value="folder" checked data-setup-view>/', $html);
        self::assertStringContainsString('<span class="setup-lib__view-label" id="setup-lib-0-view-label">Default View</span>', $html);

        $this->service(SetupController::class)->show(new Request('GET', '/setup/libraries', [], [], [], ['step' => 'libraries']));
        $page = $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
        $dialog = substr($page, (int) strpos($page, '<div id="setup-library-modal"'));
        self::assertMatchesRegularExpression('/Media Type<\/label>.*?Default View<\/span>.*?<label class="modal-form-label" for="setup-library-folder">Folder/s', $dialog);
        self::assertMatchesRegularExpression('/id="setup-library-view-flat" name="default_view" value="flat" checked/', $dialog, 'The dialog opens on Movie, so on Flat.');
        self::assertStringContainsString('data-views-by-kind="{&quot;movie&quot;:&quot;flat&quot;,&quot;series&quot;:&quot;folder&quot;', $dialog);
        self::assertStringNotContainsString('The Media page shows a movie library', $dialog);
    }

    /** Plex's libraries lead, Sonarr links to its folder, and a folder Plex names that is not here carries the mapping box. */
    public function testTheListGroupsTheFoldersTheAppsReport(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        file_put_contents($this->root . '/media/tv/episode.mkv', '');
        $this->scriptLibraries([
            Result::successWithArray([
                new HeldLibrary('TV Shows', MediaKind::Series, [$this->root . '/media/tv']),
                new HeldLibrary('Music', MediaKind::Music, ['/nowhere/music']),
            ]),
            Result::successWithArray([new HeldLibrary('tv', null, [$this->root . '/media/tv'])]),
        ]);

        $html = $this->suggestions();

        self::assertStringContainsString('These folders came from Plex and Sonarr, grouped into the libraries Plex keeps.', $html);
        self::assertStringContainsString('hx-swap-oob="true"', $html);
        self::assertStringContainsString('Plex Path Mapping', $html);
        self::assertStringContainsString('Plex names this folder /nowhere/music, and this computer has no folder there.', $html);
        self::assertStringContainsString('name="map[1-0]"', $html);
        self::assertStringContainsString('hx-params="path" hx-sync="closest .setup-libs:queue all"', $html, 'The folders are checked one after another.');
        self::assertStringContainsString('&quot;manager&quot;:&quot;sonarr&quot;', $html);
        self::assertStringNotContainsString('Your Libraries', $html);
        self::assertSame(2, substr_count($html, ' checked data-action-change="setup.library-check" data-setup-proposal>'), 'A checked suggestion stays a proposal until Save, so leaving the step creates no library.');
        self::assertSame(2, substr_count($html, 'data-setup-library data-setup-proposal-row>'));

        // Opened again, nothing starts checked, so the step loads with nothing to save.
        $again = $this->suggestions(firstRun: false);
        self::assertSame([0, 2], [substr_count($again, ' checked data-action-change="setup.library-check"'), substr_count($again, 'data-action-change="setup.library-check"')]);
    }

    /** A connection that sends no folders is named, and the configured libraries lead under their own heading. */
    public function testAFailedConnectionIsNamedAndConfiguredLibrariesLead(): void
    {
        mkdir($this->root . '/media/films', recursive: true);
        $this->addLibrary(new Library('films', 'Films', '', [new LibraryPath($this->root . '/media/films', 'movie', 1, null, false)]));
        $this->scriptLibraries([
            Result::successWithArray([new HeldLibrary('Films', MediaKind::Movie, [$this->root . '/media/films'])]),
            Result::invalidArgumentFailure('Sonarr could not be reached.'),
        ]);

        $html = $this->suggestions();

        self::assertStringContainsString('Sonarr sent no folders. Sonarr could not be reached.', $html);
        self::assertStringContainsString('Your Libraries', $html);
        self::assertMatchesRegularExpression('~Every folder \w+ reported is in a library already, or overlaps one\.~', $html, 'The app that sent no folders is not among them.');
    }

    /** An app that answered with no folder is not said to have reported folders that libraries hold. */
    public function testAnAppThatNamedNoFolderIsNotSaidToHaveReportedOne(): void
    {
        mkdir($this->root . '/media/films', recursive: true);
        $this->addLibrary(new Library('films', 'Films', '', [new LibraryPath($this->root . '/media/films', 'movie', 1, null, false)]));
        $this->scriptLibraries([
            Result::successWithArray([]),
            Result::successWithArray([]),
        ]);

        $html = $this->suggestions();

        self::assertStringContainsString('Your Libraries', $html);
        self::assertMatchesRegularExpression('~\w+ answered and named no folder\.~', $html);
        self::assertStringNotContainsString('reported is in a library already', $html);
    }

    /** The path check counts a folder's files, says a missing one is not here, and names the library a chosen folder overlaps. */
    public function testTheFolderCheckReportsEachState(): void
    {
        mkdir($this->root . '/media/tv/Show', recursive: true);
        file_put_contents($this->root . '/media/tv/Show/one.mkv', '');
        file_put_contents($this->root . '/media/tv/Show/two.mkv', '');
        $this->addLibrary(new Library('tv', 'TV Shows', '', [new LibraryPath($this->root . '/media/tv', 'series', 1, null, false)]));
        $controller = $this->service(SetupLibrariesController::class);

        $controller->folder($this->post('/setup/libraries/folder', ['path' => $this->root . '/media/tv']));
        $found = $this->check();
        $controller->folder($this->post('/setup/libraries/folder', ['path' => $this->root . '/nowhere']));
        $missing = $this->check();
        $controller->folder($this->post('/setup/libraries/folder', ['map' => ['0-0' => $this->root . '/media/tv/Show'], 'new' => '1']));
        $overlap = $this->check();

        self::assertSame(
            [[FolderState::Found, 2, true, ''], [FolderState::Missing, 0, true, ''], [FolderState::Found, 0, true, 'This folder overlaps ' . $this->root . '/media/tv, which the library TV Shows holds.']],
            array_map(static fn(FolderCheck $check): array => [$check->state, $check->files, $check->complete, $check->refusal], [$found, $missing, $overlap]),
        );
    }

    /** The save creates every checked library with its links and writes the chosen folder as a path mapping on the connection. */
    public function testTheSaveCreatesTheLibrariesAndWritesTheMapping(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        mkdir($this->root . '/media/music', recursive: true);
        $tv = ['name' => 'TV Shows', 'paths' => [[
            'key' => '0-0', 'folder' => $this->root . '/media/tv', 'local' => $this->root . '/media/tv',
            'media_type' => 'series', 'manager' => 'sonarr', 'servers' => ['plex'], 'mapping' => null,
        ]]];
        $music = ['name' => 'Music', 'paths' => [[
            'key' => '1-0', 'folder' => '/music', 'local' => '', 'media_type' => 'music', 'manager' => null, 'servers' => ['plex'], 'mapping' => 'plex',
        ]]];

        [$status, $body] = $this->jsonResponse($this->service(SetupLibrariesController::class)->create($this->post('/setup/libraries/create', [
            'library' => [json_encode($tv, JSON_THROW_ON_ERROR), json_encode($music, JSON_THROW_ON_ERROR)],
            'map'     => ['1-0' => $this->root . '/media/music'],
        ])));

        self::assertSame([200, true, 2, 'Added 2 libraries.'], [$status, $this->arrayValue($body)['ok'], $this->arrayValue($body)['created'], $this->arrayValue($body)['message']]);
        $libraries = [];
        foreach ($this->service(LibraryRegistry::class)->getLibraries() as $library) {
            $path = $library->paths[0];
            $libraries[] = [$library->id, $library->name, $path->path, $path->mediaType, $path->connectionId, $path->mediaServers, $path->titleDepth, $path->inotifyEnabled, $path->readOnly];
        }
        self::assertSame([
            ['tv-shows', 'TV Shows', $this->root . '/media/tv', 'series', 'sonarr', ['plex'], 1, true, false],
            ['music', 'Music', $this->root . '/media/music', 'music', null, ['plex'], 2, true, false],
        ], $libraries);
        self::assertSame(
            [['remote' => '/music', 'local' => $this->root . '/media/music']],
            $this->service(ConnectionRegistry::class)->getConnection('plex')?->pathMappings,
        );
    }

    /** Read NFO Files from the Connections step reaches each path the step adds. */
    public function testTheAddedPathsReadNfoFilesWhenTheStepSaysSo(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        mkdir($this->root . '/media/movies', recursive: true);
        $library = fn(string $name, string $folder, string $type): array => ['name' => $name, 'paths' => [[
            'key' => $name, 'folder' => $this->root . '/media/' . $folder, 'local' => $this->root . '/media/' . $folder,
            'media_type' => $type, 'manager' => null, 'servers' => [], 'mapping' => null,
        ]]];

        self::assertSame([200, ''], $this->create([$library('TV', 'tv', 'series')], []));
        self::assertSucceeded($this->service(AppSettingsRepository::class)->upsertRaw(SetupConnections::READ_NFO, '1'));
        // The next request reads the settings again, as this does.
        self::assertSucceeded($this->service(ConfigSettingsHydrator::class)->hydrate($this->service(Config::class)));
        self::assertSame([200, ''], $this->create([$library('Movies', 'movies', 'movie')], []));

        $reads = [];
        foreach ($this->service(LibraryRegistry::class)->getLibraries() as $added) {
            $reads[$added->name] = $added->paths[0]->readNfo;
        }
        self::assertSame(['TV' => false, 'Movies' => true], $reads);
    }

    /** A checked library whose missing folder has no folder chosen refuses the save, and nothing is written. */
    public function testASaveWithAnUnchosenFolderIsRefusedAndWritesNothing(): void
    {
        $music = ['name' => 'Music', 'paths' => [[
            'key' => '0-0', 'folder' => '/music', 'local' => '', 'media_type' => 'music', 'manager' => null, 'servers' => ['plex'], 'mapping' => 'plex',
        ]]];

        [$status, $body] = $this->jsonResponse($this->service(SetupLibrariesController::class)->create($this->post('/setup/libraries/create', [
            'library' => [json_encode($music, JSON_THROW_ON_ERROR)],
            'map'     => ['0-0' => ''],
        ])));

        self::assertSame(
            [400, 'Choose the folder this computer calls /music for Music, or uncheck Music.'],
            [$status, $this->arrayValue($body)['error']],
        );
        self::assertSame([], $this->service(LibraryRegistry::class)->getLibraries());
        self::assertSame([], $this->service(ConnectionRegistry::class)->getConnection('plex')?->pathMappings);
    }

    /** A folder whose count does not come back in time still shows, and a count stopped short says so. */
    public function testACountThatDoesNotAnswerLeavesTheFolderFound(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        $this->diskAnswers = false;

        $this->service(SetupLibrariesController::class)->folder($this->post('/setup/libraries/folder', ['path' => $this->root . '/media/tv']));

        self::assertEquals(new FolderCheck(FolderState::Found, 0, false), $this->check());
    }

    /** The check asks about a full path alone, and a share that does not answer is silent rather than missing. */
    public function testTheFolderCheckAsksOnlyAboutAFullPath(): void
    {
        $asked = $this->silence('//nas/tv');
        $controller = $this->service(SetupLibrariesController::class);

        $controller->folder($this->post('/setup/libraries/folder', ['path' => 'ftp://elsewhere.example/tv', 'new' => '1']));
        $stream = $this->check();
        $controller->folder($this->post('/setup/libraries/folder', ['path' => 'media/tv', 'new' => '1']));
        $relative = $this->check();
        self::assertSame([], $asked->getArrayCopy());
        $controller->folder($this->post('/setup/libraries/folder', ['path' => '//nas/tv']));

        self::assertSame(
            ['Enter the full path of a folder.', 'Enter the full path of a folder.', FolderState::Silent],
            [$stream->refusal, $relative->refusal, $this->check()->state],
        );
    }

    /** A share that does not answer leaves the folders elsewhere answered, and a name that is no path is never asked about. */
    public function testASilentShareSilencesOnlyItsOwnFolders(): void
    {
        mkdir($this->root . '/media/tv', recursive: true);
        $asked = $this->silence('//nas/movies');
        $this->scriptLibraries([
            Result::successWithArray([
                new HeldLibrary('Movies', MediaKind::Movie, ['//nas/movies']),
                new HeldLibrary('TV Shows', MediaKind::Series, [$this->root . '/media/tv']),
                new HeldLibrary('Music', MediaKind::Music, ['/nowhere/music']),
                new HeldLibrary('Odd', MediaKind::Movie, ['ftp://elsewhere.example/movies']),
            ]),
            Result::successWithArray([]),
        ]);

        $this->suggestions();
        $set = $this->rendered['partials/setup/library-suggestions.php']['set'] ?? null;
        self::assertInstanceOf(LibrarySuggestionSet::class, $set);
        $states = [];
        foreach ($set->suggested as $library) {
            $states[$library->name] = $library->paths[0]->folder->state;
        }

        self::assertSame(['Movies' => FolderState::Silent, 'TV Shows' => FolderState::Found, 'Music' => FolderState::Missing, 'Odd' => FolderState::Missing], $states);
        self::assertSame(['//nas/movies', $this->root . '/media/tv', '/nowhere/music'], $asked->getArrayCopy());
    }

    /** The save asks about every folder first, so a share that does not answer refuses it and is never opened here. */
    public function testASaveOfAFolderThatDoesNotAnswerIsRefused(): void
    {
        $this->silence('//nas/movies');
        $movies = ['name' => 'Movies', 'paths' => [[
            'key' => '0-0', 'folder' => '//nas/movies', 'local' => '//nas/movies', 'media_type' => 'movie', 'manager' => null, 'servers' => ['plex'], 'mapping' => null,
        ]]];

        [$status, $error] = $this->create([$movies], []);

        self::assertSame([400, '//nas/movies does not answer. Save again once it does, or uncheck Movies.'], [$status, $error]);
        self::assertSame([], $this->service(LibraryRegistry::class)->getLibraries());

        $movies['paths'][0]['local'] = 'movies';
        self::assertSame([400, 'movies is not the full path of a folder. Choose the folder that holds Movies.'], $this->create([$movies], []));
    }

    /** A save refused after its path mappings were written puts them back. */
    public function testARefusedSaveLeavesNoPathMapping(): void
    {
        mkdir($this->root . '/media/music', recursive: true);
        $this->addLibrary(new Library('music', 'Music', '', [new LibraryPath($this->root . '/media/music', 'music', 2, null, false)]));

        [$status, $error] = $this->create([$this->missingMusic()], ['0-0' => $this->root . '/media/music']);

        self::assertSame(400, $status);
        self::assertStringEndsWith('is already a path of the library "Music", and one folder can be a library path only once.', $error);
        self::assertSame([], $this->service(ConnectionRegistry::class)->getConnection('plex')?->pathMappings);
    }

    /** The chosen folder leads the connection's rules, and a rule the user has for the same folder stays. */
    public function testAMappingKeepsTheRulesTheConnectionHas(): void
    {
        mkdir($this->root . '/media/music', recursive: true);
        $this->changeConfig(static function (array $document): array {
            $connections = is_array($document['connections'] ?? null) ? $document['connections'] : [];
            $plex = is_array($connections['plex'] ?? null) ? $connections['plex'] : [];
            $connections['plex'] = [...$plex, 'path_mappings' => [['remote' => '/music', 'local' => '/mnt/other'], ['remote' => '/tv', 'local' => '/mnt/tv']]];
            $document['connections'] = $connections;

            return $document;
        });

        [$status] = $this->create([$this->missingMusic()], ['0-0' => $this->root . '/media/music']);

        self::assertSame(200, $status);
        self::assertSame(
            [['remote' => '/music', 'local' => $this->root . '/media/music'], ['remote' => '/music', 'local' => '/mnt/other'], ['remote' => '/tv', 'local' => '/mnt/tv']],
            $this->service(ConnectionRegistry::class)->getConnection('plex')?->pathMappings,
        );
    }

    /** A folder chosen that is none refuses the save before anything is written. */
    public function testAChosenFolderThatIsNotThereIsRefused(): void
    {
        self::assertSame(
            [400, $this->root . '/media/nowhere is not a folder on this computer. Choose the folder that holds Music.'],
            $this->create([$this->missingMusic()], ['0-0' => $this->root . '/media/nowhere']),
        );
        self::assertSame([], $this->service(ConnectionRegistry::class)->getConnection('plex')?->pathMappings);
    }

    /** @return array<string, mixed> Plex's music library, whose folder this computer lacks */
    private function missingMusic(): array
    {
        return ['name' => 'Music', 'paths' => [[
            'key' => '0-0', 'folder' => '/music', 'local' => '', 'media_type' => 'music', 'manager' => null, 'servers' => ['plex'], 'mapping' => 'plex',
        ]]];
    }

    /**
     * @param list<array<string, mixed>> $libraries
     * @param array<string, string> $chosen
     * @return array{int, string} the status and the refusal
     */
    private function create(array $libraries, array $chosen): array
    {
        [$status, $body] = $this->jsonResponse($this->service(SetupLibrariesController::class)->create($this->post('/setup/libraries/create', [
            'library' => array_map(static fn(array $library): string => json_encode($library, JSON_THROW_ON_ERROR), $libraries),
            'map'     => $chosen,
        ])));

        return [$status, Cast::toString($this->arrayValue($body)['error'] ?? '')];
    }

    /**
     * Answers every question about a folder from this process except those about `$share`,
     * which get no answer, and keeps each path asked about.
     *
     * @return \ArrayObject<int, string>
     */
    private function silence(string $share): \ArrayObject
    {
        /** @var \ArrayObject<int, string> $asked */
        $asked = new \ArrayObject();
        $answer = static function (mixed $question) use ($share, $asked): mixed {
            [$op, $path] = self::question($question);
            $asked->append($path);

            return $path === $share ? null : DiskOps::answer($op, $path);
        };
        $guard = self::createStub(UnreachableRootGuard::class);
        $guard->method('ask')->willReturnCallback(static fn(array $questions): array => array_filter(
            array_map($answer, $questions),
            static fn(mixed $value): bool => $value !== null,
        ));
        $guard->method('stat')->willReturnCallback(static fn(string $path): mixed => $answer([DiskOps::STAT, $path]));
        $this->replace(UnreachableRootGuard::class, $guard);

        return $asked;
    }

    /** @return array{string, string, int} a disk question as {@see DiskOps::answer()} takes it */
    private static function question(mixed $question): array
    {
        self::assertIsArray($question);

        return [Cast::toString($question[0] ?? ''), Cast::toString($question[1] ?? ''), Cast::toInt($question[2] ?? 0)];
    }

    /**
     * Each connection's libraries in config order: Plex, then Sonarr.
     *
     * @param list<Result<list<HeldLibrary>>> $answers
     */
    private function scriptLibraries(array $answers): void
    {
        $probe = self::createStub(ConnectionRootFolderProbe::class);
        $probe->method('librariesForEach')->willReturn($answers);
        $this->replace(ConnectionRootFolderProbe::class, $probe);
    }

    /** The suggestions fragment as the visitor reads it, on a first run unless told otherwise. */
    private function suggestions(bool $firstRun = true): string
    {
        $this->service(SetupLibrariesController::class)->suggestions(new Request('GET', '/setup/libraries/suggestions', $firstRun ? ['run' => 'first'] : []));
        $data = Cast::toStringKeyedArray($this->rendered['partials/setup/library-suggestions.php']);
        self::assertInstanceOf(LibrarySuggestionSet::class, $data['set']);

        return $this->realRenderer->render('partials/setup/library-suggestions.php', $data);
    }

    /** The folder check the last request rendered. */
    private function check(): FolderCheck
    {
        $check = $this->rendered['partials/setup/folder-check.php']['check'] ?? null;
        self::assertInstanceOf(FolderCheck::class, $check);

        return $check;
    }

    private function addLibrary(Library $library): void
    {
        $this->changeConfig(static function (array $document) use ($library): array {
            $document['libraries'] = [$library->toConfigArray()];

            return $document;
        });
        $this->service(VersionedCache::class)->bump(CacheNamespace::CONFIG_LIBRARIES)->log($this->service(ResultHandler::class), __METHOD__);
    }
}
