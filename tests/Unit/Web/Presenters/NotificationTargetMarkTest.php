<?php

declare(strict_types=1);

namespace Tests\Unit\Web\Presenters;

use App\Notifications\Discord\DiscordTargetModule;
use App\Notifications\NotificationTargetDescriptor;
use App\Notifications\NotificationTargetGroup;
use App\Notifications\Script\ScriptTargetModule;
use App\Notifications\Webhook\WebhookTargetModule;
use App\Web\Config\Icon;
use App\Web\Presenters\NotificationTargetMark;
use PHPUnit\Framework\TestCase;

/** A target type's mark is its service's logo, else its group's icon, else its initial. */
final class NotificationTargetMarkTest extends TestCase
{
    public function testAChatTypeDrawsItsServicesLogo(): void
    {
        self::assertSame(
            '<span class="settings-mark" aria-hidden="true"><span class="logo settings-mark__logo" data-logo="discord" aria-hidden="true"></span></span>',
            NotificationTargetMark::html(DiscordTargetModule::descriptors()[0], 'discord'),
        );
    }

    public function testATypeWithNoLogoDrawsItsGroupsIcon(): void
    {
        self::assertSame(
            '<span class="settings-mark settings-mark--letter" aria-hidden="true"><i class="' . Icon::CustomWebhookSource->classes() . '"></i></span>',
            NotificationTargetMark::html(WebhookTargetModule::descriptors()[0], 'webhook'),
        );
        self::assertStringContainsString(Icon::CustomCommandSource->classes(), NotificationTargetMark::html(ScriptTargetModule::descriptors()[0], 'script'));
    }

    public function testAnUnknownKindOrALogolessChatTypeDrawsTheKindsInitial(): void
    {
        self::assertSame('<span class="settings-mark settings-mark--letter" aria-hidden="true">G</span>', NotificationTargetMark::html(null, 'gotify'));

        $logoless = new NotificationTargetDescriptor('gotify', 'Gotify', ScriptTargetModule::descriptors()[0]->sender, NotificationTargetGroup::Chat);
        self::assertSame('<span class="settings-mark settings-mark--letter" aria-hidden="true">G</span>', NotificationTargetMark::html($logoless, 'gotify'));
    }

    public function testOnlyTheChatGroupHasNoIcon(): void
    {
        self::assertSame(Icon::CustomWebhookSource->classes(), NotificationTargetMark::groupIcon(NotificationTargetGroup::Webhook));
        self::assertSame(Icon::CustomCommandSource->classes(), NotificationTargetMark::groupIcon(NotificationTargetGroup::Script));
        self::assertSame('', NotificationTargetMark::groupIcon(NotificationTargetGroup::Chat));
    }
}
