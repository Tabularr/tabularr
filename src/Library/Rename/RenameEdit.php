<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Logging\LogCategory;
use App\Core\Models\LogLevel;
use App\Core\Models\Result;
use App\Core\Utils\PathNormalizer;

/**
 * One direct edit from the bulk rename preview, recorded as a splice of the editable part.
 *
 * The position counts Unicode code points from the anchor. For `start` the offset is the
 * number of characters before the splice, and for `end` the number after it. A case edit
 * inserts nothing and replaces the `remove` characters with the same text in its case.
 * `web/assets/js/app/rename-edits.js` mirrors this validation, message for message.
 */
final readonly class RenameEdit
{
    public const string ANCHOR_START = 'start';
    public const string ANCHOR_END = 'end';

    public const string CASE_UPPER = 'upper';
    public const string CASE_LOWER = 'lower';
    public const string CASE_TITLE = 'title';

    /** The cases a case edit changes its range to. */
    public const array CASES = [self::CASE_UPPER, self::CASE_LOWER, self::CASE_TITLE];

    /** The longest insert, in code points. */
    public const int MAX_INSERT_LENGTH = 255;

    /** The largest position or length, the largest integer a JavaScript number holds exactly. */
    public const int MAX_COUNT = 9_007_199_254_740_991;

    private function __construct(
        public string  $anchor,
        public int     $offset,
        public int     $remove,
        public string  $insert,
        public ?string $case,
    ) {}

    /**
     * Builds one edit from posted JSON, numbered from 1 for the error messages.
     *
     * @param array<array-key, mixed> $raw
     * @return Result<RenameEdit>
     */
    public static function fromArray(array $raw, int $number): Result
    {
        $anchor = $raw['anchor'] ?? null;
        if ($anchor !== self::ANCHOR_START && $anchor !== self::ANCHOR_END) {
            return self::invalid('Edit ' . $number . ' must count from the start or the end of the name.');
        }
        $offset = $raw['offset'] ?? null;
        $remove = $raw['remove'] ?? null;
        if (!is_int($offset) || !is_int($remove) || $offset < 0 || $remove < 0
            || $offset > self::MAX_COUNT || $remove > self::MAX_COUNT) {
            return self::invalid('Edit ' . $number . ' must have a position and a length of 0 or more.');
        }
        $insert = $raw['insert'] ?? '';
        if (!is_string($insert) || !mb_check_encoding($insert, 'UTF-8')) {
            return self::invalid('Edit ' . $number . ' must insert text.');
        }
        if (mb_strlen($insert, 'UTF-8') > self::MAX_INSERT_LENGTH) {
            return self::invalid('Edit ' . $number . ' inserts more than ' . self::MAX_INSERT_LENGTH . ' characters.');
        }
        if (PathNormalizer::holdsASeparator($insert) || str_contains($insert, "\0")) {
            return self::invalid('Edit ' . $number . ' must contain a filename without a path.');
        }
        if (!array_key_exists('case', $raw)) {
            return Result::successWithObject(new self($anchor, $offset, $remove, $insert, null), 'Edit validated.', LogLevel::Debug)
                ->withCategory(LogCategory::forClass(self::class));
        }
        $case = $raw['case'];
        if (!in_array($case, self::CASES, true)) {
            return self::invalid('Edit ' . $number . ' must change the case to upper, lower, or title.');
        }
        if ($insert !== '') {
            return self::invalid('Edit ' . $number . ' must change the case without inserting text.');
        }
        if ($remove === 0) {
            return self::invalid('Edit ' . $number . ' must change the case of at least one character.');
        }

        return Result::successWithObject(new self($anchor, $offset, $remove, '', $case), 'Edit validated.', LogLevel::Debug)
            ->withCategory(LogCategory::forClass(self::class));
    }

    /** @return array{anchor: string, offset: int, remove: int, insert: string, case?: string} */
    public function toArray(): array
    {
        $edit = ['anchor' => $this->anchor, 'offset' => $this->offset, 'remove' => $this->remove, 'insert' => $this->insert];
        if ($this->case !== null) {
            $edit['case'] = $this->case;
        }
        return $edit;
    }

    /** @return Result<never> */
    private static function invalid(string $message): Result
    {
        return Result::invalidArgumentFailure($message, LogLevel::Notice)->withCategory(LogCategory::forClass(self::class));
    }
}
