/**
 * The Keep Names and Stop Keeping buttons of a Find Renamed Title Folders's results view.
 *
 * Each sends the checked rows' file ids, or the clicked row's while no checkbox is checked, and
 * the run's id, and the server marks or unmarks the titles those rows stand for. The answer is
 * said in the results bar, because the rows keep the values the run recorded until the report
 * runs again.
 */
import {registerActions} from "app/actions";
import {setInlineStatus} from "app/inline-status";
import {requestJson} from "app/json-request";
import {focusedFileId} from "app/row-focus";
import {getSelectedFileIds} from "app/selection-model";

/**
 * @param {HTMLElement} button
 * @param {"keep"|"forget"} verb
 */
async function sendKeeps(button, verb) {
    const status = document.getElementById("task-result-actions-status");
    const checked = getSelectedFileIds();
    const focused = focusedFileId();
    const fileIds = checked.length > 0 ? checked : focused > 0 ? [focused] : [];
    if (fileIds.length === 0) {
        setInlineStatus(status, "Select the rows first.", {tone: "warning"});
        return;
    }
    button.setAttribute("disabled", "");
    const result = await requestJson(`/ui/title-folder-choices/${verb}`, {
        json: {job_id: Number(button.dataset.jobId || 0), media_file_ids: fileIds},
    });
    button.removeAttribute("disabled");
    setInlineStatus(status, result.ok ? String(result.data?.message || "") : result.message, {
        tone: result.ok ? "success" : "danger",
        fade: result.ok,
    });
}

registerActions({
    "title-folder-choices.keep": (element) => void sendKeeps(element, "keep"),
    "title-folder-choices.forget": (element) => void sendKeeps(element, "forget"),
});
