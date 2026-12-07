<?php

declare(strict_types=1);

namespace App\Web\Http;

/** Why a request's body is not read. Each case answers `413`. */
enum RequestBodyRefusal
{
    /** Past {@see \App\Config\SettingsRegistry::REQUEST_BODY_MAX_BYTES}, for any caller. */
    case TooLarge;

    /** Past {@see \App\Config\SettingsRegistry::REQUEST_BODY_SIGNED_OUT_MAX_BYTES}, for a caller that proved nothing. */
    case TooLargeSignedOut;

    /** Its decoded form needs more memory than the request has left. */
    case TooHeavy;

    /** One of its objects, or the form it is, has more members than {@see \App\Config\SettingsRegistry::REQUEST_BODY_MAX_OBJECT_MEMBERS}. */
    case TooManyMembers;

    /** A form PHP parsed that holds as many values as `max_input_vars` allows, so PHP may have left some out. */
    case TooManyFields;
}
