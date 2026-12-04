/**
 * The X of a tip, which hides the tip for good.
 *
 * A tip is a callout that teaches how to use a dialog or a page, drawn by
 * App\Web\Presenters\Callout or by `app/callout` with a tip. Its X posts the tip's stored key to
 * `/notices/dismiss`, which keeps the dismissal in the database, so the tip stays hidden in every
 * browser until Show Hidden Tips Again on Settings → General shows them all again. The tip leaves
 * the page at once, and comes back with a toast when the server does not keep the dismissal.
 */
import {registerActions} from "app/actions";
import {postForm} from "app/csrf";
import {toast} from "app/toast";

/**
 * Hides the tip whose X was clicked, and every other copy of it on the page.
 *
 * Focus moves to the dialog that held the tip, so a keyboard stays inside it.
 *
 * @param {HTMLElement} button
 * @param {typeof fetch} [fetchImpl]
 * @returns {Promise<boolean>} whether the server kept the dismissal
 */
export async function hideTip(button, fetchImpl = fetch) {
    const tip = button.closest(".callout");
    const key = button.dataset.noticeKey || "";
    if (!(tip instanceof HTMLElement) || key === "") {
        return false;
    }
    const id = tip.dataset.helpTip || "";
    const copies = id === "" ? [tip] : [...document.querySelectorAll(`[data-help-tip="${CSS.escape(id)}"]`)];
    const places = copies.map((copy) => ({copy, parent: copy.parentNode, next: copy.nextSibling}));
    const holder = tip.parentElement?.closest('[role="dialog"]');
    copies.forEach((copy) => copy.remove());
    if (holder instanceof HTMLElement) {
        if (!holder.hasAttribute("tabindex")) {
            holder.setAttribute("tabindex", "-1");
        }
        holder.focus({preventScroll: true});
    }

    let kept = false;
    try {
        kept = (await postForm("/notices/dismiss", {key}, {}, fetchImpl)).ok;
    } catch {
        kept = false;
    }
    if (!kept) {
        places.forEach(({copy, parent, next}) => parent?.insertBefore(copy, next && next.parentNode === parent ? next : null));
        toast.error("Tabularr could not hide the tip, so it shows again. Check the log for details.");
    }
    return kept;
}

registerActions({
    "tip.hide": (button) => {
        void hideTip(button);
    },
});
