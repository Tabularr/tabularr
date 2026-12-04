<?php

declare(strict_types=1);

namespace App\Web\Services\Notifications;

/**
 * A target as the Notifications dialog saves it, read and checked by
 * {@see NotificationTargetForm}. `$secrets` holds the stored secrets the posted fields left in
 * place, merged with the ones they replaced. `$scriptName` is the file a Script target runs,
 * and null for every other kind.
 */
final readonly class NotificationTargetDraft
{
    /**
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $secrets
     * @param list<array{remote: string, local: string}> $pathMappings
     * @param array<string, array<string, mixed>> $subscriptions event kind => its conditions
     */
    public function __construct(
        public string $name,
        public string $kind,
        public array $settings,
        #[\SensitiveParameter]
        public array $secrets,
        public array $pathMappings,
        public array $subscriptions,
        public ?string $scriptName = null,
    ) {}
}
