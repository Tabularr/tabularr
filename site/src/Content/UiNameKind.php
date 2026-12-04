<?php

declare(strict_types=1);

namespace Site\Content;

/**
 * What a `*UI Name*` names in the app, which decides how a page draws it.
 *
 * Every name draws in semibold. A button takes a thin outline, and a menu item stays on one
 * line.
 */
enum UiNameKind: string
{
    case Button = 'button';
    case MenuItem = 'menu-item';
    case Plain = 'plain';
}
