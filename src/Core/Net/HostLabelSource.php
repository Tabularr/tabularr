<?php

declare(strict_types=1);

namespace App\Core\Net;

/**
 * Answers which public hosts belong to the configured connections and what each is called.
 *
 * The connections layer implements it, so {@see AddressRedactor} can name a connection in a
 * log line without the core layer reading connections itself. It never throws and never logs,
 * because the logger calls it for every line.
 */
interface HostLabelSource
{
    public function hostLabels(): HostLabels;
}
