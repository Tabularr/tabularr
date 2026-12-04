/**
 * The log pane both log viewers draw into: the task log and Settings → Logs.
 *
 * It owns the line elements and their level classes, the level and text filters, hiding
 * timestamps, the pinned-to-end scroll with its jump button, the head trim and the copy
 * text. Where the lines come from stays with each viewer.
 */

import {levelAtLeast} from "app/log-lines";

const PIN_SLACK_PX = 40;
const MAX_LINES = 2000;
const OMITTED = "Older lines are no longer shown.";

// The timestamp after the level prefix, with the separator that follows it. A task log
// line reads `[INFO] 2026-10-08 16:19:36.812 -07:00: text` and an app log line carries
// `[script:pid]: ` after the offset, which stays when the time is hidden.
const TIME = /^(\[(?:DEBUG|VERBOSE|INFO|NOTICE|WARNING|ERROR)] )(\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{3} [+-]\d{2}:\d{2}(?:: | (?=\[)))/;

/**
 * Binds a pane element.
 *
 * `maxLines` bounds the elements kept, and the oldest go first behind one notice. A viewer
 * that shows a finished log in full passes `Infinity`.
 *
 * @param {HTMLElement} pane
 * @param {{jump?: HTMLElement|null, maxLines?: number}} [options]
 */
export function createLogPane(pane, options = {}) {
    let maxLines = options.maxLines ?? MAX_LINES;
    let filters = {min: "DEBUG", needle: ""};
    let pinned = true;
    const jump = options.jump ?? null;

    /** @param {Element} line */
    function applyFilter(line) {
        if (!(line instanceof HTMLElement) || !line.classList.contains("log-pane-line")) {
            return;
        }
        const matchesLevel = levelAtLeast(line.dataset.level || "INFO", filters.min);
        const matchesText = filters.needle === "" || (line.textContent || "").toLowerCase().includes(filters.needle);
        line.hidden = !(matchesLevel && matchesText);
    }

    /** @param {boolean} next */
    function setPinned(next) {
        pinned = next;
        if (jump) {
            jump.hidden = pinned;
        }
    }

    function scrollIfPinned() {
        if (pinned) {
            pane.scrollTop = pane.scrollHeight;
        }
    }

    /** @param {string} message */
    function noticeElement(message) {
        const el = document.createElement("div");
        el.className = "log-pane-notice";
        el.textContent = message;
        return el;
    }

    /** Drops the oldest elements past the bound and says so once at the head. */
    function trimHead() {
        if (pane.childElementCount <= maxLines) {
            return;
        }
        const head = pane.firstElementChild;
        const marker = head instanceof HTMLElement && head.dataset.omitted === "true" ? head : null;
        while (pane.childElementCount > maxLines) {
            (marker ? marker.nextElementSibling : pane.firstElementChild)?.remove();
        }
        if (!marker) {
            const notice = noticeElement(OMITTED);
            notice.dataset.omitted = "true";
            pane.prepend(notice);
        }
    }

    /** @param {{text: string, level: string}} record */
    function lineElement({text, level}) {
        const el = document.createElement("div");
        el.className = `log-pane-line log-pane-line--${level.toLowerCase()}`;
        el.dataset.level = level;
        // Text nodes rather than innerHTML, because log content is arbitrary text and can
        // hold a fragment that looks like markup.
        const time = TIME.exec(text);
        if (time) {
            const stamp = document.createElement("span");
            stamp.className = "log-pane-time";
            stamp.textContent = time[2];
            el.append(time[1], stamp, text.slice(time[0].length));
        } else {
            el.textContent = text;
        }
        applyFilter(el);
        return el;
    }

    /** @param {Array<{text: string, level: string}>} records */
    function append(records) {
        if (records.length === 0) {
            return;
        }
        const fragment = document.createDocumentFragment();
        for (const record of records) {
            fragment.appendChild(lineElement(record));
        }
        pane.appendChild(fragment);
        trimHead();
        scrollIfPinned();
    }

    function onScroll() {
        const atEnd = pane.scrollTop + pane.clientHeight >= pane.scrollHeight - PIN_SLACK_PX;
        if (atEnd !== pinned) {
            setPinned(atEnd);
        }
    }

    function jumpToEnd() {
        setPinned(true);
        pane.scrollTop = pane.scrollHeight;
    }

    pane.addEventListener("scroll", onScroll);
    jump?.addEventListener("click", jumpToEnd);

    return {
        append,
        /** @param {Array<{text: string, level: string}>} records */
        replace(records) {
            pane.replaceChildren();
            append(records);
        },
        /** A line the viewer adds, such as a rotated file, which no filter hides. */
        notice(message) {
            pane.appendChild(noticeElement(message));
            trimHead();
            scrollIfPinned();
        },
        clear() {
            pane.replaceChildren();
            setPinned(true);
        },
        jumpToEnd,
        scrollIfPinned,
        isPinned: () => pinned,
        /** @param {number} next */
        setMaxLines(next) {
            maxLines = next;
        },
        /** @param {{min?: string, needle?: string}} next */
        setFilters(next) {
            filters = {
                min: next.min ?? filters.min,
                needle: (next.needle ?? filters.needle).trim().toLowerCase(),
            };
            for (const line of pane.children) {
                applyFilter(line);
            }
        },
        /** @param {boolean} hide */
        setHideTimes(hide) {
            pane.classList.toggle("log-pane--no-times", hide);
        },
        /** The shown lines as text, as they read on screen. */
        text() {
            const hideTimes = pane.classList.contains("log-pane--no-times");
            const lines = [];
            for (const line of pane.children) {
                if (!(line instanceof HTMLElement) || line.hidden) {
                    continue;
                }
                let text = "";
                for (const node of line.childNodes) {
                    if (hideTimes && node instanceof HTMLElement && node.classList.contains("log-pane-time")) {
                        continue;
                    }
                    text += node.textContent || "";
                }
                lines.push(text);
            }
            return lines.join("\n");
        },
        dispose() {
            pane.removeEventListener("scroll", onScroll);
            jump?.removeEventListener("click", jumpToEnd);
        },
    };
}
