<?php

declare(strict_types=1);

namespace PresetSite\Reports;

/**
 * What became of a report.
 */
enum ReportState: string
{
    case Open = 'open';

    /** The preset was taken down. */
    case Upheld = 'upheld';

    /** Nothing was wrong with it. */
    case Dismissed = 'dismissed';
}
