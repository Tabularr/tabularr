/**
 * The findings of the Edit Tracks dialog: the checks the browser makes at once, the track checks
 * the server makes after an edit, the subtitle content checks, and how they show.
 *
 * Every finding is kept by file in the session of the dialog, and each file's record carries its
 * totals and each track's record its marker, so the totals, the filters, and Apply cover the
 * files that are not drawn. A file's findings are drawn into its heading as the file is drawn.
 */
import {clearIssueFilter, filterTrackFiles, shownFileIds, syncAnalysisAction} from "app/track-editor-filter";
import {fileById, fileOfElement, modelFiles} from "app/track-editor-model";
import {drawnFileElement, onFileDrawn, repaintDrawn, revealTrack} from "app/track-editor-view";
import {countText, formatCount} from "app/count-formatter";
import {videoIn} from "app/player-runtime";
import {iconClasses} from "app/icons";
import {postForm} from "app/csrf";
import {addMercureTopicsFromUrl, onMercureEvent, onMercureOpen, removeMercureTopics} from "app/mercure-stream";

const sessions = new WeakMap();

/** Hard refusals the browser computes from the rows on every edit, so a server copy is never fresher. */
const LOCAL_SAFETY_CODES = new Set(["no_tracks", "last_video_removed", "last_audio_removed", "invalid_plan", "mp4_defaults_cleared", "mov_cannot_hold"]);

/** Titles for the findings the browser raises itself, matching TrackIssueCode::title(). */
const LOCAL_TITLES = {
    no_tracks: "No tracks kept",
    last_video_removed: "No video track",
    last_audio_removed: "No audio track",
    invalid_plan: "Invalid track order",
    mp4_defaults_cleared: "MP4 defaults cleared",
    mov_cannot_hold: "Format cannot hold the edit",
    preset_all_skipped: "Every file skipped",
    checks_unavailable: "Issue checks unavailable",
};

/** Keeps independent producer snapshots and session dismissals for one modal. */
function session(root) {
    let state = sessions.get(root);
    if (!state) {
        state = {collections: new Map(), ignored: new Set(), revision: 0, timer: null, announceTimer: null, signature: null, templates: new Map(), panels: new WeakMap(), stale: [], topics: new Set(), off: null, observer: null, settled: null, plan: null, byFile: new Map()};
        sessions.set(root, state);
        const data = root.closest(".et-modal")?.querySelector("[data-initial-issues]") || root.querySelector("[data-initial-issues]");
        let initial = {};
        try { initial = JSON.parse(data?.textContent || "{}") || {}; } catch { initial = {}; }
        state.collections.set("metadata", Array.isArray(initial.issues) ? initial.issues : []);
        // The server renders each finding's line once, so a line drawn later is a copy of it.
        Object.values(initial.regions || {}).forEach((regionHtml) => {
            const template = document.createElement("template");
            template.innerHTML = String(regionHtml);
            template.content.querySelectorAll("[data-issue-id]").forEach((node) => state.templates.set(node.dataset.issueId, node));
        });
        state.observer = new MutationObserver(() => {
            if (root.isConnected) { return; }
            clearTimeout(state.timer);
            clearTimeout(state.announceTimer);
            state.off?.();
            state.topics.forEach((topic) => removeMercureTopics(topic));
            state.observer.disconnect();
        });
        state.observer.observe(document.body, {childList: true, subtree: true});
    }
    return state;
}

/** The identity TrackIssueRef::identity() gives a reference. */
function refKey(ref) {
    return `${ref.stream_kind}:${ref.uid !== null && ref.uid !== undefined && ref.uid !== "" ? `uid:${ref.uid}` : `order:${ref.source_stream_order}`}`;
}

/** The same identity for an Edit Tracks track. */
function rowKey(track) {
    const kind = track.type === "subtitle" ? "text" : track.type;
    return track.uid ? `${kind}:uid:${track.uid}` : `${kind}:order:${track.id}`;
}

/** Normalizes identities and declared supersession before totals or presentation. */
function normalizedIssues(collections) {
    const result = new Map();
    collections.flat().forEach((issue) => {
        const previous = result.get(issue.identity);
        const sources = new Map([...(previous?.sources || []), ...(issue.sources || [])].map((source) => [JSON.stringify(source), source]));
        result.set(issue.identity, {...issue, sources: [...sources.values()], actions: [...new Set([...(previous?.actions || []), ...(issue.actions || [])])]});
    });
    const strong = new Set(Array.from(result.values()).filter((issue) => issue.code === "forced_full_dialogue")
        .map((issue) => `${issue.media_file_id}:${JSON.stringify(issue.track_refs?.[0])}`));
    return Array.from(result.values()).filter((issue) => issue.code !== "forced_cue_ratio"
        || !strong.has(`${issue.media_file_id}:${JSON.stringify(issue.track_refs?.[0])}`))
        .sort((a, b) => (a.severity === "error" ? 0 : 1) - (b.severity === "error" ? 0 : 1)
            || (a.priority || 0) - (b.priority || 0)
            || (a.track_refs?.[0]?.source_stream_order ?? -1) - (b.track_refs?.[0]?.source_stream_order ?? -1)
            || String(a.identity).localeCompare(String(b.identity)));
}

/** Groups independent consequences that share an affected source track. */
function issueGroups(issues) {
    const groups = [];
    issues.forEach((issue) => {
        const keys = (issue.track_refs || []).map(refKey);
        const matching = groups.filter((group) => keys.length ? keys.some((key) => group.keys.has(key)) : group.keys.size === 0);
        const group = matching.shift() || {keys: new Set(), issues: []};
        if (!groups.includes(group)) { groups.push(group); }
        matching.forEach((other) => {
            other.keys.forEach((key) => group.keys.add(key));
            group.issues.push(...other.issues);
            groups.splice(groups.indexOf(other), 1);
        });
        keys.forEach((key) => group.keys.add(key));
        group.issues.push(issue);
    });
    return groups.map((group) => group.issues);
}

function ignoreKey(issue) {
    return `${issue.identity}:${issue.evidence_fingerprint || ""}`;
}

/** Accepts server-rendered finding nodes without rebuilding advisory markup. */
function replaceIssueCollection(root, producer, payload) {
    const state = session(root);
    state.collections.set(producer, Array.isArray(payload?.issues) ? payload.issues : []);
    Object.values(payload?.regions || {}).forEach((regionHtml) => {
        const template = document.createElement("template");
        template.innerHTML = String(regionHtml);
        template.content.querySelectorAll("[data-issue-id]").forEach((node) => state.templates.set(node.dataset.issueId, node));
    });
}

/** Uses the server contract identities for immediate hard safety errors. */
function localSafetyIssue(fileId, code, message) {
    return {identity: `${code}:${fileId}::`, code, media_file_id: Number(fileId), track_refs: [],
        severity: "error", blocking: "hard", title: LOCAL_TITLES[code] || "Error", message, sources: [{producer: "track_check", context: ""}]};
}

/**
 * Whether a line the server drew says what a finding says. A finding the browser makes keeps the
 * identity of its kind for the file, so a line the server drew for an earlier edit, such as one
 * that named another language a MOV cannot hold, is drawn again only while the words are the same.
 * The server marks a name with invisible characters, which the browser's words do not carry.
 */
function saysTheSame(template, issue) {
    const unmarked = (text) => String(text ?? "").replace(/[\u2061\u2062]/g, "").replace(/\s+/g, " ").trim();
    const shown = template.querySelector(".issue-region-message");

    return !shown || unmarked(shown.textContent) === unmarked(issue.message);
}

/** A line for a finding the server has not rendered, such as an immediate safety error. */
function localIssueNode(issue) {
    const node = document.createElement("li");
    node.className = "issue-region-item";
    node.dataset.issueId = issue.identity;
    node.dataset.issueSeverity = issue.severity;
    node.dataset.issueFingerprint = issue.evidence_fingerprint || "";
    const text = document.createElement("span");
    text.className = "issue-region-text";
    const title = document.createElement("span");
    title.className = "issue-region-title";
    title.textContent = issue.title || LOCAL_TITLES[issue.code] || (issue.severity === "error" ? "Error" : "Warning");
    const message = document.createElement("span");
    message.className = "issue-region-message";
    message.textContent = issue.message;
    text.append(title, message);
    node.append(text);
    return node;
}

function severityIcon(severity) {
    const icon = document.createElement("i");
    icon.className = iconClasses(severity === "error" ? "status-error" : "status-warning");
    icon.setAttribute("aria-hidden", "true");
    return icon;
}

function issueList(nodes) {
    const list = document.createElement("ul");
    list.className = "issue-region-list";
    list.append(...nodes);
    return list;
}

/** Labels of the kept tracks a set of findings names, in first-seen order. */
function trackLabels(issues) {
    return [...new Set(issues.flatMap((issue) => Object.values(issue.track_labels || {})))];
}

/** Sorts warnings so the findings about one track sit together, file-wide ones first. */
function byTrack(issues) {
    return issues.map((issue, index) => ({issue, index})).sort((a, b) =>
        (a.issue.track_refs?.[0]?.source_stream_order ?? -1) - (b.issue.track_refs?.[0]?.source_stream_order ?? -1)
        || a.index - b.index).map(({issue}) => issue);
}

/** Preserves disclosure and keyboard focus while replacing only the issue region. */
function paintRegion(target, issues, state) {
    const signature = JSON.stringify(issues.map((issue) => [issue, state.ignored.has(ignoreKey(issue))]));
    if (state.panels.get(target) === signature) { return; }
    state.panels.set(target, signature);
    const warningsOpen = Boolean(target.querySelector("details[data-issue-warnings]")?.open);
    const ignoredOpen = Boolean(target.querySelector("details[data-issue-ignored]")?.open);
    const previews = new Map(Array.from(target.querySelectorAll("[data-issue-preview-host]"))
        .map((host) => [host.closest("[data-issue-id]")?.dataset.issueId, {fingerprint: host.closest("[data-issue-id]")?.dataset.issueFingerprint, host}]));
    const focusId = target.contains(document.activeElement) ? document.activeElement.closest("[data-issue-id]")?.dataset.issueId : null;
    const focusAction = focusId ? ["data-issue-ignore", "data-issue-show", "data-issue-preview"].find((attribute) => document.activeElement.hasAttribute(attribute)) : null;
    const focusedSummary = target.contains(document.activeElement) && document.activeElement.matches("[data-issue-warnings] > summary, [data-issue-ignored] > summary");
    const region = document.createElement("div");
    region.className = "issue-region";
    region.tabIndex = -1;
    const errors = issues.filter((issue) => issue.severity === "error");
    const warnings = byTrack(issues.filter((issue) => issue.severity === "warning" && !state.ignored.has(ignoreKey(issue))));
    const ignored = issues.filter((issue) => issue.severity === "warning" && state.ignored.has(ignoreKey(issue)));
    const item = (issue) => {
        const template = state.templates.get(issue.identity);
        const node = (template && saysTheSame(template, issue) ? template.cloneNode(true) : null) || localIssueNode(issue);
        const ignore = node.querySelector("[data-issue-ignore]");
        if (ignore) { ignore.textContent = state.ignored.has(ignoreKey(issue)) ? "Restore" : "Ignore"; }
        const previousPreview = previews.get(issue.identity);
        if (previousPreview?.fingerprint === issue.evidence_fingerprint) {
            node.querySelector("[data-issue-preview-host]")?.replaceWith(previousPreview.host);
        }
        return node;
    };
    const panel = (severity, nodes) => {
        const element = document.createElement("div");
        element.className = severity === "error" ? "issue-region-panel issue-region-panel--error" : "issue-region-panel issue-region-panel--warning";
        element.setAttribute(severity === "error" ? "data-issue-errors" : "data-issue-warnings", "");
        element.append(severityIcon(severity), issueList(nodes));
        return element;
    };
    if (errors.length) { region.append(panel("error", errors.map(item))); }
    if (warnings.length === 1) {
        region.append(panel("warning", [item(warnings[0])]));
    } else if (warnings.length) {
        const details = document.createElement("details");
        details.className = "issue-region-panel issue-region-panel--warning";
        details.setAttribute("data-issue-warnings", "");
        details.open = warningsOpen;
        const summary = document.createElement("summary");
        summary.className = "issue-region-summary";
        const count = document.createElement("span");
        count.dataset.issueSummary = "";
        count.textContent = `${formatCount(warnings.length)} warnings`;
        summary.append(severityIcon("warning"), count);
        const labels = trackLabels(warnings);
        if (labels.length) {
            const tracks = document.createElement("span");
            tracks.className = "issue-region-tracks";
            tracks.textContent = labels.join(", ");
            summary.append(tracks);
        }
        details.append(summary, issueList(warnings.map(item)));
        region.append(details);
    }
    if (ignored.length) {
        const details = document.createElement("details");
        details.className = "issue-region-ignored";
        details.setAttribute("data-issue-ignored", "");
        details.open = ignoredOpen;
        const summary = document.createElement("summary");
        summary.textContent = `${countText(ignored.length, "ignored warning", "ignored warnings")}`;
        details.append(summary, issueList(ignored.map(item)));
        region.append(details);
    }
    target.replaceChildren(region);
    target.hidden = issues.length === 0;
    if (focusId) {
        const node = Array.from(target.querySelectorAll("[data-issue-id]")).find((element) => element.dataset.issueId === focusId);
        (node?.querySelector(focusAction ? `[${focusAction}]` : "button") || target.querySelector("summary") || region)?.focus();
    } else if (focusedSummary) {
        target.querySelector("summary")?.focus();
    }
}

/** Marks each track a finding names, so the problem is visible where it is fixed. */
function markTracks(file, issues) {
    const byTrackKey = new Map();
    issues.forEach((issue) => (issue.track_refs || []).forEach((ref) => {
        const key = refKey(ref);
        byTrackKey.set(key, [...(byTrackKey.get(key) || []), issue]);
    }));
    file.tracks.forEach((track) => {
        const found = byTrackKey.get(rowKey(track)) || [];
        track.issue = {
            severity: found.some((issue) => issue.severity === "error") ? "error" : found.length ? "warning" : "",
            tooltip: found.map((issue) => issue.title || LOCAL_TITLES[issue.code] || "").filter(Boolean).join(", "),
        };
    });
}

/** Draws a drawn file's findings into its heading. */
function paintFileRegion(root, file, el) {
    const target = el.querySelector(".et-file-callouts");
    if (target) { paintRegion(target, session(root).byFile.get(file.id) || [], session(root)); }
}

/** Derives footer totals and file flags from the same normalized issue instances. */
function paintIssues(root, safety = []) {
    const state = session(root);
    state.collections.set("safety", safety);
    const issues = normalizedIssues(Array.from(state.collections.entries()).map(([producer, collection]) =>
        producer === "metadata" ? collection.filter((issue) => !LOCAL_SAFETY_CODES.has(issue.code)) : collection));
    const active = issues.filter((issue) => issue.severity === "error" || !state.ignored.has(ignoreKey(issue)));
    const byFile = (list) => {
        const grouped = new Map();
        list.forEach((issue) => {
            const key = String(issue.media_file_id);
            grouped.set(key, [...(grouped.get(key) || []), issue]);
        });
        return grouped;
    };
    state.byFile = byFile(issues);
    const visibleByFile = byFile(active);
    modelFiles().forEach((file) => {
        const visible = visibleByFile.get(file.id) || [];
        file.issueErrors = visible.filter((issue) => issue.severity === "error").length;
        file.issueWarnings = visible.filter((issue) => issue.severity === "warning").length;
        markTracks(file, visible);
        const el = drawnFileElement(file);
        if (el) { paintFileRegion(root, file, el); }
    });
    repaintDrawn();
    const selection = document.getElementById("et-selection-issues");
    if (selection) { paintRegion(selection, issues.filter((issue) => issue.media_file_id === null), state); }
    const staleTarget = document.getElementById("et-stale-issues");
    if (staleTarget) {
        staleTarget.hidden = state.stale.length === 0;
        const list = staleTarget.querySelector("[data-stale-list]");
        if (list) {
            list.replaceChildren();
            state.stale.forEach((issue) => {
                const text = document.createElement("li");
                text.textContent = issue.message;
                list.append(text);
            });
        }
    }
    const counted = active.filter((issue) => issue.code !== "preset_all_skipped" || !active.some((other) => other.code === "preset_file_skipped"));
    root.dataset.warningCount = String(counted.filter((issue) => issue.severity === "warning").length);
    root.dataset.errorCount = String(active.filter((issue) => issue.severity === "error").length);
    const files = new Set(active.filter((issue) => issue.media_file_id !== null).map((issue) => issue.media_file_id));
    const ignoredCount = issues.length - active.length;
    root.dataset.affectedFiles = String(files.size);
    const affected = document.getElementById("et-affected-files-count");
    if (affected) {
        affected.textContent = `in ${countText(files.size, "file", "files")}`;
        affected.hidden = files.size === 0;
    }
    const ignored = document.getElementById("et-ignored-count");
    if (ignored) {
        ignored.textContent = `${formatCount(ignoredCount)} ignored`;
        ignored.hidden = ignoredCount === 0;
    }
    if (root.dataset.issueFilter) { filterTrackFiles(); }
    return active.filter((issue) => issue.blocking === "hard");
}

/** Announces settled totals once after a burst of edits. */
function announceIssueTotals(root, text) {
    const state = session(root);
    clearTimeout(state.announceTimer);
    state.announceTimer = setTimeout(() => {
        if (!root.isConnected) { return; }
        const announcement = document.querySelector("[data-issue-region-announcement]");
        if (announcement && announcement.textContent !== text) { announcement.textContent = text; }
    }, 500);
}

/**
 * Invalidates metadata requests before a different preset result changes the output.
 * The current findings stay on screen until the next refresh replaces them, so an edit
 * never blanks the list while the server answers.
 */
function invalidateIssueRefresh(root) {
    const state = session(root);
    state.revision++;
    state.signature = null;
    clearTimeout(state.timer);
}

/**
 * Posts one refresh and reads its payload from the response itself.
 * A plain request rather than an HTMX swap into a shared element: HTMX queues a second
 * request on a busy element and resolves its promise without swapping, which read the
 * previous payload as this revision's and reported every check as unavailable.
 */
async function requestIssues(url, plan, revision, analyzeFileId) {
    const response = await postForm(url, {issue_request: JSON.stringify({plan, revision, analyze_file_id: analyzeFileId})});
    if (!response.ok) { throw new Error(`Issue refresh failed with ${response.status}`); }
    const template = document.createElement("template");
    template.innerHTML = await response.text();
    return JSON.parse(template.content.querySelector("[data-issue-payload]")?.textContent || "null");
}

/** The issues of a check of some files, with those the other files already have. */
function withOtherFiles(state, plan, payload) {
    const checked = new Set((plan.entries || []).map((entry) => String(entry.media_file_id)));
    const others = (state.collections.get("metadata") || []).filter((issue) => issue.media_file_id !== null && !checked.has(String(issue.media_file_id)));
    return {...payload, issues: [...(payload.issues || []), ...others]};
}

/**
 * Debounces metadata-only refreshes and rejects replaced-modal or older responses. A content
 * check is sent at once, so a refresh of every file cannot replace it before it left.
 */
function scheduleIssueRefresh(root, plan, settled, analyze = false, analyzeFileId = null) {
    const state = session(root);
    state.plan = plan;
    state.settled = settled;
    const signature = JSON.stringify(plan);
    if (!analyze && state.signature === signature) { return; }
    state.signature = signature;
    const revision = ++state.revision;
    clearTimeout(state.timer);
    state.timer = setTimeout(async () => {
        if (!root.isConnected || root.dataset.previewDirty === "1") { state.signature = null; return; }
        let payload;
        try {
            payload = await requestIssues(analyze ? "/partials/ctx-dialog/edit-tracks/analyze" : "/partials/ctx-dialog/edit-tracks/issues", plan, revision, analyzeFileId);
            if (revision !== state.revision || !root.isConnected || root.dataset.previewDirty === "1") { return; }
            if (!payload || payload.revision !== revision) { throw new Error("Issue refresh unavailable"); }
        } catch {
            if (revision !== state.revision || !root.isConnected) { return; }
            state.stale = state.collections.get("metadata") || state.stale;
            state.collections.delete("metadata");
            state.collections.set("availability", [{identity: "checks_unavailable:selection::", code: "checks_unavailable", severity: "warning",
                blocking: "none", media_file_id: null, title: LOCAL_TITLES.checks_unavailable, message: "Track checks could not run. The list below shows earlier results.", track_refs: []}]);
            // These totals ask for the refresh that just failed, so an edit asks again.
            settled();
            state.signature = null;
            return;
        }
        replaceIssueCollection(root, "metadata", analyze ? withOtherFiles(state, plan, payload) : payload);
        updateAnalysis(root, payload, state);
        state.stale = [];
        state.collections.delete("availability");
        settled();
    }, analyze ? 0 : 200);
}

/** Reconciles neutral server-rendered availability and waits for the matching source fingerprint. */
function updateAnalysis(root, payload, state) {
    Object.entries(payload.analysis || {}).forEach(([fileId, tracks]) => {
        const file = fileById(fileId);
        if (file && Array.isArray(tracks)) { file.analysis = tracks; }
    });
    Object.entries(payload.analysis_regions || {}).forEach(([fileId, html]) => {
        const file = fileById(fileId);
        if (!file) { return; }
        file.analysisHtml = String(html);
        const host = drawnFileElement(file)?.querySelector("[data-analysis-region]");
        if (!host) { return; }
        const opened = host.querySelector("details")?.open;
        const template = document.createElement("template");
        template.innerHTML = String(html);
        host.replaceChildren(...template.content.childNodes);
        if (opened) { host.querySelector("details")?.setAttribute("open", ""); }
    });
    syncAnalysisAction(root);
    state.off?.();
    state.topics.forEach((topic) => removeMercureTopics(topic));
    state.topics.clear();
    const pending = Object.entries(payload.analysis || {}).flatMap(([fileId, tracks]) => tracks
        .filter((track) => track.state === "Pending").map((track) => ({...track, fileId: Number(fileId)})));
    pending.forEach((track) => {
        const topic = `track-issues:${track.fileId}`;
        if (!state.topics.has(topic)) {
            addMercureTopicsFromUrl(topic, track.mercure_url);
            state.topics.add(topic);
        }
    });
    if (!pending.length) { state.off = null; return; }
    const name = window.mediaUiBootstrap?.mercure?.events?.EMBEDDED_TEXT_EXTRACTED || "embedded.text.extracted";
    const offEvents = onMercureEvent(name, (frame) => {
        let event = frame.data;
        if (typeof event === "string") { try { event = JSON.parse(event); } catch { return; } }
        if (!root.isConnected || !pending.some((track) => track.fileId === Number(event?.media_file_id) && track.cache_key === event?.cache_key)) { return; }
        state.signature = null;
        scheduleIssueRefresh(root, state.plan, state.settled);
    });
    // An analysis that ended before its file's topic reached the hub, or while live updates were
    // down, sent its end to nobody, so the issues are read again each time they open.
    const offOpen = onMercureOpen(() => {
        if (!root.isConnected) { return; }
        state.signature = null;
        scheduleIssueRefresh(root, state.plan, state.settled);
    });
    state.off = () => {
        offEvents();
        offOpen();
    };
}

/** Moves a builder finding between its warnings and its ignored list, which only the builder keeps in markup. */
function toggleBuilderIgnore(target) {
    const node = target.closest("[data-issue-id]");
    const region = node.closest(".issue-region");
    const ignored = region.querySelector("[data-issue-ignored]");
    const warnings = region.querySelector("[data-issue-warnings] .issue-region-list");
    if (ignored.contains(node)) {
        warnings?.append(node);
        target.textContent = "Ignore";
    } else {
        ignored.querySelector("[data-issue-ignored-list]").append(node);
        ignored.open = true;
        target.textContent = "Restore";
    }
    const count = region.querySelectorAll("[data-issue-warnings] [data-issue-id]").length;
    const summary = region.querySelector("[data-issue-summary]");
    if (summary) { summary.textContent = `${countText(count, "warning", "warnings")}`; }
    region.querySelector("[data-issue-warnings]").hidden = count === 0;
    ignored.hidden = ignored.querySelectorAll("[data-issue-id]").length === 0;
}

document.addEventListener("click", (event) => {
    const root = document.getElementById("edit-tracks-root");
    const target = event.target instanceof Element ? event.target : null;
    if (!target) { return; }
    const builder = target.closest("#tpb-result-body");
    if (builder && target.closest("[data-issue-show]")) {
        const refs = JSON.parse(target.closest("[data-issue-show]").dataset.issueShow || "[]");
        const after = builder.querySelector('[data-view="after"]');
        const row = Array.from(after?.querySelectorAll("[data-issue-track-order]") || []).find((candidate) => refs.some((ref) =>
            candidate.dataset.issueTrackOrder === String(ref.source_stream_order) && candidate.dataset.issueTrackKind === ref.stream_kind));
        const switcher = builder.closest("#tpb-result")?.querySelector("input[value=after]");
        if (switcher) { switcher.checked = true; switcher.dispatchEvent(new Event("change", {bubbles: true})); }
        row?.scrollIntoView?.({block: "nearest"});
        row?.focus();
        return;
    }
    const preview = target.closest("[data-issue-preview]");
    if (preview) {
        const host = preview.closest("[data-issue-id]")?.querySelector("[data-issue-preview-host]");
        if (host && host.dataset.loaded === preview.dataset.issuePreview) {
            host.hidden = !host.hidden;
            if (host.hidden) { videoIn(host)?.pause(); }
            preview.setAttribute("aria-expanded", String(!host.hidden));
            return;
        }
        if (host && window.htmx) {
            host.hidden = false;
            host.dataset.loaded = preview.dataset.issuePreview;
            preview.setAttribute("aria-expanded", "true");
            void Promise.resolve(window.htmx.ajax("GET", `/partials/subtitles/preview?source=${encodeURIComponent(preview.dataset.issuePreview)}&layout=split`, {target: host.querySelector("[data-issue-preview-content]"), swap: "innerHTML"})).catch(() => {
                const content = host.querySelector("[data-issue-preview-content]");
                if (content) { content.textContent = "Subtitle preview is unavailable. Try again."; }
                delete host.dataset.loaded;
            });
        }
        return;
    }
    if (builder && target.closest("[data-issue-ignore]")) {
        toggleBuilderIgnore(target.closest("[data-issue-ignore]"));
        return;
    }
    if (!root) { return; }
    if (target.closest("#et-warning-count, #et-error-count")) {
        const severity = target.closest("#et-error-count") ? "error" : "warning";
        root.dataset.issueFilter = root.dataset.issueFilter === severity ? "" : severity;
        ["warning", "error"].forEach((kind) => document.getElementById(`et-${kind}-count`)?.setAttribute("aria-pressed", String(root.dataset.issueFilter === kind)));
        filterTrackFiles();
        return;
    }
    const analyze = target.closest("[data-analyze-subtitles]");
    if (analyze && root.closest(".et-modal")?.contains(analyze)) {
        const state = session(root);
        if (state.plan && state.settled) {
            state.signature = null;
            // The check reads the shown files alone, and the refresh after it covers every file.
            const shown = shownFileIds(root);
            const plan = {...state.plan, entries: state.plan.entries.filter((entry) => shown.has(String(entry.media_file_id)))};
            scheduleIssueRefresh(root, plan, state.settled, true, Number(fileOfElement(analyze)?.id) || null);
        }
        return;
    }
    const ignore = target.closest("[data-issue-ignore]");
    if (ignore && root.closest(".et-modal")?.contains(ignore)) {
        const node = ignore.closest("[data-issue-id]");
        const state = session(root);
        const key = `${node.dataset.issueId}:${node.dataset.issueFingerprint || ""}`;
        if (state.ignored.has(key)) { state.ignored.delete(key); } else { state.ignored.add(key); }
        root.dispatchEvent(new Event("edit-tracks:issues-changed", {bubbles: true}));
        return;
    }
    const show = target.closest("[data-issue-show]");
    if (show && root.contains(show)) {
        const refs = JSON.parse(show.dataset.issueShow || "[]");
        const file = fileOfElement(show);
        if (!file) { return; }
        clearIssueFilter(root);
        const search = document.getElementById("et-file-search");
        if (search) { search.value = ""; }
        filterTrackFiles();
        const keys = new Set(refs.map(refKey));
        const track = file.tracks.find((candidate) => keys.has(rowKey(candidate)));
        const row = track ? revealTrack(track) : null;
        row?.classList.remove("is-issue-target");
        void row?.offsetWidth;
        row?.classList.add("is-issue-target");
        (row?.querySelector('input[data-field="language"]') ?? row?.querySelector("input"))?.focus();
    }
});

document.addEventListener("keydown", (event) => {
    if ((event.key === "Enter" || event.key === " ") && event.target instanceof Element
        && event.target.matches("#et-warning-count, #et-error-count")) {
        event.preventDefault();
        event.target.click();
    }
});

// A file drawn as the list scrolls shows its findings.
onFileDrawn((file, el) => {
    const root = document.getElementById("edit-tracks-root");
    if (root instanceof HTMLElement && sessions.has(root)) {
        paintFileRegion(root, file, el);
    }
});

export {normalizedIssues, issueGroups, replaceIssueCollection, localSafetyIssue, paintIssues, scheduleIssueRefresh, announceIssueTotals, invalidateIssueRefresh};
