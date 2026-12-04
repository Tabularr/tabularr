<?php

declare(strict_types=1);

namespace App\Library\Extensions\OpeningRules;

/**
 * What a rule's choice tells a client to do with a file.
 *
 * `Preview` and `SubtitleManager` are the app's own views, which every browser and the
 * desktop shell can show alike. `DefaultApp`, `Ask` and `UserApp` can only be carried out by
 * the desktop shell, because they reach the OS or a program the server never sees; a rule
 * that chooses one of them also names a view as {@see OpeningChoice::$browserFallback} for
 * every host that is not the shell.
 */
enum OpeningChoiceKind: string
{
    case Preview = 'preview';
    case SubtitleManager = 'subtitle_manager';
    case DefaultApp = 'default_app';
    case Ask = 'ask';
    case UserApp = 'user_app';

    /** Whether this choice is one of the app's own views, shown the same way everywhere. */
    public function isView(): bool
    {
        return $this === self::Preview || $this === self::SubtitleManager;
    }

    /** Whether only the desktop shell can carry this choice out. */
    public function isDesktopOnly(): bool
    {
        return !$this->isView();
    }
}
