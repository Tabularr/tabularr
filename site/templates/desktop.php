<?php

declare(strict_types=1);

use Site\View\ProductView;

/**
 * The desktop app section, which the home and download pages both show, with the id `desktop`
 * the home page's hero links to.
 *
 * Each line holds on Windows, Linux, and macOS, as docs/DESKTOP.md states for each system. The
 * tray icon is the one difference: Linux shows it only on a desktop that has a tray.
 *
 * @var ProductView $view
 */
?>
        <div class="desk" id="desktop">
            <div>
                <div class="kicker">Desktop app</div>
                <h2>A desktop app in the box</h2>
                <p>The Windows installer, the Linux packages, and the Mac app each add the Tabularr desktop app: a window onto the same server that works with your files the way your file manager does.</p>
                <ul>
                    <li>Drag files out to your file manager, and drop files in to add them</li>
                    <li>Copy and paste files to and from your file manager</li>
                    <li>Open a file in your own player, or pick the player with Open With</li>
                    <li>Show any file in your file manager</li>
                    <li>Several windows, and a notification when a task finishes</li>
                    <li>A tray icon, in the menu bar on a Mac, that opens Tabularr and starts or stops the server</li>
                </ul>
                <p class="later">On Linux the tray icon shows on KDE Plasma, and on GNOME with the AppIndicator extension. Tabularr in a browser has everything the window has except the features above that work with files on your computer.</p>
            </div>
            <div class="window">
                <div class="bar"><span class="mini" aria-hidden="true"><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i><i></i></span>Tabularr<span class="ctl" aria-hidden="true"><span>&#8212;</span><span>&#9744;</span><span>&#10005;</span></span></div>
                <div class="shotwrap"><?= $view->shots->imageHtml('hero', 'The Tabularr desktop app on Windows') ?></div>
                <div class="ghost" aria-hidden="true"><span class="count">3</span><svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round"><path d="M6 3h8l4 4v14H6z"/><path d="M14 3v4h4"/><path d="m10 11 5 3-5 3z" fill="currentColor"/></svg><div>Blue Box (2024) - S02E01.mkv<small>+ Copy to Downloads</small></div></div>
            </div>
        </div>
