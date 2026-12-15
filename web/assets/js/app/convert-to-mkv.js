// @ts-check
/**
 * The question Edit Tracks and Edit Subtitles ask before a video is converted to MKV, because its
 * own container cannot hold what the person chose to do. Both dialogs ask it here, so the same
 * conversion is worded the same in both. A dialog loads this module when it has the question to ask,
 * because most pages never do.
 */
import {confirmAsk} from "app/confirm";
import {countText} from "app/count-formatter";
import {formatCounts, formatName} from "app/track-editor-model";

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
