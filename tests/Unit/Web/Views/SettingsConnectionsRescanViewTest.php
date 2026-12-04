<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Views;

use App\Config\Model\MediaKind;
use App\Connections\Registry\ConnectionRegistry;
use App\Connections\Registry\ConnectionRole;
use App\Connections\Registry\ConnectionTypeDescriptor;
use App\Connections\Registry\ConnectionTypes;
use App\Connections\Registry\ScanRequests;
use App\Connections\Servarr\ServarrModule;
use App\Connections\Servarr\Services\ServarrConnectionContextFactory;
use App\Connections\Servarr\Services\ServarrLibraryRescan;
use App\Connections\Servarr\Updates\ServarrCommandProcessor;
use App\Core\Utils\DateFormatter;
use App\Core\Utils\TitleCase;
use App\Kernel\Definitions\ConnectionsDefinitions;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\Connections\FakeConnectionModule;
use Tests\Support\Web\CheckedViewRenderer;

/**
 * The library rescan in a connection row's menu: offered for an enabled connection whose type
 * can rescan a title, and named for the library kind its descriptor declares.
 */
final class SettingsConnectionsRescanViewTest extends TestCase
{
    /** The row and its rescan menu share the noun computed from the descriptor's library kind. */
    public function testTheRowCarriesTheRescanNounForEveryLibraryKind(): void
    {
        foreach (['series' => 'series', 'movie' => 'movies', 'music' => 'music', '' => 'titles'] as $kind => $noun) {
            FakeConnectionModule::$descriptors = [
                new ConnectionTypeDescriptor('fakekind', ConnectionRole::MediaManager, 'Fake Kind', 4321, null, ScanRequests::All, MediaKind::fromPathType($kind)),
            ];
            try {
                ConnectionTypes::install([...ConnectionsDefinitions::MODULES, FakeConnectionModule::class]);
                $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
                $html = $renderer->render('partials/settings/connections/table.php', [
                    'connections' => [['id' => 'conn', 'name' => 'Lab', 'type' => 'fakekind', 'enabled' => true, 'address' => 'localhost']],
                    'rescan_types' => ['fakekind'],
                    'metadata_precedence' => [],
                ]);

                self::assertMatchesRegularExpression('/class="connection-row-name"[^>]*data-conn-rescan-noun="' . $noun . '"/s', $html);
                self::assertStringContainsString('Rescan All ' . TitleCase::apply($noun), $html);
            } finally {
                ConnectionTypes::install(ConnectionsDefinitions::MODULES);
                FakeConnectionModule::$descriptors = [];
            }
        }
    }

    public function testEveryMediaManagerOffersItsLibraryRescanWhenEnabled(): void
    {
        $types = $this->servarrRescanTypes();

        self::assertSame(['Rescan All Series'], $this->rescanLabels('sonarr', true, $types));
        self::assertSame(['Rescan All Movies'], $this->rescanLabels('radarr', true, $types));
        self::assertSame(['Rescan All Music'], $this->rescanLabels('lidarr', true, $types));
        self::assertSame([], $this->rescanLabels('tdarr', true, $types));
        self::assertSame([], $this->rescanLabels('sonarr', false, $types));
    }

    /** A type the rescan registry serves is offered the rescan, worded from its library kind. */
    public function testANewTypeIsOfferedTheRescanInItsLibraryKind(): void
    {
        FakeConnectionModule::$descriptors = [
            new ConnectionTypeDescriptor('fakemusic', ConnectionRole::MediaManager, 'Fake Music', 4321, null, ScanRequests::All, MediaKind::Music),
        ];
        try {
            ConnectionTypes::install([ServarrModule::class, FakeConnectionModule::class]);

            self::assertSame(['Rescan All Music'], $this->rescanLabels('fakemusic', true, ['fakemusic']));
            self::assertSame([], $this->rescanLabels('fakemusic', true, []));
        } finally {
            ConnectionTypes::install(ConnectionsDefinitions::MODULES);
            FakeConnectionModule::$descriptors = [];
        }
    }

    /** @return list<string> the types the shipped library rescan declares */
    private function servarrRescanTypes(): array
    {
        $rescan = new ServarrLibraryRescan(
            new ServarrConnectionContextFactory(self::createStub(ConnectionRegistry::class)),
            self::createStub(ServarrCommandProcessor::class),
        );

        return $rescan->types();
    }

    /**
     * The labels of the rescan options in one connection row's menu.
     *
     * @param list<string> $rescanTypes
     * @return list<string>
     */
    private function rescanLabels(string $type, bool $enabled, array $rescanTypes): array
    {
        $renderer = new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views');
        $renderer->setGlobal('dateFormatter', new DateFormatter(DateFormatter::FORMAT_ISO, 'UTC'));
        $html = $renderer->render('partials/settings/connections/table.php', [
            'connections' => [[
                'id'      => 'conn',
                'name'    => 'Lab',
                'type'    => $type,
                'enabled' => $enabled,
                'address' => 'localhost',
            ]],
            'connection_outages'   => [],
            'rescan_types'        => $rescanTypes,
            'metadata_precedence' => [],
        ]);

        if (preg_match('/data-connection-actions="([^"]*)"/', $html, $match) !== 1) {
            self::fail('The row renders no actions menu.');
        }
        $actions = json_decode(html_entity_decode($match[1], ENT_QUOTES), true);
        self::assertIsArray($actions);
        self::assertIsArray($actions['options'] ?? null);

        $labels = [];
        foreach ($actions['options'] as $option) {
            if (is_array($option) && ($option['value'] ?? null) === 'rescan' && is_string($option['label'] ?? null)) {
                $labels[] = $option['label'];
            }
        }

        return $labels;
    }
}
