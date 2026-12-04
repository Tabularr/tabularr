<?php

declare(strict_types=1);

namespace App\Web\Setup;

use App\Config\Registry\LibraryRegistry;
use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * Sends the home page of a new install to Setup's Welcome, so the first person who opens Tabularr
 * sets up its sign-in there.
 *
 * A new install is one with no library and no saved Setup step. Start Setup on Welcome saves a
 * step, so a person who began Setup and left it is not sent back, and the Media Table at `/media`,
 * where Exit Setup goes, always opens. The claim code, when it is turned on, sends the person who
 * enters it to the same page, as {@see \App\Web\Controllers\ClaimController} does.
 */
final readonly class NewInstallLanding
{
    public function __construct(
        private LibraryRegistry $libraryRegistry,
        private SetupSavedSteps $savedSteps,
    ) {}

    /** The redirect to Setup's Welcome for a page visit of a new install, or null. */
    public function redirect(Request $request): ?Response
    {
        if ($request->isHtmx() || $request->wantsJson()
            || $this->libraryRegistry->getLibraries() !== [] || $this->savedSteps->all() !== []) {
            return null;
        }

        return Response::redirect(SetupStep::Welcome->url(firstRun: true), 302);
    }
}
