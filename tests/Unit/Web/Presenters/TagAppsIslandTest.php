<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Config\Config;
use App\Core\Database\MainDatabase;
use App\Core\Database\Schema\CurrentSchema;
use App\Core\Database\Schema\SchemaDdlOperations;
use App\Core\Database\SqliteConnection;
use App\Core\Database\SqliteRunnerFactory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Library\Files\MediaWriteTransaction;
use App\Library\TitleTags\TagGroupRepository;
use App\Library\TitleTags\TagGroupService;
use App\Web\Presenters\TagAppsIsland;
use App\Web\Query\TagPageSummaryQuery;
use App\Web\Security\CsrfService;
use App\Web\Templating\ViewRenderer;
use PHPUnit\Framework\TestCase;
use Tests\Support\TagSyncFixture;
use Tests\Support\Web\CheckedViewRenderer;

/** The app cards island with a notice or a refusal on its card, over the real partial. */
final class TagAppsIslandTest extends TestCase
{
    private SqliteConnection $db;
    private TagAppsIsland $island;

    protected function setUp(): void
    {
        $this->db = new SqliteConnection(':memory:');
        $main = self::createStub(MainDatabase::class);
        $main->method('getDb')->willReturn($this->db);
        $main->method('getDatabasePath')->willReturn(':memory:');
        $logger = self::createStub(LoggerInterface::class);
        $factory = new SqliteRunnerFactory();
        (new CurrentSchema($main, new SchemaDdlOperations($main, $logger)))->create();
        $transaction = new MediaWriteTransaction($main, $logger, $factory);
        $config = self::createStub(Config::class);
        $config->method('settingInt')->willReturn(15);
        $fixture = TagSyncFixture::create($main, $logger, $factory, $transaction, $config);
        $resultHandler = new ResultHandler($logger);
        $csrf = self::createStub(CsrfService::class);
        $csrf->method('ensureSessionToken')->willReturn('token');
        $this->island = new TagAppsIsland(
            new TagPageSummaryQuery(
                $main,
                $logger,
                $factory,
                $fixture->settings,
                $fixture->engine,
                new TagGroupService(new TagGroupRepository($main, $logger, $factory), $transaction),
                $resultHandler,
            ),
            new CheckedViewRenderer(dirname(__DIR__, 4) . '/src/Web/Views'),
            $csrf,
            $resultHandler,
        );
        self::assertTrue($this->db->exec("INSERT INTO connections (id, config_key, name, type) VALUES
            (1, 'sa', 'Sonarr A', 'sonarr'), (2, 'sb', 'Sonarr B', 'sonarr')"));
    }

    protected function tearDown(): void
    {
        $this->db->close();
    }

    public function testANoticeAndARefusalLandOnTheirOwnCards(): void
    {
        $html = $this->island->html([1 => 'Choose Off, Review or Automatic.'], [2 => 'Settings saved']);

        self::assertMatchesRegularExpression('/data-connection-id="1">.*?Choose Off, Review or Automatic\..*?data-connection-id="2">.*?Settings saved/s', $html);
        self::assertStringContainsString('id="ttag-header-sub" class="settings-header-sub" hx-swap-oob="true"', $html);
        self::assertStringContainsString('hx-get="/partials/tags/sync/2"', $html, 'each card opens its own sync settings');
        self::assertStringNotContainsString('ctx-dialog-anchor" hx-swap-oob', $html);
    }

    public function testClosingADialogEmptiesTheAnchorOutOfBand(): void
    {
        self::assertStringContainsString(
            '<div id="ctx-dialog-anchor" hx-swap-oob="innerHTML"></div>',
            $this->island->html(closeDialog: true),
        );
    }

    public function testAFailedSummaryRendersItsReason(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tag_definitions'));

        self::assertStringContainsString('Could not load the connections.', $this->island->html());
    }

    public function testCardsDefaultToAnOrdinarySwap(): void
    {
        $html = $this->island->html();
        self::assertMatchesRegularExpression('/id="ttag-apps"(?![^>]*hx-swap-oob)/', $html);
        self::assertMatchesRegularExpression('/id="ttag-apps"[^>]*hx-swap-oob="true"/', $this->island->html(outOfBand: true));
    }

    public function testFailedSummaryKeepsTheCompleteEscapedCallout(): void
    {
        self::assertTrue($this->db->exec('DROP TABLE tag_definitions'));
        $html = $this->island->html();
        self::assertStringStartsWith('<div class="callout callout--danger" role="alert">' . \App\Web\Config\Icon::StatusError->html() . '<span>Could not load the connections. ', $html);
        self::assertStringEndsWith('</span></div>', $html);
        self::assertStringNotContainsString('tag_definitions', $html);
    }
}
