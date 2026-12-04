<?php

declare(strict_types=1);

namespace Tests\Integration\Backup\SettingsBundle;

use App\Backup\SettingsBundle\NotificationTargetBundleSection;
use App\Notifications\ChatMessageChoices;
use App\Notifications\NotificationEventType;
use App\Notifications\NotificationTarget;
use App\Notifications\NotificationTargetRepository;
use App\Tasks\User\Convert\Remux;
use Tests\Support\Tasks\TaskKeys;
use Tests\Support\Web\ControllerDatabaseTest;

/**
 * The bundle's notification targets: names, events and message choices travel, secrets stay,
 * libraries travel by config key, and an import never widens what a target receives.
 */
final class NotificationTargetBundleSectionTest extends ControllerDatabaseTest
{
    private const string URL = 'https://hooks.example.test/private-path-7a1b';

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->exec("UPDATE libraries SET config_key = 'small-library' WHERE id = 1");
        $this->insert('libraries', ['id' => 2, 'name' => 'Keyless library']);
    }

    public function testATargetTravelsWithoutItsSecretsAndArrivesSwitchedOff(): void
    {
        $remux = TaskKeys::of(Remux::class);
        $id = $this->created('Home Automation', ['url' => self::URL, 'signingSecret' => 'whsec_AAAA']);
        $this->subscribe($id, [
            'task.finished' => ['tasks' => [$remux], 'startedBy' => 'person', 'changedOnly' => true],
            'title.added'   => ['libraries' => [1]],
            'scan.finished' => ['libraries' => [], 'changedOnly' => false],
        ]);

        $exported = $this->section()->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        $rows = json_decode((string) json_encode($exported->getValue()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertStringNotContainsString('private-path-7a1b', (string) json_encode($rows));
        self::assertStringNotContainsString('whsec_AAAA', (string) json_encode($rows));
        $events = is_array($rows[0] ?? null) ? $rows[0]['events'] ?? null : null;
        self::assertIsArray($events);
        self::assertSame(['libraries' => ['small-library']], $events['title.added'] ?? null);

        self::assertTrue($this->service(NotificationTargetRepository::class)->delete($id)->isSuccess());
        $skipped = [];
        $imported = $this->section()->import($rows, $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame([1, []], [$imported->getValue(), $skipped]);
        $target = $this->only();
        self::assertSame(['Home Automation', 'webhook', false, []], [$target->name, $target->kind, $target->isEnabled, $target->secrets]);
        self::assertSame([
            'scan.finished' => ['libraries' => [], 'changedOnly' => false],
            'task.finished' => ['tasks' => [$remux], 'startedBy' => 'person', 'changedOnly' => true],
            'title.added'   => ['libraries' => [1]],
        ], $this->subscriptions($target->id));
    }

    public function testAnExistingTargetKeepsItsSecretsAndItsSwitch(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL]);
        $skipped = [];

        $imported = $this->section()->import([[
            'name' => 'Home Automation', 'kind' => 'webhook', 'settings' => [], 'path_mappings' => [['remote' => '/data', 'local' => '/media']],
            'events' => ['update.available' => []],
        ]], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        $target = $this->only();
        self::assertSame([$id, true, ['url' => self::URL]], [$target->id, $target->isEnabled, $target->secrets]);
        self::assertSame([['remote' => '/data', 'local' => '/media']], $target->pathMappings);
        self::assertSame(['update.available' => []], $this->subscriptions($id));
    }

    public function testAnEventWhoseLibrariesAndTasksAreAllMissingIsLeftOut(): void
    {
        $skipped = [];

        $imported = $this->section()->import([[
            'name' => 'Receiver', 'kind' => 'webhook',
            'events' => [
                'title.added'   => ['libraries' => ['elsewhere']],
                'task.failed'   => ['tasks' => ['f00dcafe']],
                'file.changed'  => ['libraries' => ['elsewhere', 'small-library']],
                'health.alert'  => ['severity' => 'error'],
            ],
        ]], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame([
            'file.changed' => ['tasks' => [], 'libraries' => [1], 'changes' => []],
            'health.alert' => ['severity' => 'error'],
        ], $this->subscriptions($this->only()->id));
        self::assertCount(3, $skipped);
        self::assertStringContainsString('left out Title Added', $skipped[0]);
        self::assertStringContainsString('left out Task Failed', $skipped[1]);
        self::assertSame('Notification target "Receiver" receives File Changed by Task without the library “elsewhere”, which is not here.', $skipped[2]);
    }

    public function testALibraryWithNoConfigKeyNeverWidensTheEventOnImport(): void
    {
        $id = $this->created('Home Automation', ['url' => self::URL]);
        $this->subscribe($id, ['title.added' => ['libraries' => [2]]]);
        $exported = $this->section()->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        $rows = json_decode((string) json_encode($exported->getValue()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertTrue($this->service(NotificationTargetRepository::class)->delete($id)->isSuccess());

        $skipped = [];
        self::assertTrue($this->section()->import($rows, $skipped)->isSuccess());

        self::assertSame([], $this->subscriptions($this->only()->id));
        self::assertCount(1, $skipped);
    }

    public function testATypeNotInstalledOrANameHeldByAnotherTypeIsSkipped(): void
    {
        $this->created('Archive', ['url' => self::URL]);
        $skipped = [];

        $imported = $this->section()->import([
            ['name' => 'Pigeon', 'kind' => 'carrier-pigeon', 'events' => []],
            ['name' => 'Archive', 'kind' => 'script', 'events' => []],
        ], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(0, $imported->getValue());
        self::assertCount(2, $skipped);
        self::assertSame('webhook', $this->only()->kind);
    }

    /** A Script target carries its file and never its approval, and another file switches an existing one off. */
    public function testAScriptTargetTravelsWithItsFileAndWithoutItsApproval(): void
    {
        $sha256 = str_repeat('a', 64);
        $repository = $this->service(NotificationTargetRepository::class);
        $created = $repository->create('Home Script', 'script', true, ['timeLimitSeconds' => 30], [], [], 'notify.sh', $sha256);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $exported = $this->section()->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        $rows = json_decode((string) json_encode($exported->getValue()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertSame('notify.sh', is_array($rows[0] ?? null) ? $rows[0]['script'] ?? null : null);
        self::assertStringNotContainsString($sha256, (string) json_encode($rows));

        self::assertTrue($repository->delete($created->getValue())->isSuccess());
        $skipped = [];
        self::assertTrue($this->section()->import($rows, $skipped)->isSuccess());
        $arrived = $this->only();
        self::assertSame(['notify.sh', null, false, ['timeLimitSeconds' => 30]], [$arrived->scriptName, $arrived->scriptSha256, $arrived->isEnabled, $arrived->settings]);

        self::assertTrue($repository->setScriptEnabled($arrived->id, true, $sha256)->isSuccess());
        $row = is_array($rows[0] ?? null) ? $rows[0] : [];
        self::assertTrue($this->section()->import([[...$row, 'script' => 'other.sh']], $skipped)->isSuccess());
        $switched = $this->only();
        self::assertSame(['other.sh', null, false], [$switched->scriptName, $switched->scriptSha256, $switched->isEnabled]);
        self::assertSame(['Notification target "Home Script" was switched off, because the file gives it another script. Switch it on to run that script.'], $skipped);
    }

    public function testAnImportedBundleKeepsTheMessageChoices(): void
    {
        $choices = [
            'task.finished' => ['template' => '{subject} by {started_by}', 'hiddenFacts' => ['duration', 'target']],
            'title.added'   => ['hiddenFacts' => ['ratings']],
        ];
        $created = $this->service(NotificationTargetRepository::class)->create('Discord Alerts', 'discord', true, [ChatMessageChoices::SETTING => $choices], ['url' => 'https://discord.com/api/webhooks/1/abc']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $this->subscribe($created->getValue(), ['task.finished' => [], 'title.added' => []]);
        $exported = $this->section()->export();
        self::assertTrue($exported->isSuccess(), $exported->getMessage());
        $rows = json_decode((string) json_encode($exported->getValue()), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($rows);
        self::assertTrue($this->service(NotificationTargetRepository::class)->delete($created->getValue())->isSuccess());

        $skipped = [];
        $imported = $this->section()->import($rows, $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame([], $skipped);
        $target = $this->only();
        self::assertSame($choices, $target->settings[ChatMessageChoices::SETTING] ?? null);
        self::assertSame('{subject} by {started_by}', ChatMessageChoices::of($target)->template(NotificationEventType::TaskFinished));
    }

    public function testChoicesTheImportRefusesLeaveTheDefaultMessages(): void
    {
        $skipped = [];

        $imported = $this->section()->import([[
            'name' => 'Phone', 'kind' => 'ntfy', 'events' => ['task.failed' => []],
            'settings' => [ChatMessageChoices::SETTING => ['task.failed' => ['template' => '{poster}']]],
        ]], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertArrayNotHasKey(ChatMessageChoices::SETTING, $this->only()->settings);
        self::assertSame(["Notification target \"Phone\" sends its default messages. Task Failed's message names {poster}, which this event does not carry."], $skipped);
    }

    public function testABundleOlderThanMessageChoicesCarriesNone(): void
    {
        $skipped = [];

        $imported = $this->section()->import([[
            'name' => 'Phone', 'kind' => 'ntfy', 'events' => ['task.failed' => []],
            'settings' => [ChatMessageChoices::SETTING => ['task.failed' => ['hiddenFacts' => ['error']]]],
        ]], $skipped, false);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertArrayNotHasKey(ChatMessageChoices::SETTING, $this->only()->settings);
    }

    /**
     * A format 9 bundle cannot express message choices, so the existing target keeps its own
     * for the events it still receives, and the import report says so.
     */
    public function testAnOlderBundleOverATargetWithChoicesKeepsThem(): void
    {
        $choices = [
            'task.failed'   => ['template' => '{subject}: {error}'],
            'task.finished' => ['hiddenFacts' => ['duration']],
        ];
        $created = $this->service(NotificationTargetRepository::class)->create('Phone', 'ntfy', true, [ChatMessageChoices::SETTING => $choices], ['url' => 'https://ntfy.sh/alerts']);
        self::assertTrue($created->isSuccess(), $created->getMessage());
        $this->subscribe($created->getValue(), ['task.failed' => [], 'task.finished' => []]);
        $skipped = [];

        $imported = $this->section()->import([['name' => 'Phone', 'kind' => 'ntfy', 'events' => ['task.failed' => []], 'settings' => []]], $skipped, false);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertSame(['task.failed' => ['template' => '{subject}: {error}']], $this->only()->settings[ChatMessageChoices::SETTING] ?? null, 'Only the events it still receives keep their choices.');
        self::assertSame(['Notification target "Phone" keeps its message choices here, because the file comes from a version that does not carry them.'], $skipped);
    }

    /** A Webhook or Script target never stores message choices, whatever a bundle carries. */
    public function testAWebhookTargetStoresNoMessageChoices(): void
    {
        $skipped = [];

        $imported = $this->section()->import([[
            'name' => 'Hook', 'kind' => 'webhook', 'events' => ['task.failed' => []],
            'settings' => [ChatMessageChoices::SETTING => ['task.failed' => ['template' => '{subject}']]],
        ]], $skipped);

        self::assertTrue($imported->isSuccess(), $imported->getMessage());
        self::assertArrayNotHasKey(ChatMessageChoices::SETTING, $this->only()->settings);
        self::assertSame([], $skipped);
    }

    private function section(): NotificationTargetBundleSection
    {
        return $this->service(NotificationTargetBundleSection::class);
    }

    /** @param array<string, mixed> $secrets */
    private function created(string $name, array $secrets): int
    {
        $created = $this->service(NotificationTargetRepository::class)->create($name, 'webhook', true, [], $secrets);
        self::assertTrue($created->isSuccess(), $created->getMessage());

        return $created->getValue();
    }

    /** @param array<string, array<string, mixed>> $events */
    private function subscribe(int $id, array $events): void
    {
        self::assertTrue($this->service(NotificationTargetRepository::class)->replaceSubscriptions($id, $events)->isSuccess());
    }

    private function only(): NotificationTarget
    {
        $all = $this->service(NotificationTargetRepository::class)->all();
        self::assertTrue($all->isSuccess(), $all->getMessage());
        self::assertCount(1, $all->getValue());

        return $all->getValue()[0];
    }

    /** @return array<string, array<string, mixed>> */
    private function subscriptions(int $id): array
    {
        $all = $this->service(NotificationTargetRepository::class)->subscriptionsByTarget();
        self::assertTrue($all->isSuccess(), $all->getMessage());
        $mine = $all->getValue()[$id] ?? [];
        ksort($mine);

        return $mine;
    }
}
