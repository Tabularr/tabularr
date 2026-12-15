<?php

declare(strict_types=1);

namespace App\Tasks\User\Rename;

use App\Core\Logging\LogCategory;
use App\Core\Logging\LoggerInterface;
use App\Core\Utils\Cast;
use App\Core\Utils\StringUtils;
use App\Tasks\Execution\TaskRunOptions;

/**
 * The options that say which characters of a name a run replaces and with what, and the cleaning
 * they give, through {@see StringUtils::stripSpecialCharacters()}.
 *
 * Replace Special Characters in Filenames declares them for file names, and the tasks that rename
 * title folders declare them under their Replace Special Characters option, so one character is
 * treated the same in both. The options are read when the cleaning is built, once for each name
 * or run, because a task object outlives a run.
 */
final readonly class SpecialCharacterOptions
{
    public const string REPLACEMENT = 'replacement_character';

    public const string ACCENTS = 'transliterate_accents';

    public const string EXTRA = 'extra_characters';

    /** An accented letter is a letter, not a special character, so a run keeps it unless a person turns this on. */
    public const bool DEFAULT_ACCENTS = false;

    /** @var list<string> */
    public const array DEFAULT_EXTRA = [];

    public const string REPLACEMENT_LABEL = 'Replacement Character';

    public const string ACCENTS_LABEL = 'Replace Accented Letters';

    public const string EXTRA_LABEL = 'Extra Characters to Replace';

    public const string ACCENTS_DESCRIPTION = 'Accented letters become plain ones too, so é becomes e and ñ becomes n. When this is off, accented letters stay in the name.';

    /** Characters a name may not hold on Windows, or that would move the file on any system. */
    private const string FORBIDDEN_IN_NAME = '/\\:*?"<>|';

    public function __construct(
        private TaskRunOptions $taskRunOptions,
        private StringUtils $stringUtils,
        private LoggerInterface $logger,
    ) {}

    /**
     * The run's cleaning of a name, which fills `$replaced` with the characters it replaced.
     *
     * @return \Closure(string, ?string=): string
     */
    public function cleaner(): \Closure
    {
        $replacement = $this->replacementCharacter();
        $transliterate = Cast::toBool($this->taskRunOptions->get(self::ACCENTS, self::DEFAULT_ACCENTS), self::DEFAULT_ACCENTS);
        $extra = $this->extraCharacters();

        return function (string $text, ?string &$replaced = null) use ($replacement, $transliterate, $extra): string {
            return $this->stringUtils->stripSpecialCharacters($text, $replaced, $replacement, $transliterate, $extra);
        };
    }

    /** The run's replacement, or the default when it holds a character a name cannot. */
    private function replacementCharacter(): string
    {
        $replacement = Cast::toString(
            $this->taskRunOptions->get(self::REPLACEMENT, StringUtils::DEFAULT_REPLACEMENT_CHARACTER),
            StringUtils::DEFAULT_REPLACEMENT_CHARACTER,
        );
        if (strpbrk($replacement, self::FORBIDDEN_IN_NAME) !== false) {
            $this->logger->warning('Replacement character "' . $replacement . '" cannot appear in a file name or a folder name, so "'
                . StringUtils::DEFAULT_REPLACEMENT_CHARACTER . '" is used.', LogCategory::forClass(self::class));
            return StringUtils::DEFAULT_REPLACEMENT_CHARACTER;
        }
        return $replacement;
    }

    /**
     * The extra characters, one character per entry, with path separators dropped because a name
     * holds none.
     *
     * @return list<string>
     */
    private function extraCharacters(): array
    {
        $characters = [];
        foreach ($this->taskRunOptions->getList(self::EXTRA, self::DEFAULT_EXTRA, false) as $entry) {
            foreach (mb_str_split($entry) as $character) {
                if ($character !== '/' && $character !== '\\' && !in_array($character, $characters, true)) {
                    $characters[] = $character;
                }
            }
        }
        return $characters;
    }
}
