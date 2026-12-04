<?php

declare(strict_types=1);

namespace App\Connections\Registry\Detection;

/**
 * A detector whose find on one port says where to look next, such as a second server of the
 * same family on the port beside it.
 *
 * {@see ConnectionDetection} sends every follow-up of the first round's finds at once, as a
 * second round, and hands each answer back to the detector that asked.
 */
interface ConnectionFollowUpDetector extends ConnectionDetector
{
    /**
     * The probes a found service leads to, none when it leads nowhere.
     *
     * @return list<DetectionProbe>
     */
    public function followUps(DetectedService $found): array;
}
