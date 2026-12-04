<?php

declare(strict_types=1);

namespace Tests\Unit\Notifications\Webhook;

use App\Notifications\Webhook\WebhookSignature;
use PHPUnit\Framework\TestCase;

/**
 * The signature matches the Standard Webhooks test vector, so any receiver library that
 * verifies the standard verifies these requests.
 */
final class WebhookSignatureTest extends TestCase
{
    public function testItSignsTheStandardWebhooksTestVector(): void
    {
        self::assertSame(
            'v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=',
            WebhookSignature::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'),
        );
    }

    public function testAChangedByteChangesTheSignature(): void
    {
        $secret = 'whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw';
        $signed = WebhookSignature::sign($secret, 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}');

        self::assertNotSame($signed, WebhookSignature::sign($secret, 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265331, '{"test": 2432232314}'));
        self::assertNotSame($signed, WebhookSignature::sign($secret, 'msg_p5jXN8AQM9LWM0D4loKWxJel', 1614265330, '{"test": 2432232314}'));
        self::assertNotSame($signed, WebhookSignature::sign($secret, 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232315}'));
    }

    public function testAMintedSecretIsTwentyFourBytesBehindThePrefix(): void
    {
        $secret = WebhookSignature::mintSecret();

        self::assertStringStartsWith('whsec_', $secret);
        self::assertSame(24, strlen((string) base64_decode(substr($secret, 6), true)));
        self::assertNotSame($secret, WebhookSignature::mintSecret());
    }

    public function testASecretThatIsNotBase64SignsNothing(): void
    {
        self::assertNull(WebhookSignature::sign('whsec_not base64!', '1', 1, '{}'));
    }
}
