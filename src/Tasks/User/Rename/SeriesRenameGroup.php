<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Utils\Cast;

/**
 * What Rename Files to Episode Order says of one series, kept as a group of the job for the line the
 * task monitor draws above the series' files.
 */
final readonly class SeriesRenameGroup
{
    /** What the key of a series' group starts with, before the series' folder. */
    public const string KEY_PREFIX = 'series:';

    /** The group that says what a media server is told, one for each run. */
    public const string SERVER_KEY = 'renumbered-in-server';

    /**
     * @param string $result The task monitor's word for the line: changed, unchanged, or skipped.
     * @param int $compareTitleId The series whose side by side list shows why, or 0.
     */
    public function __construct(
        public string $titlePath,
        public string $title,
        public string $summary,
        public string $result,
        public string $detail = '',
        public int $compareTitleId = 0,
        public string $compareService = '',
    ) {}

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return ['summary' => $this->summary, 'result' => $this->result, 'detail' => $this->detail, 'compare' => $this->compareTitleId, 'service' => $this->compareService];
    }

    /** @param array<string, mixed> $values */
    public static function fromGroup(string $groupKey, string $label, array $values): self
    {
        return new self(
            substr($groupKey, strlen(self::KEY_PREFIX)),
            $label,
            Cast::toString($values['summary'] ?? ''),
            Cast::toString($values['result'] ?? ''),
            Cast::toString($values['detail'] ?? ''),
            Cast::toInt($values['compare'] ?? 0),
            Cast::toString($values['service'] ?? ''),
        );
    }
}
