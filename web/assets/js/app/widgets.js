/**
 * Three self-contained widgets: the memory diagnostic panel in the topbar, the tooltips that
 * appear on clipped text, and the task chips over the media table.
 */

import {parsePayload} from "app/json-payload";
import {requestJson} from "app/json-request";
import {displayPath} from "app/client-paths";
import {escapeHtml, extractErrorMessage, pathHtml} from "app/core";
import {csrfToken, csrfHeaders} from "app/csrf";
import {iconClasses, iconHtml} from "app/icons";
import {setInlineStatus} from "app/inline-status";
import {progressHtml, setProgress} from "app/progress";
import {toast} from "app/toast";
import {openMenu} from "app/menu-controller";
import {countText} from "app/count-formatter";
import {visibleChipCount} from "app/task-chip-fit";
import {setValueTitle} from "app/value-title";

// The memory diagnostic widget.
(function memWidget() {
    const widget = document.getElementById("mem-widget");
    const summary = document.getElementById("mem-summary");
    const toggle = document.getElementById("mem-toggle");
    const panel = document.getElementById("mem-panel");

    if (!widget || !summary || !toggle || !panel) {
        return;
    }

    let open = false;
    /** @type {number | null} */
    let pollTimer = null;
    const POLL_INTERVAL = 5000;

    // The result line of the last cache release. It is held here rather than in the DOM
    // alone, because the panel's poll replaces its whole innerHTML every 5 seconds and
    // anything written beside the button is wiped before it is read.
    let releaseResult = "";

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let menuHandle = null;

    /** @param {boolean} shouldOpen */
    function setOpen(shouldOpen) {
        const p = /** @type {HTMLElement} */ (panel);
        const t = /** @type {HTMLElement} */ (toggle);
        // The menu controller closes any other open menu, closes the panel on a click outside
        // the widget, and gives Escape back to the toggle. A click in a dialog the panel
        // raised, such as the release confirm, is not outside.
        menuHandle?.release();
        menuHandle = shouldOpen
            ? openMenu({element: p, anchor: widget, dismiss: () => setOpen(false), returnFocus: t})
            : null;
        open = shouldOpen;
        p.hidden = !open;
        t.classList.toggle("is-open", open);
        /** @type {HTMLElement} */ (widget).classList.toggle("is-open", open);
        t.setAttribute("aria-expanded", String(open));

        if (open) {
            startPolling();
        } else {
            stopPolling();
            // The reading described one moment, so reopening later starts clean.
            releaseResult = "";
        }
    }

    // The panel refreshes only while it is open and the tab is visible. The topbar figure
    // arrives through Mercure, so a closed panel costs no request at all.
    function startPolling() {
        if (pollTimer) {
            return;
        }
        window.htmx.trigger(/** @type {HTMLElement} */ (panel), "refresh");
        pollTimer = window.setInterval(function () {
            window.htmx.trigger(/** @type {HTMLElement} */ (panel), "refresh");
        }, POLL_INTERVAL);
    }

    function stopPolling() {
        if (pollTimer) {
            clearInterval(pollTimer);
            pollTimer = null;
        }
    }

    document.addEventListener("visibilitychange", function () {
        if (document.hidden) {
            stopPolling();
        } else if (open) {
            startPolling();
        }
    });

    // The widget is one button holding the icon and the figure, so a press anywhere on it, or
    // Enter or Space with the focus on it, toggles the panel. The open panel is the button's
    // sibling inside the widget and carries its own controls, which are the release button and
    // the auto-release toggle, so a click in there works the panel rather than asking to close it.
    widget.addEventListener("click", function (e) {
        const target = /** @type {Node | null} */ (e.target);
        if (panel.contains(target)) {
            return;
        }
        setOpen(!open);
    });

    // The feedback from a cache release asked for by hand.
    //
    // The release button, which partials/mem-widget-panel.php renders in worker mode alone,
    // posts with `hx-swap="none"`, and the outcome arrives here. It is handled in this module
    // rather than in an inline handler for two reasons: a failed request says so rather than
    // throwing a parse error at an error page, and the result outlives the panel's 5-second
    // innerHTML poll. That note is the diagnostic, saying whether the cache was resident or
    // the allocator kept it, and a message that vanishes within five seconds is no message.
    const RELEASE_PATH = "/ui/system/memory/release";
    // It persists through the General settings page's own path, as a POST carrying one key,
    // which that handler reads as leaving every other field alone.
    const AUTO_RELEASE_SAVE = "/settings/general/save";

    function paintReleaseResult() {
        if (releaseResult !== "") {
            setInlineStatus(panel.querySelector(".mem-release-result"), releaseResult);
        }
    }

    /**
     * Keeps every copy of this setting on the page in step, which is the widget's toggle and
     * the General settings page's checkbox where that page is open. A stale form still holding
     * the old value overwrites this save on the next page save.
     *
     * @param {boolean} enabled
     */
    function syncAutoReleaseControls(enabled) {
        const value = enabled ? "1" : "0";
        document.querySelectorAll('input[name="memory.auto_release_enabled"]').forEach(function (input) {
            if (!(input instanceof HTMLInputElement)) {
                return;
            }
            input.value = value;
            const box = input.nextElementSibling;
            if (box instanceof HTMLInputElement && box.type === "checkbox") {
                box.checked = enabled;
            }
        });
    }

    panel.addEventListener("htmx:afterRequest", function (event) {
        const detail = /** @type {CustomEvent} */ (event).detail;
        const path = detail?.pathInfo?.requestPath;
        if (path === AUTO_RELEASE_SAVE) {
            if (detail.successful) {
                const form = detail.elt instanceof HTMLFormElement
                    ? detail.elt
                    : (detail.elt instanceof Element ? detail.elt.closest("form") : null);
                const hidden = form instanceof HTMLFormElement
                    ? form.querySelector('input[name="memory.auto_release_enabled"]')
                    : null;
                if (hidden instanceof HTMLInputElement) {
                    syncAutoReleaseControls(hidden.value === "1");
                }
            }
            return;
        }
        if (path !== RELEASE_PATH) {
            return;
        }
        if (detail.successful) {
            const body = parsePayload(detail.xhr?.responseText);
            // An unmeasured release has no figure, so its note stands alone.
            releaseResult = body === null || body === undefined
                ? "Released, but the response could not be read."
                : (body.measured === false ? String(body.note) : "The web server gave back " + (body.freed || "0 B") + ". " + body.note);
        } else {
            releaseResult = "The release request failed. The server log has the reason.";
        }
        paintReleaseResult();
        // Show the new numbers now rather than on the next poll tick.
        window.htmx.trigger(panel, "refresh");
    });

    // Put the held result back after every panel swap, while the panel stays open.
    panel.addEventListener("htmx:afterSwap", paintReleaseResult);

    // The panel widens while the reading holds the per-component breakdown.
    panel.addEventListener("htmx:afterSwap", function () {
        panel.classList.toggle("has-components", panel.querySelector(".mem-components") !== null);
    });

    // The breakdown's notes survive the poll.
    //
    // Each component row in the breakdown is a `<details>` whose body explains that slice. The
    // 5-second innerHTML poll that wipes the release result folds a note back up while it is
    // being read, so the open rows are noted before every swap and reopened after it, keyed on
    // each row's `data-mem-key`, which is a slug of its label, because the label is stable and
    // the DOM is not.
    /** @type {string[]} */
    let openNoteKeys = [];

    panel.addEventListener("htmx:beforeSwap", function () {
        openNoteKeys = [];
        panel.querySelectorAll("details.mem-component[open][data-mem-key]").forEach(function (row) {
            openNoteKeys.push(String(row.getAttribute("data-mem-key")));
        });
    });

    panel.addEventListener("htmx:afterSwap", function () {
        openNoteKeys.forEach(function (key) {
            const row = panel.querySelector('details.mem-component[data-mem-key="' + key + '"]');
            if (row instanceof HTMLDetailsElement) {
                row.open = true;
            }
        });
    });

    // The mem.summary events Mercure pushes update the collapsed summary text, so nothing
    // polls for it.
    //
    // The element is looked up again per event rather than reused from above, because
    // partials/mem-summary.php swaps the chip with hx-swap="outerHTML" once the page has
    // painted. The reference captured at start-up points at the element that swap replaced,
    // so writing to it updates a node that is no longer in the document.
    window.addEventListener("mem-summary-event", function (event) {
        const payload = /** @type {{current_mb?: string}} */ (/** @type {CustomEvent} */ (event).detail);
        if (!payload?.current_mb) {
            return;
        }
        const live = document.getElementById("mem-summary");
        if (live) {
            live.textContent = payload.current_mb;
        }
    });
}());

// The tooltip on a clipped subfolder item, which sets a native title only where that item's
// label is truncated. It is delegated, so it costs nothing per item.
(function subfolderItemEllipsisTooltip() {
    document.addEventListener("mouseover", function (e) {
        const target = /** @type {Element | null} */ (e.target);
        const btn = target && /** @type {HTMLElement} */ (target.closest(".path-nav-subfolder-panel .menu-item"));
        if (!btn) {
            return;
        }
        if (btn.dataset.ellipsis !== undefined) {
            return;
        }

        const label = btn.querySelector(".menu-item-label");
        const clipped = label ? label.scrollWidth > /** @type {HTMLElement} */ (label).offsetWidth : false;
        btn.dataset.ellipsis = clipped ? "1" : "0";
        if (!clipped) {
            setValueTitle(btn, "");
        }
    });
}());

/**
 * @typedef {{id: number|string, title?: string, scope?: string, percent?: number, status?: string, path?: string, log?: string}} TaskCard
 * @typedef {{title?: string, scope?: string, lastPercent?: number}} CardCacheEntry
 */

(function initTaskChips() {
    "use strict";

    // It runs on the page that hosts the media table alone. `#media-table-wrapper` is rendered
    // there even where the table fetch is deferred. `#task-chips-area` lives inside the partial
    // HTMX swaps, so the reference is not cached and renderChips() queries the live DOM for it
    // on every Mercure event.
    if (!document.getElementById("media-table-wrapper")) {
        return;
    }

    /** @type {string | null} */
    let activePopupId = null;
    // The cache of each job's title and scope, keyed by its id as a string. fetchCards() fills
    // it, so a Mercure event updates a chip without a round trip of its own.
    /** @type {Record<string, CardCacheEntry>} */
    const cardCache = {};
    // The latest card of each chip, keyed by its job id, so the count chip's list and a popup
    // read what the chip shows now.
    /** @type {Map<string, TaskCard>} */
    const chipCards = new Map();

    // The wait until the first run that waits for its start time starts, which has no chip until then.
    /** @type {number | null} */
    let nextStartTimer = null;

    // Fetch the active cards from the API. The answer leaves out a run that waits for its start
    // time and says how long until the first such run starts, and the chips are read again then,
    // because a run that cannot start at once when its time comes sends no event.
    /** @returns {Promise<TaskCard[]>} */
    function fetchCards() {
        return requestJson("/ui/tasks/active-cards", {cache: "no-store"})
            .then(/** @param {import("app/json-request").JsonResult} r */ function (r) {
                return r.ok ? r.data : {ok: false, cards: []};
            })
            .then(/** @param {*} d */ function (d) {
                scheduleNextStart(Number(d.next_start_ms) || 0);
                return Array.isArray(d.cards) ? d.cards : [];
            })
            .catch(function () {
                return [];
            });
    }

    // Reads the chips again when the first run that waits for its start time starts.
    /** @param {number} ms */
    function scheduleNextStart(ms) {
        if (nextStartTimer !== null) {
            window.clearTimeout(nextStartTimer);
            nextStartTimer = null;
        }
        if (ms > 0) {
            nextStartTimer = window.setTimeout(function () {
                nextStartTimer = null;
                refetchChips();
            }, ms);
        }
    }

    // Reads every chip from the server, which decides which runs have one.
    function refetchChips() {
        fetchCards().then(/** @param {TaskCard[]} cards */ function (cards) {
            renderChips(cards);
            cards.forEach(/** @param {TaskCard} c */ function (c) {
                const cid = String(c.id);
                if (!cardCache[cid]) {
                    cardCache[cid] = {title: c.title, scope: c.scope, lastPercent: c.percent};
                }
            });
        }).catch(function () { /* best-effort fetch; ignore network errors */
        });
    }

    // Render the chips, and update the ones already there.
    /** @param {TaskCard[]} cards */
    function renderChips(cards) {
        const area = document.getElementById("task-chips-area");
        if (!area) {
            return;
        } // table not yet in DOM (deferred load) or navigated away
        const a = /** @type {HTMLElement} */ (area);

        /** @type {Record<string, boolean>} */
        const existingIds = {};
        cards.forEach(/** @param {TaskCard} c */ function (c) {
            existingIds[String(c.id)] = true;
        });

        // Remove a chip whose job has gone.
        /** @type {HTMLElement[]} */ (Array.from(a.querySelectorAll(".task-chip-wrap"))).forEach(/** @param {HTMLElement} wrap */ function (wrap) {
            if (!existingIds[String(wrap.dataset.jobId || "")]) {
                if (activePopupId === wrap.dataset.jobId) {
                    closePopup();
                }
                chipCards.delete(String(wrap.dataset.jobId || ""));
                wrap.remove();
            }
        });

        // Add a chip, or update one.
        cards.forEach(/** @param {TaskCard} card */ function (card) {
            const id = String(card.id);
            let wrap = a.querySelector('.task-chip-wrap[data-job-id="' + id + '"]');
            if (!wrap) {
                wrap = createChipWrap(card);
                a.appendChild(wrap);
            } else {
                updateChip(/** @type {HTMLElement} */ (wrap), card);
            }
            if (activePopupId === id) {
                updatePopup(/** @type {HTMLElement} */ (wrap || undefined), card);
            }
        });
        fitChips();
    }

    // Creating a chip.
    /** @param {TaskCard} card */
    function createChipWrap(card) {
        const wrap = document.createElement("div");
        wrap.className = "task-chip-wrap";
        wrap.dataset.jobId = String(card.id);
        wrap.innerHTML = chipHtml(card);
        chipCards.set(String(card.id), card);
        const chipBtn = wrap.querySelector(".task-chip");
        if (chipBtn) {
            chipBtn.addEventListener("click", function () {
                togglePopup(wrap, chipCards.get(String(card.id)) || card, /** @type {HTMLElement} */ (chipBtn));
            });
        }
        return wrap;
    }

    /** @param {TaskCard} card */
    function chipHtml(card) {
        const pct = Math.max(0, Math.min(100, card.percent || 0));
        const scope = card.scope === "system" ? "is-system" : "is-user";
        const waiting = String(card.status || "") === "queued" ? " is-waiting" : "";
        return '<button class="task-chip ' + scope + waiting + '" type="button" data-tooltip="' + escapeHtml(chipTitle(card)) + '">'
            + '<span class="task-chip-name">' + escapeHtml(String(card.title || "")) + "</span>"
            + progressHtml(pct, {small: true})
            + "</button>";
    }

    // The chip's tooltip: its name and its percent, or that it waits its turn.
    /** @param {TaskCard} card */
    function chipTitle(card) {
        return String(card.title || "") + " (" + chipState(card) + ")";
    }

    /** @param {TaskCard} card */
    function chipState(card) {
        return String(card.status || "") === "queued" ? "Waiting" : Math.max(0, Math.min(100, card.percent || 0)) + "%";
    }

    /**
     * @param {HTMLElement} wrap
     * @param {TaskCard} card
     */
    function updateChip(wrap, card) {
        const chip = wrap.querySelector(".task-chip");
        if (!chip) {
            return;
        }
        chipCards.set(String(card.id), card);
        const pct = Math.max(0, Math.min(100, card.percent || 0));
        const nameEl = chip.querySelector(".task-chip-name");
        if (nameEl) {
            nameEl.textContent = String(card.title || "");
        }
        setProgress(chip.querySelector(".progress"), pct);
        /** @type {HTMLElement} */ (chip).dataset.tooltip = chipTitle(card);
        chip.classList.toggle("is-waiting", String(card.status || "") === "queued");
    }

    // The strip shows the leading chips that fit, and a count chip at its end stands for the
    // rest and lists them. The strip clips, so a chip never covers the render time or the row
    // summary beside it.
    /** @type {HTMLElement|null} */
    let observedArea = null;
    const areaObserver = typeof ResizeObserver === "undefined" ? null : new ResizeObserver(function () {
        fitChips();
    });

    function fitChips() {
        const area = document.getElementById("task-chips-area");
        if (!area) {
            return;
        }
        if (areaObserver && observedArea !== area) {
            if (observedArea) {
                areaObserver.unobserve(observedArea);
            }
            areaObserver.observe(area);
            observedArea = area;
        }
        /** @type {HTMLElement[]} */
        const wraps = Array.from(area.querySelectorAll(".task-chip-wrap"));
        let more = /** @type {HTMLElement|null} */ (area.querySelector(".task-chip-more-wrap"));
        if (wraps.length === 0) {
            closeMoreMenu();
            more?.remove();
            return;
        }
        if (!more) {
            more = createMoreWrap();
        }
        area.appendChild(more);
        wraps.forEach(function (wrap) {
            wrap.hidden = false;
        });
        more.hidden = false;
        setMoreCount(more, wraps.length);
        const style = getComputedStyle(area);
        const room = area.clientWidth - (parseFloat(style.paddingLeft) || 0) - (parseFloat(style.paddingRight) || 0);
        const gap = parseFloat(style.columnGap) || 0;
        const shown = visibleChipCount(wraps.map((wrap) => wrap.offsetWidth), room, gap, more.offsetWidth);
        wraps.forEach(function (wrap, index) {
            wrap.hidden = index >= shown;
        });
        const behind = wraps.length - shown;
        if (behind === 0) {
            more.hidden = true;
            closeMoreMenu();
            return;
        }
        setMoreCount(more, behind);
        if (moreMenu) {
            fillMoreMenu(moreMenu);
        }
    }

    function createMoreWrap() {
        const wrap = document.createElement("div");
        wrap.className = "task-chip-more-wrap";
        wrap.innerHTML = '<button class="task-chip task-chip-more" type="button" aria-haspopup="menu" aria-expanded="false">'
            + '<span class="task-chip-name"></span></button>';
        const button = /** @type {HTMLElement} */ (wrap.querySelector(".task-chip-more"));
        button.addEventListener("click", function () {
            if (moreMenu) {
                closeMoreMenu();
                return;
            }
            closePopup();
            openMoreMenu(button);
        });
        return wrap;
    }

    /**
     * @param {HTMLElement} wrap
     * @param {number} count
     */
    function setMoreCount(wrap, count) {
        const button = /** @type {HTMLElement} */ (wrap.querySelector(".task-chip-more"));
        const words = countText(count, "more task", "more tasks");
        const name = button.querySelector(".task-chip-name");
        if (name) {
            name.textContent = "+" + count;
        }
        button.dataset.tooltip = words;
        button.setAttribute("aria-label", words);
    }

    /** @type {HTMLElement|null} */
    let moreMenu = null;
    /** @type {import("app/menu-controller").MenuHandle|null} */
    let moreHandle = null;

    /** @param {HTMLElement} button */
    function openMoreMenu(button) {
        const menu = document.createElement("div");
        menu.className = "menu menu--fixed task-chip-more-menu";
        menu.setAttribute("role", "menu");
        moreMenu = menu;
        fillMoreMenu(menu);
        document.body.appendChild(menu);
        const rect = button.getBoundingClientRect();
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - menu.offsetWidth - 8));
        menu.style.left = left + "px";
        menu.style.top = Math.max(8, rect.top - menu.offsetHeight - 8) + "px";
        button.classList.add("is-active");
        button.setAttribute("aria-expanded", "true");
        moreHandle = openMenu({element: menu, anchor: button, dismiss: closeMoreMenu, returnFocus: button});
        /** @type {HTMLElement|null} */ (menu.querySelector(".menu-item"))?.focus();
    }

    // One row for each task behind the count chip, in the strip's order.
    /** @param {HTMLElement} menu */
    function fillMoreMenu(menu) {
        const area = document.getElementById("task-chips-area");
        /** @type {HTMLElement[]} */
        const behind = area ? Array.from(area.querySelectorAll(".task-chip-wrap[hidden]")) : [];
        menu.innerHTML = behind.map(function (wrap) {
            const card = chipCards.get(String(wrap.dataset.jobId || ""));
            if (!card) {
                return "";
            }
            return '<button class="menu-item" type="button" role="menuitem" data-job-id="' + escapeHtml(String(card.id)) + '">'
                + '<span class="menu-item-label">' + escapeHtml(String(card.title || "")) + "</span>"
                + '<span class="menu-item-meta">' + escapeHtml(chipState(card)) + "</span>"
                + "</button>";
        }).join("");
        menu.querySelectorAll(".menu-item").forEach(function (row) {
            row.addEventListener("click", function () {
                const id = String(/** @type {HTMLElement} */ (row).dataset.jobId || "");
                const wrap = area?.querySelector('.task-chip-wrap[data-job-id="' + id + '"]');
                const card = chipCards.get(id);
                const button = area?.querySelector(".task-chip-more");
                closeMoreMenu();
                if (wrap && card && button) {
                    openPopup(/** @type {HTMLElement} */ (wrap), card, /** @type {HTMLElement} */ (button));
                }
            });
        });
    }

    function closeMoreMenu() {
        if (!moreMenu) {
            return;
        }
        moreHandle?.release();
        moreHandle = null;
        moreMenu.remove();
        moreMenu = null;
        const button = document.querySelector("#task-chips-area .task-chip-more");
        if (button && activePopupId === null) {
            button.classList.remove("is-active");
        }
        button?.setAttribute("aria-expanded", "false");
    }

    // The popup.
    /**
     * @param {HTMLElement} wrap
     * @param {TaskCard} card
     * @param {HTMLElement} chipBtn the chip the popup opens over
     */
    function togglePopup(wrap, card, chipBtn) {
        const id = String(card.id);
        if (activePopupId === id) {
            closePopup();
            return;
        }
        closePopup();
        openPopup(wrap, card, chipBtn);
    }

    /**
     * Opens a task's popup over its chip, or over the count chip for a task behind it.
     *
     * @param {HTMLElement} wrap
     * @param {TaskCard} card
     * @param {HTMLElement} chipBtn
     */
    function openPopup(wrap, card, chipBtn) {
        const id = String(card.id);
        activePopupId = id;
        chipBtn.classList.add("is-active");

        const popup = document.createElement("div");
        popup.className = "popover popover--flush popover--fixed task-chip-popup";
        popup.dataset.popupId = id;
        popup.innerHTML = popupHtml(card);
        document.body.appendChild(popup);
        positionPopup(popup, chipBtn);

        const cancelBtn = popup.querySelector(".tcp-cancel-btn");
        if (cancelBtn) {
            cancelBtn.addEventListener("click", function () {
                cancelTask(card.id);
            });
        }
        const monitorBtnEl = popup.querySelector(".tcp-monitor-btn");
        if (monitorBtnEl) {
            monitorBtnEl.addEventListener("click", function () {
                openMonitor(card.id);
            });
        }

        // The menu controller closes any other open menu and closes this popup on a click
        // outside it and its chip, or on Escape.
        popupHandle = openMenu({element: popup, anchor: chipBtn, dismiss: closePopup, returnFocus: chipBtn});
    }

    /**
     * @param {HTMLElement} popup
     * @param {HTMLElement} chip
     */
    function positionPopup(popup, chip) {
        const rect = chip.getBoundingClientRect();
        const popupWidth = 320;
        let left = rect.left;
        if (left + popupWidth > window.innerWidth - 8) {
            left = window.innerWidth - popupWidth - 8;
        }
        if (left < 8) {
            left = 8;
        }
        popup.style.left = left + "px";
        popup.style.bottom = (window.innerHeight - rect.top + 8) + "px";
    }

    /** @type {import("app/menu-controller").MenuHandle|null} */
    let popupHandle = null;

    function closePopup() {
        if (!activePopupId) {
            return;
        }
        popupHandle?.release();
        popupHandle = null;
        const popup = document.querySelector('.task-chip-popup[data-popup-id="' + activePopupId + '"]');
        if (popup) {
            popup.remove();
        }
        const area = document.getElementById("task-chips-area");
        area?.querySelectorAll(".task-chip.is-active").forEach(function (chip) {
            chip.classList.remove("is-active");
        });
        activePopupId = null;
    }

    /**
     * @param {HTMLElement} wrap
     * @param {TaskCard} card
     */
    function updatePopup(wrap, card) {
        const popup = document.querySelector('.task-chip-popup[data-popup-id="' + card.id + '"]');
        if (!popup) {
            return;
        }
        const pct = Math.max(0, Math.min(100, card.percent || 0));

        const nameEl = popup.querySelector(".tcp-name");
        if (nameEl) {
            nameEl.textContent = String(card.title || "");
        }
        const pctEl = popup.querySelector(".tcp-percent");
        if (pctEl) {
            pctEl.textContent = pct + "%";
        }
        setProgress(popup.querySelector(".progress"), pct);
        const pathEl = popup.querySelector(".tcp-path-value");
        if (pathEl) {
            pathEl.innerHTML = pathHtml(displayPath(String(card.path || "—")));
        }
        const logEl = popup.querySelector(".tcp-log-value");
        if (logEl) {
            logEl.innerHTML = logWordsHtml(String(card.log || "—"));
        }
    }

    /**
     * The log line with each word in a box of its own. The line is a sentence, so it wraps only
     * between words, and a word wider than the popover, such as a long file name, ends in an
     * ellipsis rather than breaking in the middle.
     *
     * @param {string} text
     * @returns {string}
     */
    function logWordsHtml(text) {
        return text.split(/(\s+)/).filter(function (part) {
            return part !== "";
        }).map(function (part) {
            return /^\s+$/.test(part) ? " " : '<span class="tcp-log-word">' + escapeHtml(part) + "</span>";
        }).join("");
    }

    /** @param {TaskCard} card */
    function popupHtml(card) {
        const pct = Math.max(0, Math.min(100, card.percent || 0));
        const scopeCls = card.scope === "system" ? "is-system" : "is-user";
        const isActive = ["running", "starting", "queued"].includes(String(card.status || ""));
        // Every task has a monitor: the server answers a system task with the monitor of its
        // stages and a task that works through files with the per-file one, as the Task
        // Dashboard's Monitor button opens them.
        const monitorBtn = '<button class="btn tcp-monitor-btn" type="button">'
            + iconHtml("task-monitor") + " Task Monitor"
            + "</button>";
        const cancelBtn = isActive
            ? '<button class="btn btn--danger tcp-cancel-btn" type="button">'
            + '<i class="' + iconClasses("action-cancel") + '"></i> Cancel'
            + "</button>"
            : "";
        return '<div class="tcp-header ' + scopeCls + '">'
            + '<div class="tcp-name-row">'
            + '<span class="tcp-name">' + escapeHtml(String(card.title || "")) + "</span>"
            + '<span class="tcp-percent">' + pct + "%</span>"
            + "</div>"
            + progressHtml(pct, {small: true})
            + "</div>"
            + '<div class="tcp-fields">'
            + '<div class="tcp-field">'
            + '<div class="tcp-field-label">Path</div>'
            + '<div class="tcp-field-value tcp-path-value">' + pathHtml(displayPath(String(card.path || "—"))) + "</div>"
            + "</div>"
            + '<div class="tcp-field">'
            + '<div class="tcp-field-label">Log</div>'
            + '<div class="tcp-field-value tcp-log-value">' + logWordsHtml(String(card.log || "—")) + "</div>"
            + "</div>"
            + "</div>"
            + '<div class="tcp-actions">'
            + monitorBtn
            + cancelBtn
            + "</div>";
    }

    // The actions.
    /** @param {number|string} jobId */
    function cancelTask(jobId) {
        const confirmDialog = /** @type {(opts: object) => Promise<boolean>} */ (
            window.mediaUi.confirmDialog
        );
        void confirmDialog({
            title: "Cancel Task",
            message: "Task #" + jobId + " stops. Files it already changed stay changed, and a file in progress is not finished.",
            variant: "warning",
            okLabel: "Cancel Task",
            cancelLabel: "Keep Running",
        }).then(/** @param {boolean} ok */ function (ok) {
            if (!ok) {
                return;
            }
            const csrf = csrfToken();
            const headers = /** @type {Record<string, string>} */ (Object.assign(
                {"Content-Type": "application/json"}, csrfHeaders(csrf),
            ));
            void requestJson("/ui/tasks/" + jobId + "/cancel", {json: {_csrf: csrf}, headers}).then(/** @param {import("app/json-request").JsonResult} r */ function (r) {
                if (!r.ok) {
                    toast.error(extractErrorMessage(r.data, "Failed to cancel task."));
                }
            });
        });
    }

    /** @param {number|string} jobId */
    function openMonitor(jobId) {
        closePopup();
        const anchor = document.getElementById("task-log-modal-anchor");
        if (anchor && typeof window.htmx !== "undefined") {
            window.htmx.ajax("GET", "/partials/task-monitor/" + jobId, {target: "#task-log-modal-anchor", swap: "innerHTML"});
        }
    }

    // The updates Mercure drives.
    //
    // A terminal status removes the chip. completed_with_errors is terminal too, because the
    // worker emits it as a run's final event wherever an item failed. Both spellings of the
    // canceled status are stored.
    /** @type {Record<string, boolean>} */
    const TERMINAL = {completed: true, completed_with_errors: true, failed: true, canceled: true};

    // Apply one Mercure task.progress event to the chips.
    /** @param {Record<string, unknown>} payload */
    function applyMercureEvent(payload) {
        const id = String(payload.task_job_id || "");
        const status = String(payload.status || "").toLowerCase();
        if (!id) {
            return;
        }

        // A terminal status removes the chip and its cache entry.
        if (TERMINAL[status]) {
            const area = document.getElementById("task-chips-area");
            const wrap = area && area.querySelector('.task-chip-wrap[data-job-id="' + id + '"]');
            if (wrap) {
                if (activePopupId === id) {
                    closePopup();
                }
                wrap.remove();
            }
            chipCards.delete(id);
            delete cardCache[id];
            fitChips();
            return;
        }

        // Build a card from the Mercure payload and the cached title and scope.
        const cached = cardCache[id] || {};
        const rawPct = Math.max(0, Math.min(100, parseInt(String(payload.percent || "0"), 10) || 0));
        // The bar never goes backwards. The worker's start and discovery events both report a
        // low percent and fire after real progress events, which would otherwise snap it back.
        const pct = Math.max(rawPct, cached.lastPercent || 0);
        const logLine = String(payload.message || "");
        const cleanedLog = logLine.replace(/^\s*(\[(VERBOSE|DEBUG|INFO|WARNING|ERROR|CRITICAL)\]\s*(\[[^\]]*\])?\s*)+/i, "").replace(/^\s*\[(VERBOSE|DEBUG)\]\s*/i, "").trim();
        /** @type {TaskCard} */
        const card = {
            id: parseInt(id, 10), title: cached.title || String(payload.task_label || id), scope: cached.scope || "user", status: status, percent: pct, path: String(payload.current_file || ""), log: cleanedLog,
        };

        const chipArea = document.getElementById("task-chips-area");
        if (!chipArea) {
            return;
        }
        const existingWrap = chipArea.querySelector('.task-chip-wrap[data-job-id="' + id + '"]');
        // A run that goes back to the queue, is queued again, or whose start moved later may wait
        // for its start time now, which has no chip, and only the server can tell, so the chips are
        // read again.
        const shownStatus = String(chipCards.get(id)?.status || "");
        if (status === "queued" && (!existingWrap || payload.start_moved === true || (shownStatus !== "" && shownStatus !== "queued"))) {
            refetchChips();
            return;
        }
        if (existingWrap) {
            updateChip(/** @type {HTMLElement} */ (existingWrap), card);
            if (activePopupId === id) {
                updatePopup(/** @type {HTMLElement} */ (existingWrap), card);
            }
            // Update the cached percent, so a later event cannot move it back.
            if (cardCache[id]) {
                cardCache[id].lastPercent = pct;
            }
        } else if (cached.title) {
            // This job is known, so the chip is created here.
            cardCache[id] = {title: cached.title, scope: cached.scope, lastPercent: pct};
            chipArea.appendChild(createChipWrap(card));
            fitChips();
        } else {
            // The job is unknown, which a job queued before the page loaded is, so one fetch
            // gets its title and scope.
            refetchChips();
        }
    }

    // Seed on page load, then listen for the Mercure events. The active chips are populated
    // once and every later update comes from Mercure.
    let seedChips = function () {
        fetchCards().then(function (cards) {
            renderChips(cards);
            cards.forEach(function (c) {
                cardCache[String(c.id)] = {title: c.title, scope: c.scope, lastPercent: c.percent};
            });
        }).catch(function () { /* best-effort; ignore network errors */
        });
    };
    seedChips();

    // Seed again after HTMX swaps the table, which a deferred first load does.
    document.addEventListener("htmx:afterSettle", function (evt) {
        const target = /** @type {HTMLElement|null} */ (/** @type {CustomEvent} */ (evt).detail?.target || null);
        if (target && target.id === "media-table-wrapper") {
            seedChips();
        }
    });

    // The fallback, which fetches the active cards again while chips are visible, so a missed
    // Mercure completion event corrects itself.
    /** @type {number|null} */
    let pollTimer = null;
    const schedulePoll = function () {
        if (pollTimer !== null) {
            clearTimeout(pollTimer);
        }
        pollTimer = setTimeout(function () {
            pollTimer = null;
            seedChips();
            // Keep polling while chips are still rendered.
            const area = document.getElementById("task-chips-area");
            if (area && area.querySelector(".task-chip-wrap")) {
                schedulePoll();
            }
        }, 15000);
    };
    // A run that started or ended while live updates were down sent its update to nobody, so the
    // chips are read once more.
    document.body.addEventListener("live-updates-opened", function () {
        if (document.getElementById("task-chips-area")) {
            seedChips();
        }
    });
    // seedChips is wrapped, so the poll starts and stops on the card count.
    const originalSeedChips = seedChips;
    seedChips = function () {
        originalSeedChips();
        // Once the fetch and the render are done, check whether the poll continues. The check
        // waits a moment, so renderChips has updated the DOM.
        setTimeout(function () {
            const area = document.getElementById("task-chips-area");
            if (area && area.querySelector(".task-chip-wrap")) {
                if (pollTimer === null) {
                    schedulePoll();
                }
            } else {
                if (pollTimer !== null) {
                    clearTimeout(pollTimer);
                    pollTimer = null;
                }
            }
        }, 500);
    };
    // Start polling where the first seed found an active card.
    setTimeout(function () {
        const area = document.getElementById("task-chips-area");
        if (area && area.querySelector(".task-chip-wrap")) {
            schedulePoll();
        }
    }, 1000);

    window.addEventListener("task-progress-event", function (event) {
        let payload = /** @type {Record<string, unknown> | string} */ (/** @type {CustomEvent} */ (event).detail);
        if (typeof payload === "string") {
            try {
                payload = JSON.parse(payload);
            } catch {
                return;
            }
        }
        if (!payload || typeof payload !== "object") {
            return;
        }
        if (String(payload.event_type || "") !== "task.progress") {
            return;
        }
        applyMercureEvent(/** @type {Record<string, unknown>} */ (payload));
    });
}());

export {};
