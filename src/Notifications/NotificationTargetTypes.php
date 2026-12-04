<?php

declare(strict_types=1);

namespace App\Notifications;

/**
 * The target types this install sends to, built from the modules when the container builds it.
 *
 * A malformed kind, a kind two modules declare, or a descriptor whose sender its module does
 * not list or that implements no {@see NotificationTargetSender} throws, because each is a
 * defect in a module that no caller can recover from.
 */
final class NotificationTargetTypes
{
    /** Lowercase ASCII, as a connection type is, because the kind is stored and compared as is. */
    private const string KIND_PATTERN = '/^[a-z][a-z0-9]*$/';

    /** @var array<string, NotificationTargetDescriptor> kind => descriptor, in module order */
    private readonly array $byKind;

    /** @var array<string, NotificationTargetSender> kind => the service that sends for it */
    private readonly array $senders;

    /**
     * @param list<class-string<NotificationTargetModule>> $modules
     * @param array<class-string, object> $services every service the modules list, by class
     */
    public function __construct(array $modules, array $services)
    {
        $byKind = [];
        $senders = [];
        foreach ($modules as $module) {
            if (!is_subclass_of($module, NotificationTargetModule::class)) {
                throw new \LogicException($module . ' does not implement ' . NotificationTargetModule::class . '.');
            }
            $listed = $module::services();
            foreach ($module::descriptors() as $descriptor) {
                $kind = $descriptor->kind;
                if (preg_match(self::KIND_PATTERN, $kind) !== 1) {
                    throw new \LogicException($module . ' declares the target type "' . $kind . '", which is not lowercase letters and digits.');
                }
                if (isset($byKind[$kind])) {
                    throw new \LogicException('The target type "' . $kind . '" is declared twice, the second time by ' . $module . '.');
                }
                $sender = $services[$descriptor->sender] ?? null;
                if (!in_array($descriptor->sender, $listed, true) || !$sender instanceof NotificationTargetSender) {
                    throw new \LogicException($module . ' names ' . $descriptor->sender . ' to send "' . $kind . '", which its services() does not list or which sends nothing.');
                }
                $byKind[$kind] = $descriptor;
                $senders[$kind] = $sender;
            }
        }
        $this->byKind = $byKind;
        $this->senders = $senders;
    }

    /**
     * Every descriptor, in the order the page lists the types.
     *
     * @return list<NotificationTargetDescriptor>
     */
    public function all(): array
    {
        return array_values($this->byKind);
    }

    /** The descriptor of a kind, or null for a kind no module declares. */
    public function find(string $kind): ?NotificationTargetDescriptor
    {
        return $this->byKind[$kind] ?? null;
    }

    /** The service that sends a kind's deliveries, or null for a kind no module declares. */
    public function sender(string $kind): ?NotificationTargetSender
    {
        return $this->senders[$kind] ?? null;
    }
}
