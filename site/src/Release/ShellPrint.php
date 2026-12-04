<?php

declare(strict_types=1);

namespace Site\Release;

use Site\View\SiteUrls;

/**
 * A print of the page around a page, which is the same on tabularr.com and presets.tabularr.com.
 *
 * It covers the header and the footer with each link's address written whole and the mark of the
 * current page taken out. `prepare-release.php verify --hosts` compares it on the two live hosts,
 * since either can be uploaded alone.
 */
final class ShellPrint
{
    /**
     * The print of a page, or null when it holds no header and footer.
     *
     * @param string $here The host the page is on, as the page links to the other.
     */
    public static function of(string $html, string $here = ''): ?string
    {
        if (preg_match('~<header class="site">.*?</header>~s', $html, $header) !== 1 || preg_match('~<footer>.*?</footer>~s', $html, $footer) !== 1) {
            return null;
        }
        // A page that links to the other host by its whole address is on this one.
        $here  = $here !== '' ? $here : (str_contains($header[0], 'href="' . SiteUrls::MAIN . '/') ? SiteUrls::PRESETS : SiteUrls::MAIN);
        $shell = str_replace(' aria-current="page"', '', $header[0] . $footer[0]);
        $shell = (string) preg_replace('~href="(?=/)~', 'href="' . $here, $shell);

        return hash('sha256', $shell);
    }
}
