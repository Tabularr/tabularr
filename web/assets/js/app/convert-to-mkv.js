// @ts-check
/**
 * The question Edit Tracks and Edit Subtitles ask before a video is converted to MKV, because its
 * own container cannot hold what the person chose to do. Both dialogs ask it here, so the same
 * conversion is worded the same in both.
 */
import {confirmAsk} from "app/confirm";
import {countText, formatCount} from "app/count-formatter";
import {joinedList} from "app/list-words";

/** The name of the option in the Edit Tracks dialog and in the task, as TrackEditConversion::LABEL. */
export const CONVERT_LABEL = "Convert Unsupported Videos to MKV";

/** A format as a person knows it, such as "AVI" and "WebM". @param {string} container */
function formatName(container) {
    return container.toLowerCase() === "webm" ? "WebM" : container.toUpperCase();
}

/**
 * The videos counted by format, as "1 AVI and 2 MOV", in the order the formats first appear.
 *
 * @param {string[]} containers the extension of each video
 * @returns {string}
 */
export function formatCounts(containers) {
    /** @type {Map<string, number>} */
    const counts = new Map();
    containers.forEach((container) => {
        const format = formatName(container);
        counts.set(format, (counts.get(format) || 0) + 1);
    });
    return joinedList([...counts].map(([format, count]) => `${formatCount(count)} ${format}`));
}

/**
 * Asks before videos are converted to MKV.
 *
 * @param {{
 *   containers: string[],
 *   cannot: [string, string],
 *   staged: boolean,
 *   others?: string,
 * }} question `cannot` says what one video and several videos cannot do, as "cannot hold these
 *     edits". `staged` is whether the new file waits in Staged Files. `others` labels the button
 *     that leaves these videos out, and no such button shows without it.
 * @returns {Promise<"convert"|"others"|"back">}
 */
export async function askToConvert({containers, cannot, staged, others = ""}) {
    const one = containers.length === 1;
    const what = one
        ? `This video is in the ${formatName(containers[0])} format, which ${cannot[0]}.`
        : `${countText(containers.length, "video is", "videos are")} in a format that ${cannot[1]}: ${formatCounts(containers)}.`;
    const original = staged
        ? (one ? "The original file stays in its place until you accept the new file in Staged Files, and then it goes to the trash."
            : "The original files stay in their place until you accept the new files in Staged Files, and then they go to the trash.")
        : (one ? "The original file goes to the trash." : "The original files go to the trash.");
    const answer = await confirmAsk({
        title: one ? "Convert Video to MKV?" : "Convert Videos to MKV?",
        message: `${what} Tabularr converts ${one ? "it" : "them"} to MKV without encoding the video or the audio again.`,
        detail: original,
        variant: "primary",
        okLabel: "Convert to MKV",
        cancelLabel: "Go Back",
        ...(others === "" ? {} : {altOk: {label: others}}),
    });
    return answer.choice === "ok" ? "convert" : answer.choice === "alt" ? "others" : "back";
}
