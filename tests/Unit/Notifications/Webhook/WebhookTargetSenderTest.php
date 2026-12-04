<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Webhook;

use App\Config\SettingsRegistry;
use App\Notifications\NotificationDelivery;
use App\Notifications\NotificationDeliveryState;
use App\Notifications\NotificationTarget;
use App\Notifications\Webhook\WebhookSignature;
use App\Notifications\Webhook\WebhookTargetSender;
use PHPUnit\Framework\TestCase;

/** A webhook request carries the stored body, the Standard Webhooks headers and the target's own headers. */
final class WebhookTargetSenderTest extends TestCase
{
    private const string SECRET = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';

    private const string MESSAGE_ID = 'msg_2c1f0b6e9d8a47b3a5e4f6d7c8b9a0e1';

    public function testTheRequestIsSignedOverTheStoredBody(): void
    {
        $delivery = $this->delivery('{"id":"01JC8Q2W7N4X5R6T8Y9Z0A1B2C"}');

        $request = (new WebhookTargetSender())->request(
            $this->target(['url' => 'https://hooks.example.test/in?key=k', 'signingSecret' => self::SECRET, 'headers' => ['X-Team' => 'media']]),
            $delivery,
            1614265330,
        );

        self::assertTrue($request->isSuccess(), $request->getMessage());
        $built = $request->getValue();
        self::assertSame('https://hooks.example.test/in?key=k', $built->url);
        self::assertSame($delivery->body, $built->body);
        self::assertContains('webhook-id: ' . self::MESSAGE_ID, $built->headers);
        self::assertNotContains('webhook-id: 42', $built->headers, 'The row id left the app.');
        self::assertContains('webhook-timestamp: 1614265330', $built->headers);
        self::assertContains('webhook-signature: ' . WebhookSignature::sign(self::SECRET, self::MESSAGE_ID, 1614265330, $delivery->body), $built->headers);
        self::assertContains('Content-Type: application/json', $built->headers);
        self::assertContains('X-Team: media', $built->headers);
    }

    /** A row stored before message ids existed is refused rather than sent under its row id. */
    public function testADeliveryWithoutAMessageIdIsRefused(): void
    {
        $request = (new WebhookTargetSender())->request($this->target(['url' => 'http://127.0.0.1:9/in']), $this->delivery('{}', ''), 1);

        self::assertTrue($request->isFailure());
        self::assertSame('The delivery has no message ID to send as webhook-id.', $request->getMessage());
    }

    public function testATargetWithoutASecretSendsNoSignature(): void
    {
        $request = (new WebhookTargetSender())->request($this->target(['url' => 'http://127.0.0.1:9/in']), $this->delivery('{}'), 1);

        self::assertTrue($request->isSuccess());
        self::assertSame([], array_values(array_filter($request->getValue()->headers, static fn(string $header): bool => str_starts_with($header, 'webhook-signature'))));
    }

    public function testATargetThatCannotBeSentToIsRefusedWithoutNamingItsAddress(): void
    {
        $sender = new WebhookTargetSender();
        foreach ([
            ['url' => ''],
            ['url' => 'ftp://files.example.test/in'],
            ['url' => 'https://hooks.example.test/in', 'headers' => ['X-Bad' => "a\r\nInjected: b"]],
            ['url' => 'https://hooks.example.test/in', 'signingSecret' => 'whsec_not base64!'],
        ] as $secrets) {
            $request = $sender->request($this->target($secrets), $this->delivery('{}'), 1);

            self::assertTrue($request->isFailure());
            self::assertStringNotContainsString('example.test', $request->getMessage());
            self::assertStringContainsString('Alerts', $request->getMessage());
        }
    }

    public function testItsTimeLimitIsTheWebhookTimeout(): void
    {
        self::assertSame(SettingsRegistry::NOTIFICATIONS_WEBHOOK_TIMEOUT_SECONDS, (new WebhookTargetSender())->timeLimitSeconds($this->target([])));
    }

    /** @param array<string, mixed> $secrets */
    private function target(array $secrets): NotificationTarget
    {
        return new NotificationTarget(7, 'Alerts', 'webhook', true, [], $secrets, [], null, null, '2026-11-03 00:00:00', '2026-11-03 00:00:00');
    }

    private function delivery(string $body, string $messageId = self::MESSAGE_ID): NotificationDelivery
    {
        return new NotificationDelivery(42, 'event', 'test', 7, $body, NotificationDeliveryState::Claimed, 0, null, null, null, null, '2026-11-03 00:00:00', null, messageId: $messageId);
    }
}
