<?php

declare(strict_types=1);

namespace App\Library\Extensions\OpeningRules;

use App\Core\Utils\Cast;

/**
 * One row of the Default Apps list: an extension group and what its files open with.
 *
 * `$group` is the name of an extension group from {@see \App\Library\Extensions\ExtensionGroupService::getMergedGroups()},
 * except for the one rule carrying {@see EVERYTHING_ELSE}, the always-present last rule that
 * matches whatever no earlier rule claimed.
 */
final readonly class OpeningRule
{
    /** The group name, and id, of the one rule that always matches last. */
    public const string EVERYTHING_ELSE = 'everything_else';

    public function __construct(
        public string        $id,
        public string        $group,
        public OpeningChoice $choice,
    ) {}

    public function isEverythingElse(): bool
    {
        return $this->group === self::EVERYTHING_ELSE;
    }

    /**
     * Decodes one stored row. A row with no id or group cannot be a rule at all, and null
     * tells the caller to drop it rather than inventing one, which is the one case
     * {@see OpeningChoice::fromArray()}'s "read as the default" rule cannot cover.
     *
     * @param array<mixed, mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $id = Cast::toString($data['id'] ?? '');
        $group = Cast::toString($data['group'] ?? '');
        if ($id === '' || $group === '') {
            return null;
        }

        $choiceData = $data['choice'] ?? null;

        return new self($id, $group, OpeningChoice::fromArray(is_array($choiceData) ? $choiceData : []));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'id'     => $this->id,
            'group'  => $this->group,
            'choice' => $this->choice->toArray(),
        ];
    }
}
