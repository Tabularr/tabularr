<?php

declare(strict_types=1);

namespace App\Core\Events;

use App\Config\Config;
use App\Core\Logging\LogText;
use App\Core\Net\AddressRedactor;

/**
 * The one write API for curated events.
 *
 * Inject it wherever something user-meaningful happens and call {@see record()} with the
 * type and the sentence. It returns nothing and cannot fail visibly, because recording an
 * event never takes down the work being recorded.
 *
 * The message is written for the person reading the Events page: a full sentence naming
 * what happened, with no slugs, class names or key=value tails. See
 * docs/LOGGING.md "Events".
 *
 * {@see EventType::Warning} and {@see EventType::Error} are not emitted here. The Logger's
 * warning floor produces those.
 *
 * The class is not final, so a test can hand an emission site a spy.
 */
class EventRecorder
{
    public function __construct(
        private readonly EventBuffer $buffer,
        private readonly Config $config,
        private readonly AddressRedactor $addressRedactor,
    ) {}

    /** Records the event, with its control characters escaped and its addresses redacted the way a log line's are. */
    public function record(EventType $type, string $message, ?int $jobId = null): void
    {
        $message = $this->addressRedactor->redact(LogText::joined(LogText::lines(trim($message))));
        if ($message === '' || $type->domain() === EventDomain::Health) {
            return;
        }

        $pid = getmypid();
        $this->buffer->record(
            $type,
            $message,
            $this->config->getScriptName(),
            $pid === false ? 0 : $pid,
            $jobId,
        );
    }
}
