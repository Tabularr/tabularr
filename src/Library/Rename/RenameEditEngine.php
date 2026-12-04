<?php

declare(strict_types=1);

namespace App\Library\Rename;

use App\Core\Utils\InvalidUtf8;

/**
 * Replays a {@see RenameEditList} on a final filename.
 *
 * The edits change the editable part, which is the name without its final extension and,
 * when subtitle tags are kept, without the recognized tags before it. An edit whose splice
 * does not fit the part is skipped and never clamped, because a clamped delete leaves half
 * a word behind. A case edit replaces its range with the same text in upper, lower or
 * title case, and title case follows {@see RenameRuleEngine::titleCase()}.
 * `web/assets/js/app/rename-edits.js` mirrors it, and
 * `tests/Fixtures/rename-edit-vectors.json` holds the vectors both suites run.
 */
final readonly class RenameEditEngine
{
    public function __construct(
        private SubtitleRenamePolicy $subtitleRenamePolicy,
        private RenameRuleEngine $ruleEngine,
    ) {}

    /**
     * The edited name, the 1-based numbers of the edits that did not fit, and whether the
     * editable part ended up empty. A byte that is not UTF-8 counts as one character and keeps
     * its value.
     *
     * @return array{name: string, skipped: list<int>, empty: bool}
     */
    public function apply(string $name, RenameEditList $list, bool $preserveSubtitleTags): array
    {
        if ($list->isEmpty()) {
            return ['name' => $name, 'skipped' => [], 'empty' => false];
        }

        [$editable, $tail] = $this->split(InvalidUtf8::hold($name), $list->includeExtension, $preserveSubtitleTags);
        $skipped = [];
        foreach ($list->edits as $index => $edit) {
            $next = $this->splice($editable, $edit);
            if ($next === null) {
                $skipped[] = $index + 1;
                continue;
            }
            $editable = $next;
        }

        $edited = $editable . $tail;

        return ['name' => InvalidUtf8::isIn($name) ? InvalidUtf8::release($edited) : $edited, 'skipped' => $skipped, 'empty' => $editable === ''];
    }

    /** The text with one edit applied, or null when its splice does not fit the text. */
    public function splice(string $text, RenameEdit $edit): ?string
    {
        $length = mb_strlen($text, 'UTF-8');
        $start = $edit->anchor === RenameEdit::ANCHOR_START ? $edit->offset : $length - $edit->offset - $edit->remove;
        $end = $start + $edit->remove;
        if ($start < 0 || $end > $length) {
            return null;
        }
        $insert = $edit->case === null
            ? $edit->insert
            : $this->recase(mb_substr($text, $start, $edit->remove, 'UTF-8'), $edit->case);

        return mb_substr($text, 0, $start, 'UTF-8') . $insert . mb_substr($text, $end, null, 'UTF-8');
    }

    /** The range of a case edit in its new case, where title case reads the range as a whole name. */
    private function recase(string $range, string $case): string
    {
        return match ($case) {
            RenameEdit::CASE_UPPER => mb_strtoupper($range, 'UTF-8'),
            RenameEdit::CASE_LOWER => mb_strtolower($range, 'UTF-8'),
            default => $this->ruleEngine->titleCase($range),
        };
    }

    /**
     * The editable part and the tail the edits leave alone.
     *
     * @return array{0: string, 1: string}
     */
    private function split(string $name, bool $includeExtension, bool $preserveSubtitleTags): array
    {
        $dot = strrpos($name, '.');
        if ($includeExtension || $dot === false || $dot === 0) {
            return [$name, ''];
        }
        $tags = $preserveSubtitleTags ? $this->subtitleRenamePolicy->tags($name) : '';
        $editable = substr($name, 0, $dot - strlen($tags));

        return [$editable, substr($name, strlen($editable))];
    }
}
