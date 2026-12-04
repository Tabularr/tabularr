<?php

declare(strict_types=1);

namespace PresetSite\Reports;

/**
 * What became of a report someone sent.
 */
enum ReportEnd
{
    case Taken;

    /** The same person's earlier report of the preset is not closed. */
    case Again;

    /** The preset is not public any more. */
    case Gone;
}
