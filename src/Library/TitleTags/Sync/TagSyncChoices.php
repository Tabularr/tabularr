<?php

declare(strict_types=1);

namespace App\Library\TitleTags\Sync;

use App\Config\SettingsRegistry;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\CountFormatter;
use App\Core\Utils\InvalidUtf8;
use App\Core\Utils\UnicodeLower;

/**
 * The choices the user staged in one sync preview, keyed by remote key without case.
 *
 * The preview plans with them and the confirm applies the same plan, so nothing is written
 * until the user confirms. A form posts them as `choices[<formKey>][key|label|link|import]`.
 */
final readonly class TagSyncChoices
{
    /** @param array<string, TagSyncChoice> $byKey lowercased remote key to its choice */
    private function __construct(private array $byKey) {}

    public static function none(): self
    {
        return new self([]);
    }

    /**
     * Parses the posted choices. A choice with nothing chosen is dropped, and a label that
     * cannot be a tag label or a choice naming both a label and a tag is refused.
     *
     * @return Result<self>
     */
    public static function fromArray(mixed $input): Result
    {
        if ($input === null || $input === '' || $input === []) {
            return Result::successWithObject(self::none());
        }
        if (!is_array($input)) {
            return self::refuse('The preview choices must be a list.');
        }
        $byKey = [];
        foreach ($input as $row) {
            if (!is_array($row)) {
                return self::refuse('Each preview choice needs a connection tag.');
            }
            $key = is_scalar($row['key'] ?? null) ? trim((string) $row['key']) : '';
            if ($key === '') {
                return self::refuse('Each preview choice needs a connection tag.');
            }
            $label = is_string($row['label'] ?? null) ? trim($row['label']) : '';
            $link = $row['link'] ?? null;
            $tagId = is_int($link) || (is_string($link) && ctype_digit($link)) ? (int) $link : null;
            $import = filter_var($row['import'] ?? false, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) === true;
            if ($label !== '' && $tagId !== null) {
                return self::refuse(sprintf('Rename or link "%s", not both.', $key));
            }
            if (InvalidUtf8::isIn($label)) {
                return self::refuse('A tag name must be valid UTF-8 text.');
            }
            if ($label !== '' && preg_match('/[\x00-\x1F\x7F]/', $label) === 1) {
                return self::refuse('A tag name cannot contain control characters.');
            }
            if (mb_strlen($label) > SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH) {
                return self::refuse(sprintf('A tag name is %s characters or fewer.', CountFormatter::format(SettingsRegistry::TITLE_TAG_LABEL_MAX_LENGTH)));
            }
            if ($tagId !== null && $tagId <= 0) {
                $tagId = null;
            }
            if ($label === '' && $tagId === null && !$import) {
                continue;
            }
            $byKey[UnicodeLower::lower($key)] = new TagSyncChoice($key, $label === '' ? null : $label, $tagId, $import);
        }

        return Result::successWithObject(new self($byKey));
    }

    /** The field name a form gives this remote key's choice, safe for any key. */
    public static function formKey(string $remoteKey): string
    {
        return substr(hash('sha256', UnicodeLower::lower($remoteKey)), 0, 12);
    }

    public function for(string $remoteKey): ?TagSyncChoice
    {
        return $this->byKey[UnicodeLower::lower($remoteKey)] ?? null;
    }

    /** A copy without this remote key's choice. */
    public function without(string $remoteKey): self
    {
        $byKey = $this->byKey;
        unset($byKey[UnicodeLower::lower($remoteKey)]);

        return new self($byKey);
    }

    /** @return list<TagSyncChoice> */
    public function all(): array
    {
        return array_values($this->byKey);
    }

    public function isEmpty(): bool
    {
        return $this->byKey === [];
    }

    /** @return Result<never> */
    private static function refuse(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
