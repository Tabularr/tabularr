<?php

declare(strict_types=1);

namespace App\MediaManager\Models;

/**
 * One row of the Edit Title form, as the media manager's adapter describes it.
 *
 * The value's type follows the kind: a bool for a toggle, an option value for a choice, the
 * media manager's path for a path, and tag ids for tags. `detail` holds the folder here when
 * a path maps to a different one. A field with a disabled reason renders read only.
 */
final readonly class MediaManagerTitleField
{
    /**
     * @param bool|string|list<string> $value
     * @param list<MediaManagerTitleFieldOption> $options a choice's options, or the labels of a tags field's tags
     */
    public function __construct(
        public string                     $key,
        public string                     $label,
        public string                     $description,
        public MediaManagerTitleFieldKind $kind,
        public bool|string|array          $value,
        public array                      $options = [],
        public ?string                    $disabledReason = null,
        public ?string                    $detail = null,
    ) {}

    /** Whether a Save may change this field. */
    public function isEditable(): bool
    {
        return $this->kind->isWritable() && $this->disabledReason === null;
    }
}
