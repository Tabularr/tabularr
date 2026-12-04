<?php

declare(strict_types=1);

namespace App\Core\Health;

/**
 * A button on a health issue that changes something, after a confirmation.
 *
 * Settings → Status posts `$fields` to `$url` and swaps the health section it answers with.
 */
final readonly class HealthAction
{
    /**
     * @param array<string, string> $fields
     * @param string $confirm The question the confirmation asks, and `$detail` what the answer does.
     * @param string $keepLabel The button that changes nothing.
     * @param string $workingLabel What the button says while its request runs, its label when empty.
     * @param string $workingNote What the issue's row says while the request runs, such as whom it asks
     *                             and how long that takes, nothing when empty.
     * @param bool   $running      Whether a request another page sent still runs as the page is drawn,
     *                             which keeps the button disabled and shows the working label and note.
     */
    public function __construct(
        public string $url,
        public string $label,
        public array  $fields,
        public string $confirm,
        public string $detail,
        public string $keepLabel,
        public string $workingLabel = '',
        public string $workingNote = '',
        public bool   $running = false,
    ) {}
}
