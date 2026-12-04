<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Http\RequestJson;
use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\Json;

/**
 * The ordered direct edits of one bulk rename, replayed on current names in Edit mode.
 *
 * The posted shape is `{"items": [edit, ...], "include_extension": bool}`. An edit works on
 * the result of the edits before it, so the order is the order the user made them.
 * `include_extension` makes the whole name editable, extension and subtitle tags included.
 */
final readonly class RenameEditList
{
    /** The most edits one list carries. */
    public const int MAX_EDITS = 200;

    /** @param list<RenameEdit> $edits */
    private function __construct(
        public array $edits,
        public bool  $includeExtension,
    ) {}

    public static function empty(): self
    {
        return new self([], false);
    }

    /**
     * Builds the list from the dialog's `edits` field, where an empty field is no edits.
     *
     * @return Result<RenameEditList>
     */
    public static function fromJson(string $json): Result
    {
        if (trim($json) === '') {
            return Result::successWithObject(self::empty(), 'No edits.', LogLevel::Debug)->withCategory(LogCategory::forClass(self::class));
        }
        // RenameEdit refuses an insert with a NUL byte, with the sentence rename-edits.js gives
        // too, so the byte is kept for that refusal rather than left out, which would read the
        // insert as empty.
        $raw = RequestJson::decodeValue($json, $jsonError, true, 8, keepNulBytes: true);
        if (!is_array($raw)) {
            return Result::invalidArgumentFailure('The edits could not be read.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if (self::itemsAreAnObject($json)) {
            return Result::invalidArgumentFailure('The edits must be a list.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        return self::fromArray($raw);
    }

    /**
     * Whether `items` is a JSON object, which `rename-edits.js` refuses as no list.
     *
     * A decode to arrays reads `{"0": edit}` as the list `[edit]`, so this decode keeps objects.
     */
    private static function itemsAreAnObject(string $json): bool
    {
        $shape = RequestJson::decodeValue($json, $jsonError, false, 8, keepNulBytes: true);

        return $shape instanceof \stdClass && ($shape->items ?? null) instanceof \stdClass;
    }

    /**
     * Builds the list from a decoded plan or request value.
     *
     * @param array<array-key, mixed> $raw
     * @return Result<RenameEditList>
     */
    public static function fromArray(array $raw): Result
    {
        $items = $raw['items'] ?? [];
        if (!is_array($items) || !array_is_list($items)) {
            return Result::invalidArgumentFailure('The edits must be a list.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        if (count($items) > self::MAX_EDITS) {
            return Result::invalidArgumentFailure('A rename holds at most ' . self::MAX_EDITS . ' edits.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }
        $includeExtension = $raw['include_extension'] ?? false;
        if (!is_bool($includeExtension)) {
            return Result::invalidArgumentFailure('The edits must say whether they include the extension.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
        }

        $edits = [];
        foreach ($items as $index => $item) {
            if (!is_array($item)) {
                return Result::invalidArgumentFailure('Edit ' . ($index + 1) . ' must be an object.', LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $edit = RenameEdit::fromArray($item, $index + 1);
            if ($edit->isFailure()) {
                return Result::invalidArgumentFailure($edit->getMessage(), LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
            }
            $edits[] = $edit->getValue();
        }

        return Result::successWithObject(new self($edits, $includeExtension), 'Edits validated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    public function isEmpty(): bool
    {
        return $this->edits === [];
    }

    /** @return array{items: list<array{anchor: string, offset: int, remove: int, insert: string, case?: string}>, include_extension: bool} */
    public function toArray(): array
    {
        return [
            'items'             => array_map(static fn(RenameEdit $edit): array => $edit->toArray(), $this->edits),
            'include_extension' => $this->includeExtension,
        ];
    }
}
