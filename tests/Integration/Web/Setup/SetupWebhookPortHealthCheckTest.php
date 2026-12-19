<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Config\Deployment\PortChangeNotice;
use App\Connections\Registry\ConnectionRegistry;
use App\Core\Utils\NameMark;
use App\Core\Utils\ResultHandler;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\CleanSubtitleFiles;
use App\Web\Setup\SetupWebhookJobs;
use App\Web\Setup\SetupWebhookPortHealthCheck;
use App\Web\Setup\SetupWebhookPortMove;
use DateTimeImmutable;
use Tests\Support\AssertsResults;
use Tests\Support\Health\AssertsNotChecked;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * The item on Settings, Status that offers to move the webhooks Setup added after a port change.
 * It fires while a port change waits and an enabled app holds a trigger Setup made, and it stays
 * quiet without either, so it asks no app and reads only the record and the database.
 */
final class SetupWebhookPortHealthCheckTest extends SettingsControllerFixture
{
    use AssertsNotChecked;
    use AssertsResults;

    private PortChangeNotice $notice;

    protected function setUp(): void
    {
        parent::setUp();
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => false,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $this->notice = new PortChangeNotice($this->root . '/runtime/' . PortChangeNotice::FILE_NAME);
    }

    public function testItOffersTheMoveForTheAppsThatHoldATriggerSetupMade(): void
    {
        $this->setupTrigger('Sonarr: Library Scan', 'sonarr');
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame(SetupWebhookPortHealthCheck::KEY, $issues[0]->key);
        self::assertSame('Webhooks may still call the old port', $issues[0]->title);
        self::assertStringContainsString(NameMark::fromStars('Tabularr\'s port is now 7677, and the webhook that *Setup*\'s Automation step added to Sonarr may still call port 7676'), $issues[0]->message);
        self::assertTrue($issues[0]->dismissable);
        self::assertSame('2026-12-01T12:00:00+00:00', $issues[0]->fingerprint, 'a later change shows again after a dismissal');
        self::assertSame(SetupWebhookPortMove::URL, $issues[0]->button?->url);
        self::assertSame('Update Webhooks', $issues[0]->button->label);
    }

    /**
     * After a move reached some apps and not others, the item names only the apps that are left,
     * and it reads them from the record, so it still asks no app.
     */
    public function testItNamesOnlyTheAppsAMoveDidNotReach(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'sonarr', 'name' => 'Sonarr', 'type' => 'sonarr', 'enabled' => true,
                    'address' => 'sonarr.invalid', 'port' => 8989, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
                ['id' => 'radarr', 'name' => 'Radarr', 'type' => 'radarr', 'enabled' => true,
                    'address' => 'radarr.invalid', 'port' => 7878, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $this->setupTrigger('Sonarr: Library Scan', 'sonarr');
        $this->setupTrigger('Radarr: Library Scan', 'radarr');
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));
        self::assertStringContainsString('added to Radarr and Sonarr may still call port 7676', $this->check()->issues()[0]->message);

        self::assertSucceeded($this->notice->markReached(['radarr']));
        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertStringContainsString(NameMark::fromStars('the webhook that *Setup*\'s Automation step added to Sonarr may still call port 7676'), $issues[0]->message);
        self::assertStringNotContainsString('Radarr', $issues[0]->message . $issues[0]->button?->detail . $issues[0]->button?->workingNote);
        self::assertStringContainsString(NameMark::fromStars('*Update Webhooks* asks Sonarr and moves only the webhook *Setup* added to port 7677.'), $issues[0]->message);
        self::assertSame(NameMark::fromStars('Move the webhook *Setup* added to port 7677?'), $issues[0]->button?->confirm);
        self::assertStringContainsString('Tabularr asks Sonarr for the webhook', $issues[0]->button->detail);
        self::assertStringContainsString('Sonarr gets a new token for it, and every other webhook stays as it is.', $issues[0]->button->detail);
        self::assertSame(
            'Tabularr is asking Sonarr to move its webhook now. Sonarr sends a test message to port 7677 before it saves the webhook, and Tabularr waits up to 40 seconds for it.',
            $issues[0]->button->workingNote,
        );

        self::assertSucceeded($this->notice->markReached(['sonarr']));
        self::assertSame([], $this->check()->issues(), 'with every app reached nothing is left to offer');
    }

    public function testItStaysQuietWithoutAPortChange(): void
    {
        $this->setupTrigger('Sonarr: Library Scan', 'sonarr');

        self::assertSame([], $this->check()->issues());
    }

    public function testItStaysQuietWhenOnlyATriggerSetupDidNotMakeIsLeft(): void
    {
        $this->setupTrigger('Made by hand', null);
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));

        self::assertSame([], $this->check()->issues());
    }

    /**
     * An app whose connection is turned off may still call the old port, so the item stays and says
     * how it ends, with no button, because Tabularr asks no app that is turned off.
     */
    public function testAnAppThatIsTurnedOffKeepsTheItemWithoutAButton(): void
    {
        $this->setupTrigger('Radarr: Library Scan', 'radarr');
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));

        $issues = $this->check()->issues();

        self::assertCount(1, $issues);
        self::assertSame(
            NameMark::fromStars("Tabularr's port is now 7677, and the webhook that *Setup*'s Automation step added to Radarr may still call port 7676, where Tabularr no longer answers. ")
            . 'The connection to Radarr is turned off on ' . NameMark::of(\App\Core\Utils\SettingsPath::Connections->value) . ', so Tabularr does not ask Radarr. '
            . NameMark::fromStars('Once the connection is turned on again, this item offers *Update Webhooks*, which moves the webhook to port 7677. ')
            . 'If Tabularr no longer uses Radarr, removing its connection there ends this item.',
            $issues[0]->message,
        );
        self::assertNull($issues[0]->button);
    }

    /**
     * The opening sentence, the question, and the working note name the apps in one order, by name,
     * whatever the triggers are called.
     */
    public function testEverySentenceNamesTheAppsInOneOrder(): void
    {
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [];
            foreach (['sonarr' => ['Sonarr', 8989], 'radarr' => ['Radarr', 7878], 'lidarr' => ['Lidarr', 8686]] as $id => [$name, $port]) {
                $document['connections'][] = ['id' => $id, 'name' => $name, 'type' => $id, 'enabled' => true,
                    'address' => $id . '.invalid', 'port' => $port, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'];
            }

            return $document;
        });
        // A person may rename a trigger, so the triggers' own order is not the apps' order.
        $this->setupTrigger('A scan from Sonarr', 'sonarr');
        $this->setupTrigger('B scan from Lidarr', 'lidarr');
        $this->setupTrigger('C scan from Radarr', 'radarr');
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));

        $issue = $this->check()->issues()[0];

        self::assertStringContainsString('added to Lidarr, Radarr, and Sonarr may still call', $issue->message);
        self::assertStringContainsString('Tabularr asks Lidarr, Radarr, and Sonarr for the webhook', (string) $issue->button?->detail);
        self::assertStringStartsWith('Tabularr is asking Lidarr, Radarr, and Sonarr to move', (string) $issue->button?->workingNote);
    }

    private function setupTrigger(string $name, ?string $connectionKey): void
    {
        self::assertSucceeded($this->service(TriggerRepository::class)->create($name, 'sonarr', TaskKeys::of(CleanSubtitleFiles::class), [], null, true, '', $connectionKey));
    }

    /**
     * A list of triggers that does not read while the port changed keeps Settings, Status from
     * saying that no problem was detected, because nobody knows then whether a webhook still calls
     * the old port.
     */
    public function testATriggerListThatDoesNotReadIsNotChecked(): void
    {
        self::assertSucceeded($this->notice->record(7676, 7677, new DateTimeImmutable('2026-12-01T12:00:00Z')));
        $triggers = self::createStub(TriggerRepository::class);
        $triggers->method('listAll')->willReturn(\App\Core\Models\Result::databaseFailure('The database is locked.'));

        self::assertNotChecked(new SetupWebhookPortHealthCheck(
            $this->notice,
            $triggers,
            $this->service(ConnectionRegistry::class),
            $this->service(ResultHandler::class),
            new SetupWebhookJobs($this->root . '/runtime'),
        )->issues(), SetupWebhookPortHealthCheck::KEY);
    }

    private function check(): SetupWebhookPortHealthCheck
    {
        return new SetupWebhookPortHealthCheck(
            $this->notice,
            $this->service(TriggerRepository::class),
            $this->service(ConnectionRegistry::class),
            $this->service(ResultHandler::class),
            new SetupWebhookJobs($this->root . '/runtime'),
        );
    }
}
