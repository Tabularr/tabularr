<?php

declare(strict_types=1);

namespace App\Library\Libraries\Location;

/**
 * One change a {@see MediaLocationMove} makes outside the index: a moved setting, a connection
 * or API token path mapping, or a display mount. `subject` names what changes, `remote` is a
 * mapping's service side, and `from` and `to` are the local values before and after.
 */
final readonly class MediaLocationSettingChange
{
    public function __construct(
        public MediaLocationSettingChangeKind $kind,
        public string $subject,
        public string $remote = '',
        public string $from = '',
        public string $to = '',
    ) {}

    /** The change as one sentence, for the Review step and the move's log. */
    public function sentence(): string
    {
        return match ($this->kind) {
            MediaLocationSettingChangeKind::SettingMoved => sprintf('The setting %s moves to %s.', $this->subject, $this->to),
            MediaLocationSettingChangeKind::MappingAdded => sprintf('%s gains a path mapping from %s to %s.', $this->subject, $this->remote, $this->to),
            MediaLocationSettingChangeKind::MappingMoved => sprintf('%s maps %s to %s instead of %s.', $this->subject, $this->remote, $this->to, $this->from),
            MediaLocationSettingChangeKind::MappingDropped => sprintf('%s drops its path mapping from %s, which now translates nothing.', $this->subject, $this->remote),
            MediaLocationSettingChangeKind::MountMoved => sprintf('The display mount %s now shows %s.', $this->subject, $this->to),
            MediaLocationSettingChangeKind::MountRemoved => sprintf('The display mount %s is removed, because stored paths already read %s.', $this->subject, $this->to),
        };
    }
}
