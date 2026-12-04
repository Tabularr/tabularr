<?php

declare(strict_types=1);

namespace App\Core\Process;

/**
 * The three things a desktop can be asked to do with one file.
 *
 * They are the three the desktop shell offers, spelled the same way. `desktop-shell.js`
 * names them `desktop-open`, `desktop-open-with` and `desktop-reveal` in the row context
 * menu, and `desktop/src/commands.rs` implements them as `open_path`, `open_with` and
 * `reveal_in_file_manager` for TabularrShell.exe. This enum is the server's copy, for the
 * case the shell cannot cover: a plain browser tab open on the machine the app runs on, which
 * {@see \App\Web\Security\LoopbackRelay::isOnThisComputer()} identifies.
 *
 * The values cross the wire from the page's `data-action` attributes, so they are the menu's
 * spelling rather than a new vocabulary. A rename on either side produces no error, because
 * the endpoint would refuse an action nobody sends, so `DesktopOpenVocabularyTest` counts
 * them on both sides.
 */
enum DesktopOpenAction: string
{
    /** Hand the file to whatever this desktop opens it with, which is the user's own player. */
    case Open = 'open';

    /** Show the desktop's "Open with" chooser. The user picks the program, and the app never does. */
    case OpenWith = 'open-with';

    /** Show the file in the file manager, with the file itself selected. */
    case Reveal = 'reveal';
}
