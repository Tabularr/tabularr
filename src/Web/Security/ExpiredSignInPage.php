<?php

declare(strict_types=1);

namespace App\Web\Security;

use App\Web\Http\Request;
use App\Web\Http\Response;

/**
 * The sign-in page drawn again for a sign-in form whose token is no longer valid.
 *
 * {@see CsrfGuard} refuses such a post and logs it as it logs every refusal, and then answers
 * with this page rather than a bare 403, because the person only has to sign in again. A form
 * left open past the end of the browser session sends one, and so does a form whose cookie
 * another install on the same host replaced, since cookies are kept per host and not per port.
 * {@see \App\Web\Controllers\AuthController} draws it, so the page is the one `GET /login` draws.
 */
interface ExpiredSignInPage
{
    /** The sign-in page with a fresh form and a sentence that says the page had expired. Nobody is signed in. */
    public function render(Request $request): Response;
}
