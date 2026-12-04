<?php

declare(strict_types=1);

use App\Core\Utils\PathNormalizer;
use App\Web\Presenters\PathDisplay;

/**
 * Defines the two path-rendering helpers a view may use. Every user-facing path render
 * goes through one of them, and no view formats a path itself.
 *
 * `$showPath(string $path): string` renders a media or server path, a file or folder in
 * the library. It is shown in the form the user chose to read paths in (Settings →
 * General → "Show paths as"), then separator-normalized.
 *
 * `$showHostPath(string $path): string` renders a path on the machine running the app:
 * the log and database directories, a backup file, the temp and transcode roots. These
 * are never mount-translated, because the client mount map describes where the media
 * lives and translating an app directory would print a path that exists nowhere. They
 * still need one consistent separator, which is all this applies.
 *
 * Which one to pick is a question about the path rather than about the page. A settings
 * page showing a library root uses `$showPath`, and a media page showing a trash
 * directory uses `$showHostPath`.
 *
 * `$pathDisplay` is a ViewRenderer global set per request by
 * {@see \App\Web\Services\WebRuntimeBootstrapper::beginRequest()}. Partials also render
 * outside the web runtime, in tests and standalone includes, so an absent global falls
 * back to separator normalization alone, because the display-mode half needs config and
 * the separator half does not.
 *
 * Apply these to visible text and `title=` tooltips only, never to a `data-*` attribute,
 * an input `value`, an hx payload, or anything else the app reads back. The server
 * stores, matches and operates on server-form paths, so a rewritten value reaching a
 * request would address the wrong file.
 */

/** @var PathDisplay|null $pathDisplay */
$showPath = ($pathDisplay ?? null) instanceof PathDisplay
    ? $pathDisplay->display(...)
    : PathNormalizer::forDisplay(...);

$showHostPath = PathNormalizer::forDisplay(...);
