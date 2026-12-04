<?php

declare(strict_types=1);

namespace Tests\Integration\Web\Setup;

use App\Auth\ApiTokenRepository;
use App\Auth\ApiTokenService;
use App\Connections\Registry\Connection;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Cast;
use App\MediaManager\MediaManagerWebhookSetups;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhook;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetup;
use App\MediaProcessing\Subtitles\Downloads\SubtitleManagerWebhookSetups;
use App\Scheduling\ScheduleSeeder;
use App\Tasks\Execution\TaskRegistry;
use App\Tasks\Triggers\Trigger;
use App\Tasks\Triggers\TriggerRepository;
use App\Tasks\User\Subtitles\FixSubtitleFiles;
use App\Web\Controllers\SetupController;
use App\Web\Http\Request;
use App\Web\Setup\SetupTriggers;
use Tests\Support\AssertsResults;
use Tests\Support\Web\SettingsControllerFixture;

/**
 * Setup's Automation step for a Bazarr connection: it writes Tabularr's trigger into Bazarr's
 * one webhook address, keeps a trigger the person already set there, and replaces an address
 * that is not Tabularr's only after the person said yes. A fake stands in for Bazarr, so nothing
 * leaves the test.
 */
final class SetupBazarrTriggerTest extends SettingsControllerFixture
{
    use AssertsResults;

    private const string ADDRESS = 'http://192.168.1.10:7676';

    /** @var list<array{url: string, token: string}> */
    private array $installs = [];

    /** The webhook the fake Bazarr holds. */
    private ?SubtitleManagerWebhook $held = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::assertSucceeded($this->service(ScheduleSeeder::class)->ensureSystemSchedules());
        $this->changeConfig(static function (array $document): array {
            $document['connections'] = [
                ['id' => 'bazarr', 'name' => 'Bazarr', 'type' => 'bazarr', 'enabled' => true,
                    'address' => 'bazarr.invalid', 'port' => 6767, 'ssl' => false, 'base_url' => '', 'api_key' => 'key'],
            ];

            return $document;
        });
        $this->replace(MediaManagerWebhookSetups::class, new MediaManagerWebhookSetups([]));
        $this->replace(SubtitleManagerWebhookSetups::class, new SubtitleManagerWebhookSetups(['bazarr' => $this->fakeBazarr()]));
    }

    public function testSaveWritesTheTriggerAndItsTokenIntoBazarrOnce(): void
    {
        $page = $this->automationPage();
        self::assertStringContainsString('Sets the webhook of Bazarr, so each subtitle it downloads shows on the New Subtitles page', $page);
        self::assertStringNotContainsString('Check from', $page, 'Bazarr sends no test message to an address it has not saved');

        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr']));

        $trigger = $this->trigger('Bazarr: Library Scan');
        self::assertSame([Trigger::SOURCE_BAZARR, $this->service(TaskRegistry::class)->scanKeyFor('scan'), 'bazarr'], [$trigger->source, $trigger->taskKey, $trigger->connectionKey]);
        self::assertCount(1, $this->installs);
        self::assertSame(self::ADDRESS . '/hooks/triggers/' . $trigger->uid . '/bazarr-library-scan', $this->installs[0]['url']);
        $token = $this->service(ApiTokenRepository::class)->findById((int) $trigger->tokenId)->getValue();
        self::assertNotNull($token);
        self::assertTrue($token->hasScope(ApiTokenService::SCOPE_TRIGGERS_FIRE));
        self::assertNotSame('', $this->installs[0]['token']);

        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr'], ['bazarr']));
        self::assertCount(1, $this->installs, 'a Bazarr that calls its trigger is left alone');
        self::assertStringContainsString('name="trigger_set[]" value="bazarr"', $this->automationPage());
    }

    public function testAnAddressThatIsNotTabularrsIsReplacedOnlyAfterAYes(): void
    {
        $this->held = new SubtitleManagerWebhook('http://autopulse.invalid:2875/triggers/bazarr', true);

        $page = $this->automationPage();
        self::assertStringContainsString('data-setup-replaces="http://autopulse.invalid:2875/triggers/bazarr"', $page);
        self::assertStringContainsString('Its webhook calls http://autopulse.invalid:2875/triggers/bazarr now, which is not Tabularr', $page);
        self::assertStringNotContainsString('value="bazarr" checked', $page, 'it waits for a yes, so it is never checked for the person');

        $refused = $this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr']);
        self::assertTrue($refused->isFailure());
        self::assertStringContainsString('The webhook of Bazarr calls http://autopulse.invalid:2875/triggers/bazarr, which is not a trigger of Tabularr.', $refused->getMessage());
        self::assertSame([], $this->installs);
        self::assertSame(0, $this->service(TriggerRepository::class)->findIdByName('Bazarr: Library Scan')->getValue());
        self::assertSame([], $this->service(ApiTokenRepository::class)->listAll()->getValue(), 'no token is minted');

        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr'], [], ['bazarr']));
        self::assertCount(1, $this->installs);
    }

    /** A trigger the person made on Settings → Triggers and set in Bazarr stays, with its own task. */
    public function testATriggerBazarrAlreadyCallsIsKeptWithItsTask(): void
    {
        $repository = $this->service(TriggerRepository::class);
        $token = $this->service(ApiTokenService::class)->mint('Mine', [ApiTokenService::SCOPE_TRIGGERS_FIRE])->getValue()['model'];
        $task = $this->service(TaskRegistry::class)->keyFor(FixSubtitleFiles::class);
        self::assertNotSame('', $task);
        $id = Cast::toInt($repository->create('Clean Bazarr Subtitles', Trigger::SOURCE_BAZARR, $task, [], $token->id, true)->getValue());
        $uid = $repository->getById($id)->getValue()->uid;
        $this->held = new SubtitleManagerWebhook(self::ADDRESS . '/hooks/triggers/' . $uid . '/clean-bazarr-subtitles', true);

        $page = $this->automationPage();
        self::assertStringContainsString('name="trigger_set[]" value="bazarr"', $page);
        self::assertStringNotContainsString('data-setup-replaces', $page);

        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr'], ['bazarr']));
        self::assertSame([], $this->installs);
        self::assertSame(0, $repository->findIdByName('Bazarr: Library Scan')->getValue(), 'no second trigger is made');
        self::assertSame(['bazarr', $task], [$repository->getById($id)->getValue()->connectionKey, $repository->getById($id)->getValue()->taskKey]);
    }

    /** A webhook that is off is turned on by the next save, which writes it again. */
    public function testAWebhookThatIsOffIsTurnedOnAgain(): void
    {
        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr']));
        $this->held = new SubtitleManagerWebhook($this->installs[0]['url'], false);

        self::assertStringNotContainsString('name="trigger_set[]" value="bazarr"', $this->automationPage());
        self::assertSucceeded($this->service(SetupTriggers::class)->save(self::ADDRESS, [], ['bazarr']));
        self::assertCount(2, $this->installs);
        self::assertTrue($this->held->enabled);
    }

    private function trigger(string $name): Trigger
    {
        $id = $this->service(TriggerRepository::class)->findIdByName($name)->getValue();
        self::assertGreaterThan(0, $id, $name);

        return $this->service(TriggerRepository::class)->getById($id)->getValue();
    }

    /** The Automation step opened again, as the visitor reads it. */
    private function automationPage(): string
    {
        $response = $this->service(SetupController::class)->show(new Request('GET', '/setup/automation', [], ['host' => '192.168.1.10:7676'], [], ['step' => 'automation']));
        self::assertSame(200, $response->getStatusCode());

        return $this->realRenderer->render('pages/setup/page.php', Cast::toStringKeyedArray($this->rendered['pages/setup/page.php']));
    }

    private function fakeBazarr(): SubtitleManagerWebhookSetup
    {
        return new class ($this) implements SubtitleManagerWebhookSetup {
            public function __construct(private readonly SetupBazarrTriggerTest $test) {}

            public function types(): array
            {
                return ['bazarr'];
            }

            public function installed(Connection $connection): Result
            {
                return Result::successWithNullableObject($this->test->held(), SubtitleManagerWebhook::class, '', LogLevel::Debug);
            }

            public function install(Connection $connection, string $url, #[\SensitiveParameter] string $token): Result
            {
                $this->test->installed($url, $token);

                return Result::success();
            }
        };
    }

    public function held(): ?SubtitleManagerWebhook
    {
        return $this->held;
    }

    /** Records an install and holds what it wrote, as Bazarr saves it. */
    public function installed(string $url, #[\SensitiveParameter] string $token): void
    {
        $this->installs[] = ['url' => $url, 'token' => $token];
        $this->held = new SubtitleManagerWebhook($url, true);
    }
}
