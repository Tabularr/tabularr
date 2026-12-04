<?php

declare(strict_types=1);

namespace App\Library\Rename;

/**
 * One literal run or one `{token}` from a parsed filename template.
 *
 * `kind` is `literal`, `escape`, `naming`, `edition` or `field`.
 */
final readonly class FilenameTemplatePart
{
    public function __construct(
        public string $kind,
        public string $raw,
        public string $name = '',
        public string $prefix = '',
        public string $suffix = '',
        public string $separator = '',
        public string $formatter = '',
        public string $wrap = '',
        public string $group = '',
        public string $field = '',
    ) {}

    public function simplifiedName(): string
    {
        return FilenameTemplateTokenTable::simplify($this->name);
    }
}
