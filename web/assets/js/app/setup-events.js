/** The events the Setup's modules tell each other about. */

/**
 * Fields of a setup form were drawn again from what the settings hold. `detail.names` lists them,
 * and the event bubbles from the form.
 */
export const SETUP_FIELDS_DRAWN_EVENT = "setup-fields-drawn";

/**
 * The live connection of a Setup page opened. The event is raised on the body, and the step
 * rail, the Summary, and the First Scan step's buttons read the scan's state again on it,
 * because a scan that ended before the connection opened sent its last update to nobody.
 * `App\Web\Setup\SetupStep::SCAN_TRIGGER` names it for those parts.
 */
export const SETUP_STREAM_OPEN_EVENT = "setup-stream-open";
