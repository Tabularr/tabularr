<?php

declare(strict_types=1);

namespace App\Tasks\Batch\Models;

use App\Core\Utils\NameMark;

/**
 * A tool or a model a task needs that cannot run here, as Run Task names it on the task's row and
 * a run that stops at its start names it in its closing sentence.
 *
 * `$key` tells one need from another, such as a tool's value or a model's. `$cause` says what is
 * missing, as one sentence without its period, such as "Tesseract's English model is not
 * installed", and `$step` says where a person installs it, as a whole sentence that writes each
 * name of a button or a page between asterisks and carries it in a {@see NameMark}, which the page
 * draws in semibold. The cause is not read for asterisks, because it can hold a path.
 */
final readonly class MissingNeed
{
    public string $step;

    public function __construct(
        public string $key,
        public string $cause,
        string $step,
    ) {
        $this->step = NameMark::fromStars($step);
    }

    /** The cause and the step as one text, such as the line Run Task shows on the task's row. */
    public function sentence(): string
    {
        return $this->cause . '. ' . $this->step;
    }

    /**
     * The causes of `$needs`, each step right after the causes it mends, so "Set its location"
     * follows the tool it is about and never a model. A step two causes share is said once, after
     * both, and "" stands for no need.
     *
     * @param list<self> $needs
     */
    public static function sentences(array $needs): string
    {
        $byStep = [];
        foreach ($needs as $need) {
            $byStep[$need->step][] = $need->cause . '.';
        }
        $sentences = [];
        foreach ($byStep as $step => $causes) {
            array_push($sentences, ...$causes);
            $sentences[] = (string) $step;
        }

        return implode(' ', $sentences);
    }
}
