import {afterEach, beforeEach, describe, expect, it, vi} from 'vitest';

vi.mock('app/csrf', () => ({postForm: vi.fn()}));
vi.mock('app/mercure-stream', () => ({
    addMercureTopicsFromUrl: vi.fn(),
    removeMercureTopics: vi.fn(),
    onMercureEvent: vi.fn(() => vi.fn()),
    onMercureOpen: vi.fn(() => vi.fn()),
}));

import {announceIssueTotals, invalidateIssueRefresh, issueGroups, localSafetyIssue, normalizedIssues, paintIssues, replaceIssueCollection, scheduleIssueRefresh} from 'app/track-editor-issues';
import {addMercureTopicsFromUrl, onMercureEvent, removeMercureTopics} from 'app/mercure-stream';
import {postForm} from 'app/csrf';
import {filterTrackFiles} from 'app/track-editor-filter';
import {settleReachesTrackList} from 'app/track-editor-state';
import {fileById} from 'app/track-editor-model';
import {fileView, mountDialog, trackView} from './support/edit-tracks-dialog.js';
import {moveVideoToWindow} from './support/player-window.js';

const ref = (order, kind = 'text', uid = null) => ({source_stream_order: order, stream_kind: kind, uid});
const issue = (identity = 'test:1:text:order:2:', fingerprint = 'first', extra = {}) => ({
    identity, evidence_fingerprint: fingerprint, code: 'forced_cue_ratio', media_file_id: 1,
    severity: 'warning', blocking: 'none', message: 'Review this subtitle.', track_refs: [ref(2)],
    sources: [{producer: 'track_check', context: ''}], actions: ['show_tracks'], ...extra,
});

function markup(finding, extra = '') {
    return `<li class="issue-region-item" data-issue-id="${finding.identity}" data-issue-fingerprint="${finding.evidence_fingerprint}" data-issue-severity="${finding.severity}">
        <button class="issue-region-show" data-issue-show='${JSON.stringify(finding.track_refs)}'>S1</button>
        <span class="issue-region-text"><span class="issue-region-message">${finding.message}</span></span>
        <span class="issue-region-actions"><button data-issue-ignore>Ignore</button></span>${extra}
    </li>`;
}

function mount() {
    document.body.innerHTML = '';
    return mountDialog([
        fileView({id: 1, tracks: [trackView({id: 2, uid: 'uid', type: 'text'})]}),
        fileView({id: 2}),
    ], {outside: `
        <input id="et-file-search"><input id="et-supported-only" type="checkbox" checked>
        <div id="edit-tracks-issue-response"></div><div id="et-selection-issues"></div>
        <details id="et-stale-issues"><div data-stale-list></div></details>
        <span id="et-affected-files-count"></span><span id="et-ignored-count"></span><span data-issue-region-announcement></span>
        <div class="et-footer-group" data-analyze-group hidden><button data-analyze-subtitles>Check subtitle content</button></div>
        <button id="et-warning-count"></button><button id="et-error-count"></button><p id="et-issue-filter-note"></p>`});
}

function replace(root, findings, producer = 'metadata') {
    replaceIssueCollection(root, producer, {issues: findings, regions: {1: findings.map((finding) => markup(finding)).join('')}});
    paintIssues(root);
}

/** A response the issue endpoint would send, as track-issues-response.php renders it. */
function respond(revision, findings = [], analysis = {}, analysisRegions = {}) {
    const json = JSON.stringify({revision, issues: findings, regions: {1: findings.map((finding) => markup(finding)).join('')}, analysis, analysis_regions: analysisRegions});
    return {ok: true, status: 200, text: async () => `<script type="application/json" data-issue-payload>${json}</script>`};
}

/** Holds each request open until the test answers it. */
function deferredRequests() {
    const requests = [];
    postForm.mockImplementation((url, fields) => new Promise((resolve) => requests.push({url, fields, resolve})));
    return requests;
}

beforeEach(() => { vi.useFakeTimers(); vi.clearAllMocks(); });
afterEach(async () => {
    document.body.replaceChildren();
    await Promise.resolve();
    vi.clearAllTimers();
    vi.useRealTimers();
    delete window.htmx;
});

describe('issue policy and presentation', () => {
    it('deduplicates source records and uses only the stronger forced finding', () => {
        const first = issue();
        const preset = {...first, sources: [{producer: 'preset', context: 'English'}]};
        expect(normalizedIssues([[first, first], [preset]])[0].sources).toHaveLength(2);
        expect(normalizedIssues([[first], [issue('strong', 'second', {code: 'forced_full_dialogue'})]]).map((finding) => finding.code)).toEqual(['forced_full_dialogue']);
    });

    it('groups shared tracks even when the findings have different priorities or references', () => {
        const groups = issueGroups([issue('one'), issue('other', 'first', {track_refs: [ref(9)]}), issue('pair', 'first', {track_refs: [ref(2), ref(3)]}), issue('bridge', 'first', {track_refs: [ref(3), ref(9)]})]);
        expect(groups).toHaveLength(1);
        expect(groups[0]).toHaveLength(4);
    });

    it('renders one warning compactly, keeps errors visible and excludes the all-skipped rollup from counts', () => {
        const root = mount();
        replace(root, [issue()]);
        expect(root.querySelector('.issue-region details[data-issue-warnings]')).toBeNull();
        expect(root.querySelector('.issue-region-panel--warning [data-issue-id]')).not.toBeNull();
        expect(root.querySelector('.et-track-issue:not([hidden])')).toBeNull();
        expect(root.dataset.warningCount).toBe('1');
        replace(root, [issue('skip', 'first', {code: 'preset_file_skipped'}), issue('rollup', 'first', {code: 'preset_all_skipped', media_file_id: null}), issue('error', 'first', {severity: 'error', blocking: 'hard'})]);
        expect(root.dataset.warningCount).toBe('1');
        expect(paintIssues(root)).toHaveLength(1);
        expect(root.querySelector('[data-issue-severity="error"]')).not.toBeNull();
        expect(document.getElementById('et-selection-issues').hidden).toBe(false);
    });

    it('ignores only the current evidence, restores it and resets dismissals on reopening', () => {
        const root = mount();
        const finding = issue();
        replace(root, [finding]);
        document.addEventListener('edit-tracks:issues-changed', refresh);
        function refresh() { paintIssues(root); }
        root.querySelector('[data-issue-ignore]').click();
        expect(root.dataset.warningCount).toBe('0');
        expect(root.querySelector('[data-issue-ignored] [data-issue-id]')).not.toBeNull();
        root.querySelector('[data-issue-ignore]').click();
        expect(root.dataset.warningCount).toBe('1');
        root.querySelector('[data-issue-ignore]').click();
        replace(root, [finding]);
        expect(root.dataset.warningCount).toBe('0');
        replace(root, [issue(finding.identity, 'changed')]);
        expect(root.dataset.warningCount).toBe('1');
        document.removeEventListener('edit-tracks:issues-changed', refresh);
        const reopened = mount();
        replace(reopened, [finding]);
        expect(reopened.dataset.warningCount).toBe('1');
    });

    it('preserves the open list and keyboard action focus when a preset adds a source', () => {
        const root = mount();
        const finding = issue();
        replace(root, [finding, issue('second')]);
        root.querySelector('.issue-region details[data-issue-warnings]').open = true;
        root.querySelector('[data-issue-show]').focus();
        replace(root, [{...finding, sources: [{producer: 'preset', context: 'English defaults'}]}], 'preset');
        expect(root.querySelector('.issue-region details[data-issue-warnings]').open).toBe(true);
        expect(document.activeElement.hasAttribute('data-issue-show')).toBe(true);
        expect(root.querySelectorAll('[data-issue-id="test:1:text:order:2:"]')).toHaveLength(1);
    });

    it('summarizes several warnings by count and track labels and marks the named rows', () => {
        const root = mount();
        root.querySelector('.et-track').insertAdjacentHTML('afterbegin', '<span class="et-track-issue" hidden></span>');
        replace(root, [issue('one', 'first', {title: 'Large forced subtitle', track_refs: [ref(2, 'text', 'uid')], track_labels: {'text:uid:uid': 'S1'}}), issue('two', 'first', {track_refs: [], track_labels: {}})]);
        expect(root.querySelector('[data-issue-summary]').textContent).toBe('2 warnings');
        expect(root.querySelector('.issue-region-tracks').textContent).toBe('S1');
        const marker = root.querySelector('.et-track-issue');
        expect(marker.hidden).toBe(false);
        expect(marker.dataset.severity).toBe('warning');
        expect(marker.dataset.tooltip).toBe('Large forced subtitle');
        replace(root, []);
        expect(marker.hidden).toBe(true);
    });

    it('updates an active severity filter and reveals the source UID through search', () => {
        const root = mount();
        document.getElementById('et-file-search').value = 'unmatched';
        replace(root, [issue('uid', 'first', {track_refs: [ref(99, 'text', 'uid')]})]);
        document.getElementById('et-warning-count').click();
        expect(fileById('1').hidden).toBe(false);
        expect(root.querySelector('.et-file[data-media-file-id="1"]')).not.toBeNull();
        replace(root, []);
        expect(fileById('1').hidden).toBe(true);
        expect(root.querySelector('.et-file[data-media-file-id="1"]')).toBeNull();
        replace(root, [issue('uid', 'first', {track_refs: [ref(99, 'text', 'uid')]})]);
        root.querySelector('[data-issue-show]').click();
        expect(document.getElementById('et-file-search').value).toBe('');
        expect(document.activeElement.dataset.field).toBe('language');
        expect(document.getElementById('et-warning-count').getAttribute('aria-pressed')).toBe('false');
    });

    it('draws a finding the browser makes with its own words when the server drew another of its kind before', () => {
        const root = mount();
        const zulu = {...localSafetyIssue(1, 'mov_cannot_hold', 'A MOV file cannot hold this edit, because it cannot hold the language \u2061Zulu\u2062.'), severity: 'warning', blocking: 'none'};
        replaceIssueCollection(root, 'metadata', {issues: [zulu], regions: {1: markup(zulu)}});
        const commentary = {...localSafetyIssue(1, 'mov_cannot_hold', 'A MOV file cannot hold this edit, because it cannot hold the Commentary flag.'), severity: 'warning', blocking: 'none'};

        paintIssues(root, [commentary]);

        expect(root.querySelector('.issue-region-message').textContent).toBe('A MOV file cannot hold this edit, because it cannot hold the Commentary flag.');
        paintIssues(root, [{...zulu, message: 'A MOV file cannot hold this edit, because it cannot hold the language Zulu.'}]);
        expect(root.querySelector('[data-issue-ignore]'), 'The line the server drew for the same words is kept.').not.toBeNull();
    });

    it('keeps an opened subtitle preview when unchanged evidence receives another finding', async () => {
        const root = mount();
        const finding = issue();
        const previewMarkup = markup(finding, '<button data-issue-preview="embedded:1:uid:uid">Preview</button><div data-issue-preview-host hidden><div data-issue-preview-content></div></div>');
        replaceIssueCollection(root, 'metadata', {issues: [finding], regions: {1: previewMarkup}});
        paintIssues(root);
        window.htmx = {ajax: vi.fn(async (method, url, options) => { options.target.textContent = 'Parsed preview'; })};
        root.querySelector('[data-issue-preview]').click();
        await Promise.resolve();
        expect(window.htmx.ajax.mock.calls[0][1]).toBe('/partials/subtitles/preview?source=embedded%3A1%3Auid%3Auid&layout=split');
        replace(root, [issue('other')], 'preset');
        expect(root.querySelector('[data-issue-preview-content]').textContent).toBe('Parsed preview');
        expect(root.querySelector('[data-issue-preview-host]').hidden).toBe(false);
        root.querySelector('[data-issue-preview]').click();
        expect(root.querySelector('[data-issue-preview-host]').hidden).toBe(true);
        root.querySelector('[data-issue-preview]').click();
        expect(root.querySelector('[data-issue-preview-host]').hidden).toBe(false);
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
    });

    it('pauses a hidden preview and asks again after a failed load', async () => {
        const root = mount();
        const finding = issue();
        replaceIssueCollection(root, 'metadata', {issues: [finding], regions: {1: markup(finding, '<button data-issue-preview="embedded:1:uid:uid">Preview</button><div data-issue-preview-host hidden><div data-issue-preview-content></div></div>')}});
        paintIssues(root);
        window.htmx = {ajax: vi.fn().mockRejectedValue(new Error('offline'))};
        root.querySelector('[data-issue-preview]').click();
        await Promise.resolve();
        await Promise.resolve();
        expect(root.querySelector('[data-issue-preview-content]').textContent).toContain('unavailable');
        const pause = vi.fn();
        window.htmx.ajax = vi.fn(async (method, url, options) => { options.target.innerHTML = '<video></video>'; options.target.querySelector('video').pause = pause; });
        root.querySelector('[data-issue-preview]').click();
        await Promise.resolve();
        expect(window.htmx.ajax).toHaveBeenCalledTimes(1);
        root.querySelector('[data-issue-preview]').click();
        expect(pause).toHaveBeenCalled();
        expect(root.querySelector('[data-issue-preview]').getAttribute('aria-expanded')).toBe('false');

        // The video of a preview is paused with it while it plays in the Picture-in-Picture window too.
        root.querySelector('[data-issue-preview]').click();
        const {view} = moveVideoToWindow(root.querySelector('[data-issue-preview-content] video'));
        root.querySelector('[data-issue-preview]').click();
        expect(pause).toHaveBeenCalledTimes(2);
        view.close();
    });

    it('shows affected builder tracks and supports ignoring and restoring its warnings', () => {
        document.body.innerHTML = `<div id="tpb-result"><input value="after" type="radio"><div id="tpb-result-body"><div class="issue-region"><details data-issue-warnings open><summary><span data-issue-summary>2 warnings</span></summary><ul class="issue-region-list">${markup(issue())}${markup(issue('second'))}</ul></details><details data-issue-ignored hidden><summary>Ignored Warnings</summary><ul data-issue-ignored-list></ul></details></div><div data-view="after"><div data-issue-track-order="2" data-issue-track-kind="text" tabindex="-1">Subtitle</div></div></div></div>`;
        document.querySelector('[data-issue-show]').click();
        expect(document.querySelector('input[value="after"]').checked).toBe(true);
        expect(document.activeElement.dataset.issueTrackOrder).toBe('2');
        document.querySelector('[data-issue-ignore]').click();
        expect(document.querySelector('[data-issue-summary]').textContent).toBe('1 warning');
        expect(document.querySelector('[data-issue-ignored]').hidden).toBe(false);
        document.querySelector('[data-issue-ignored] [data-issue-ignore]').click();
        expect(document.querySelector('[data-issue-summary]').textContent).toBe('2 warnings');
        expect(document.querySelector('[data-issue-ignored]').hidden).toBe(true);
    });

    it('announces only the latest totals after a burst of edits', async () => {
        const root = mount();
        announceIssueTotals(root, 'One warning');
        await vi.advanceTimersByTimeAsync(300);
        announceIssueTotals(root, 'Two warnings');
        await vi.advanceTimersByTimeAsync(499);
        expect(document.querySelector('[data-issue-region-announcement]').textContent).toBe('');
        await vi.advanceTimersByTimeAsync(1);
        expect(document.querySelector('[data-issue-region-announcement]').textContent).toBe('Two warnings');
    });
});

describe('issue refreshes and extraction completion', () => {
    it('rejects a metadata response invalidated by a pending preset preview', async () => {
        const root = mount();
        const requests = deferredRequests();
        scheduleIssueRefresh(root, {version: 2, entries: []}, () => paintIssues(root));
        await vi.advanceTimersByTimeAsync(200);
        invalidateIssueRefresh(root);
        root.dataset.previewDirty = '1';
        requests[0].resolve(respond(1, [issue('old')]));
        await vi.advanceTimersByTimeAsync(0);
        expect(root.querySelector('[data-issue-id]')).toBeNull();
    });
    it('rejects older responses and evaluates the final edited plan', async () => {
        const root = mount();
        const requests = deferredRequests();
        const settled = () => paintIssues(root);
        scheduleIssueRefresh(root, {version: 2, entries: [{media_file_id: 1, tracks: []}]}, settled);
        await vi.advanceTimersByTimeAsync(200);
        const finalPlan = {version: 2, entries: [{media_file_id: 1, tracks: [{language_edit: 'ja'}]}]};
        scheduleIssueRefresh(root, finalPlan, settled);
        await vi.advanceTimersByTimeAsync(200);
        expect(JSON.parse(requests[1].fields.issue_request).plan).toEqual(finalPlan);
        requests[1].resolve(respond(2, [issue('current')]));
        await vi.advanceTimersByTimeAsync(0);
        requests[0].resolve(respond(1, [issue('old')]));
        await vi.advanceTimersByTimeAsync(0);
        expect(root.querySelector('[data-issue-id]').dataset.issueId).toBe('current');
    });

    it('keeps the current findings on screen while a refresh is pending', async () => {
        const root = mount();
        replace(root, [issue()]);
        const requests = deferredRequests();
        scheduleIssueRefresh(root, {version: 2, entries: [{media_file_id: 1, tracks: []}]}, () => paintIssues(root));
        paintIssues(root);
        await vi.advanceTimersByTimeAsync(200);
        expect(requests).toHaveLength(1);
        expect(root.querySelector('[data-issue-id]').dataset.issueId).toBe('test:1:text:order:2:');
        requests[0].resolve(respond(1, []));
        await vi.advanceTimersByTimeAsync(0);
        expect(root.querySelector('[data-issue-id]')).toBeNull();
    });

    it('lets the immediate safety check own hard refusals over an older server copy', () => {
        const root = mount();
        replace(root, [issue('last_audio_removed:1::', 'first', {code: 'last_audio_removed', severity: 'error', blocking: 'hard', track_refs: []})]);
        expect(paintIssues(root, [])).toHaveLength(0);
        expect(root.dataset.errorCount).toBe('0');
    });

    it('keeps failed checks stale and counts one availability warning', async () => {
        const root = mount();
        replace(root, [issue()]);
        postForm.mockRejectedValue(new Error('offline'));
        scheduleIssueRefresh(root, {entries: []}, () => paintIssues(root));
        await vi.advanceTimersByTimeAsync(200);
        expect(root.dataset.warningCount).toBe('1');
        expect(document.getElementById('et-stale-issues').textContent).toContain('Review this subtitle');
        expect(document.getElementById('et-selection-issues').textContent).toContain('unavailable');
        expect(root.querySelector('[data-issue-id]')).toBeNull();
    });

    it('limits explicit analysis to the clicked file and waits for its matching completion fingerprint', async () => {
        const root = mount();
        root.querySelector('[data-analysis-region]').innerHTML = '<button data-analyze-subtitles>Check subtitle content</button>';
        const calls = [];
        postForm.mockImplementation(async (url, fields) => {
            const request = JSON.parse(fields.issue_request);
            calls.push({url, request});
            return respond(request.revision, [], {1: [{state: 'Pending', cache_key: 'source-key', mercure_url: 'http://hub/topic'}]});
        });
        const plan = {version: 2, entries: []};
        scheduleIssueRefresh(root, plan, () => paintIssues(root));
        await vi.advanceTimersByTimeAsync(200);
        root.querySelector('[data-analyze-subtitles]').click();
        await vi.advanceTimersByTimeAsync(200);
        expect(calls[1].url).toContain('/analyze');
        expect(calls[1].request.analyze_file_id).toBe(1);
        expect(addMercureTopicsFromUrl).toHaveBeenCalledWith('track-issues:1', 'http://hub/topic');
        const completion = onMercureEvent.mock.calls.at(-1)[1];
        completion({data: {media_file_id: 1, cache_key: 'old'}});
        await vi.advanceTimersByTimeAsync(200);
        expect(calls).toHaveLength(2);
        completion({data: {media_file_id: 1, cache_key: 'source-key'}});
        await vi.advanceTimersByTimeAsync(200);
        expect(calls).toHaveLength(3);
        root.remove();
        await Promise.resolve();
        expect(removeMercureTopics).toHaveBeenCalledWith('track-issues:1');
        expect(onMercureEvent.mock.results.at(-1).value).toHaveBeenCalled();
    });

    it('leaves hidden files out of a content check, keeps their findings, and then refreshes every file', async () => {
        const root = mount();
        const hidden = issue('hidden:2', 'first', {media_file_id: 2});
        const shown = issue('shown:1');
        replace(root, [shown, hidden]);
        fileById('2').hidden = true;
        const whole = {version: 2, entries: [{media_file_id: 1, tracks: []}, {media_file_id: 2, tracks: []}]};
        const calls = [];
        const totals = [];
        postForm.mockImplementation(async (url, fields) => {
            const request = JSON.parse(fields.issue_request);
            calls.push({url, files: request.plan.entries.map((entry) => entry.media_file_id), analyze: request.analyze_file_id});
            return respond(request.revision, request.plan.entries.length === 1 ? [shown] : [shown, hidden]);
        });
        const settled = () => {
            paintIssues(root);
            totals.push(root.dataset.warningCount);
            scheduleIssueRefresh(root, whole, settled);
        };
        scheduleIssueRefresh(root, whole, settled);
        await vi.advanceTimersByTimeAsync(200);
        calls.length = totals.length = 0;

        document.querySelector('[data-analyze-group] button').click();
        // A filter that changes right after the press asks for a refresh of every file.
        await vi.advanceTimersByTimeAsync(0);
        scheduleIssueRefresh(root, whole, settled);
        await vi.advanceTimersByTimeAsync(200);

        expect(calls).toEqual([
            {url: '/partials/ctx-dialog/edit-tracks/analyze', files: [1], analyze: null},
            {url: '/partials/ctx-dialog/edit-tracks/issues', files: [1, 2], analyze: null},
        ]);
        expect(totals).not.toContain('1');
        expect(root.dataset.warningCount).toBe('2');
    });

    it('asks again after a failure only when an edit does', async () => {
        const root = mount();
        postForm.mockRejectedValue(new Error('offline'));
        const plan = {entries: []};
        const settled = () => { paintIssues(root); scheduleIssueRefresh(root, plan, settled); };
        settled();
        await vi.advanceTimersByTimeAsync(2000);
        expect(postForm).toHaveBeenCalledOnce();
        settled();
        await vi.advanceTimersByTimeAsync(2000);
        expect(postForm).toHaveBeenCalledTimes(2);
    });

    it('keeps diagnostic and preview swaps outside track remounting', () => {
        const root = mount();
        for (const target of [root.querySelector('[data-analysis-region]'), root.querySelector('.et-file-callouts'), document.getElementById('edit-tracks-issue-response')]) {
            expect(settleReachesTrackList({target})).toBe(false);
        }
    });
});

describe('subtitle content footer visibility', () => {
    it('follows startable tracks among shown files', () => {
        const root = mount();
        const group = document.querySelector('[data-analyze-group]');
        const file = fileById('1');
        for (const state of ['Ready', 'Pending', 'Unavailable']) {
            file.analysis = [{state}];
            filterTrackFiles();
            expect(group.hidden).toBe(true);
        }
        for (const state of ['Not analyzed', 'Failed']) {
            file.analysis = [{state}];
            filterTrackFiles();
            expect(group.hidden).toBe(false);
            document.getElementById('et-file-search').value = 'no match';
            filterTrackFiles();
            expect(group.hidden).toBe(true);
            document.getElementById('et-file-search').value = '';
            filterTrackFiles();
            expect(group.hidden).toBe(false);
            file.supported = false;
            filterTrackFiles();
            expect(group.hidden).toBe(true);
            document.getElementById('et-supported-only').checked = false;
            filterTrackFiles();
            expect(group.hidden).toBe(false);
            file.supported = true;
            document.getElementById('et-supported-only').checked = true;
        }
        file.issueErrors = 0;
        root.dataset.issueFilter = 'error';
        filterTrackFiles();
        expect(group.hidden).toBe(true);
        file.issueErrors = 1;
        filterTrackFiles();
        expect(group.hidden).toBe(false);
    });

    it('updates after responses and matching Mercure completion', async () => {
        const root = mount();
        const group = document.querySelector('[data-analyze-group]');
        let state = 'Not analyzed';
        postForm.mockImplementation(async (url, fields) => respond(JSON.parse(fields.issue_request).revision, [],
            {1: [{state, cache_key: 'source-key', mercure_url: 'http://hub/topic'}]},
            {1: `<span data-analysis-state="${state}"></span>`}));
        const plan = {version: 2, entries: []};
        scheduleIssueRefresh(root, plan, () => paintIssues(root));
        await vi.advanceTimersByTimeAsync(200);
        expect(group.hidden).toBe(false);
        state = 'Pending';
        group.querySelector('button').click();
        await vi.advanceTimersByTimeAsync(200);
        expect(group.hidden).toBe(true);
        expect(JSON.parse(postForm.mock.calls.at(-1)[1].issue_request).analyze_file_id).toBeNull();
        const completion = onMercureEvent.mock.calls.at(-1)[1];
        state = 'Failed';
        completion({data: {media_file_id: 1, cache_key: 'old'}});
        await vi.advanceTimersByTimeAsync(200);
        expect(group.hidden).toBe(true);
        completion({data: {media_file_id: 1, cache_key: 'source-key'}});
        await vi.advanceTimersByTimeAsync(200);
        expect(group.hidden).toBe(false);
    });
});
