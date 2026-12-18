<?php

declare(strict_types=1);

namespace App\Tools\Provisioning;

/**
 * Why a download of a tool or a model failed, where the person acts on it here rather than by
 * pressing Install again, which a failure reason carries so the sentence of each download says so.
 */
enum DownloadFailure
{
    /**
     * The certificate of the download server did not pass its check, which a list of certificate
     * authorities that is missing or old on this computer causes, so a second try fails the same way.
     */
    case CertificateNotChecked;
}
