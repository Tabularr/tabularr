<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications;

use App\Config\Config;
use App\Core\AppAddress;
use App\Core\DataFolder\HandFilledFolder;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\ResultHandler;
use App\Core\Utils\SystemMonotonicClock;
use App\Core\Utils\TempPathProvider;
use App\Kernel\Definitions\CoreDefinitions;
use App\Notifications\Apprise\AppriseTargetSender;
use App\Notifications\Discord\DiscordTargetSender;
use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\NotificationTargetModule;
use App\Notifications\NotificationTargetRepository;
use App\Notifications\Ntfy\NtfyTargetSender;
use App\Notifications\Script\ScriptProcess;
use App\Notifications\Script\ScriptTargetSender;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Notifications\Webhook\WebhookTargetSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\Notifications\FixedPosters;

/** The catalog installs the shipped modules and refuses each kind of defective declaration. */
final class NotificationTargetTypesTest extends TestCase
{
    public function testTheShippedModulesInstallWithWebhookFirst(): void
    {
        $address = new AppAddress(self::createStub(Config::class));
        $script = new ScriptTargetSender(
            new HandFilledFolder(sys_get_temp_dir()),
            new ScriptProcess(new SystemMonotonicClock(), self::createStub(TempPathProvider::class), self::createStub(LoggerInterface::class)),
            self::createStub(NotificationTargetRepository::class),
            self::createStub(ResultHandler::class),
            self::createStub(LoggerInterface::class),
        );
        $types = new \App\Notifications\NotificationTargetTypes(CoreDefinitions::NOTIFICATION_TARGET_MODULES, [
            WebhookTargetSender::class => new WebhookTargetSender(),
            DiscordTargetSender::class => new DiscordTargetSender($address, new FixedPosters()),
            NtfyTargetSender::class    => new NtfyTargetSender($address, new FixedPosters()),
            AppriseTargetSender::class => new AppriseTargetSender($address, new FixedPosters()),
            ScriptTargetSender::class  => $script,
        ]);

        self::assertSame(['webhook', 'discord', 'ntfy', 'apprise', 'script'], array_map(static fn(NotificationTargetDescriptor $descriptor): string => $descriptor->kind, $types->all()));
        self::assertSame('Webhook', $types->find('webhook')?->name);
        self::assertInstanceOf(WebhookTargetSender::class, $types->sender('webhook'));
        foreach (['discord', 'ntfy', 'apprise'] as $kind) {
            self::assertSame(NotificationTargetGroup::Chat, $types->find($kind)?->group, $kind);
        }
        self::assertSame(NotificationTargetGroup::Script, $types->find('script')?->group);
        self::assertSame($script, $types->sender('script'));
    }

    public function testAKindTwoModulesDeclareIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('declared twice');

        new \App\Notifications\NotificationTargetTypes([WebhookTargetModule::class, DuplicateWebhookModule::class], [WebhookTargetSender::class => new WebhookTargetSender()]);
    }

    public function testAMalformedKindIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('not lowercase letters and digits');

        new \App\Notifications\NotificationTargetTypes([MalformedKindModule::class], [WebhookTargetSender::class => new WebhookTargetSender()]);
    }

    public function testASenderTheModuleDoesNotListIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('does not list');

        new \App\Notifications\NotificationTargetTypes([UnlistedSenderModule::class], [WebhookTargetSender::class => new WebhookTargetSender()]);
    }
}

final class DuplicateWebhookModule implements NotificationTargetModule
{
    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor('webhook', 'Another Webhook', WebhookTargetSender::class)];
    }

    public static function services(): array
    {
        return [WebhookTargetSender::class];
    }
}

final class MalformedKindModule implements NotificationTargetModule
{
    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor('Web-Hook', 'Web Hook', WebhookTargetSender::class)];
    }

    public static function services(): array
    {
        return [WebhookTargetSender::class];
    }
}

final class UnlistedSenderModule implements NotificationTargetModule
{
    public static function descriptors(): array
    {
        return [new NotificationTargetDescriptor('hook', 'Hook', WebhookTargetSender::class)];
    }

    public static function services(): array
    {
        return [];
    }
}
