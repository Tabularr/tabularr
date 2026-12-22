import {afterEach, describe, expect, it, vi} from 'vitest';
import {lineAge, mergeByTime, mountTaskLog} from 'app/task-log';
import {taskLogLine} from 'app/log-lines';
import {installActionDelegation} from 'app/actions';

installActionDelegation();

const record = (job, seq, text) => `[INFO] 2026-09-30 10:00:00.123 -07:00: [job=${job} pid=42 seq=${seq}] ${text}`;

afterEach(async () => {
    document.body.replaceChildren();
    await Promise.resolve();
    vi.clearAllTimers();
    vi.useRealTimers();
    vi.restoreAllMocks();
    delete globalThis.fetch;
});

function render(saved = '', live = true, anchor = 'task-log-modal-anchor') {
    document.body.innerHTML = `<div id="${anchor}"><div id="task-log-modal" data-job-id="7" data-finalized-line="[TaskWorkerService] Task log finalized." data-tail-url="${live ? '/ui/tasks/7/log-tail' : ''}">
        <span id="task-log-status"></span><span id="task-log-progress"></span><button id="task-log-follow">Pause updates</button>
        <label><input type="checkbox" id="task-log-times" checked></label><label><input type="checkbox" id="task-log-detail"></label>
        <button id="task-log-bottom" hidden>Jump to end</button><textarea id="task-log-saved" hidden></textarea>
        <div id="task-log-modal-body"></div>
    </div></div>`;
    document.getElementById('task-log-saved').value = saved;
}

/** The lines the pane shows, as text. */
function shown() {
    return [...document.getElementById('task-log-modal-body').children].map((line) => line.textContent).join('\n');
}

function answer(data) {
    return {ok: true, status: 200, json: async () => ({data: {nextOffset: 20, truncated: false, ...data}})};
}

async function settled() {
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
    }
}

describe('task log viewer', () => {
    it.each(['task-log-modal-anchor', 'task-monitor-stack-anchor'])('uses saved and live output from %s without duplicates or other jobs', async (anchor) => {
        vi.useFakeTimers();
        render(record(7, 1, 'saved file'), true, anchor);
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: [record(7, 1, 'saved file'), record(8, 1, 'another job'), record(7, 2, 'current file')].join('\n') + '\n'}));
        mountTaskLog();
        await settled();
        const text = shown();
        expect(text.match(/saved file/g)).toHaveLength(1);
        expect(text).toContain('current file');
        expect(text).not.toContain('another job');
        expect(text).not.toContain('[job=');
        mountTaskLog();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });

    it('keeps completed and per-file viewers static', async () => {
        render(record(7, 1, 'complete'), false);
        globalThis.fetch = vi.fn();
        mountTaskLog();
        await settled();
        expect(globalThis.fetch).not.toHaveBeenCalled();
        expect(shown()).toContain('complete');
        expect(shown()).not.toContain('[job=');
    });

    it('waits for a complete line across read boundaries', async () => {
        vi.useFakeTimers();
        render();
        const line = record(7, 1, 'split line');
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(answer({chunk: line.slice(0, 35), nextOffset: 35}))
            .mockResolvedValueOnce(answer({chunk: line.slice(35) + '\n', nextOffset: line.length + 1}));
        mountTaskLog();
        await settled();
        expect(shown()).not.toContain('split line');
        await vi.advanceTimersByTimeAsync(2000);
        expect(shown()).toContain('split line');
    });

    it('pauses requests and stops following after a modal is removed', async () => {
        vi.useFakeTimers();
        render();
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: ''}));
        mountTaskLog();
        await settled();
        document.getElementById('task-log-follow').click();
        await vi.advanceTimersByTimeAsync(10000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        document.getElementById('task-log-follow').click();
        await settled();
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        document.getElementById('task-log-modal').remove();
        await settled();
        await vi.advanceTimersByTimeAsync(10000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
    });

    it('drains terminal output before loading saved logs and retains uncaptured live lines', async () => {
        vi.useFakeTimers();
        render(record(7, 1, 'saved file'));
        globalThis.fetch = vi.fn((url) => Promise.resolve(String(url).includes('saved=1')
            ? answer({saved: record(7, 1, 'saved file') + '\n' + record(7, 2, 'final saved')})
            : answer({chunk: record(7, 2, 'final saved') + '\n' + record(7, 3, 'file channel only') + '\n', terminal: true, workerStopped: true})));
        mountTaskLog();
        await settled();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(4000);
        const text = shown();
        expect(text.match(/final saved/g)).toHaveLength(1);
        expect(text).toContain('file channel only');
        expect(document.getElementById('task-log-status').textContent).toBe('Task finished');
        const requests = globalThis.fetch.mock.calls.length;
        await vi.advanceTimersByTimeAsync(10000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(requests);
    });

    it('retains saved output across rotation and accepts new records once', async () => {
        vi.useFakeTimers();
        render(record(7, 1, 'saved file'));
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(answer({chunk: record(7, 2, 'live file') + '\n'}))
            .mockResolvedValueOnce(answer({reset: true, chunk: record(7, 2, 'live file') + '\n' + record(7, 3, 'after rotation') + '\n'}));
        mountTaskLog();
        await settled();
        await vi.advanceTimersByTimeAsync(2000);
        const text = shown();
        expect(text).toContain('saved file');
        expect(text.match(/live file/g)).toHaveLength(1);
        expect(text).toContain('after rotation');
    });

    it('waits for the worker flush when lifecycle becomes terminal first', async () => {
        vi.useFakeTimers();
        render();
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(answer({chunk: record(7, 1, 'last file') + '\n', terminal: true, workerStopped: false}))
            .mockResolvedValueOnce(answer({chunk: '', terminal: true, workerStopped: false}))
            .mockResolvedValueOnce(answer({chunk: record(7, 2, '[TaskWorkerService] Task log finalized.') + '\n', terminal: true, workerStopped: false}))
            .mockResolvedValueOnce(answer({saved: record(7, 1, 'last file')}));
        mountTaskLog();
        await settled();
        await vi.advanceTimersByTimeAsync(2000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(2000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(4);
        expect(document.getElementById('task-log-status').textContent).toBe('Task finished');
        expect(shown()).not.toContain('Task log finalized');
    });

    it('preserves the scroll position while reading older output', async () => {
        vi.useFakeTimers();
        render();
        const body = document.getElementById('task-log-modal-body');
        Object.defineProperty(body, 'scrollHeight', {value: 2000, configurable: true});
        Object.defineProperty(body, 'clientHeight', {value: 300, configurable: true});
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: record(7, 1, 'live file') + '\n'}));
        mountTaskLog();
        body.scrollTop = 100;
        body.dispatchEvent(new Event('scroll'));
        await settled();
        expect(body.scrollTop).toBe(100);
        expect(document.getElementById('task-log-bottom').hidden).toBe(false);
        document.getElementById('task-log-bottom').click();
        expect(body.scrollTop).toBe(2000);
    });
});

describe('task log pane', () => {
    it('places a live-only record by its time rather than after the saved log', () => {
        const at = (second, text) => ({text: `[INFO] 2026-09-30 10:00:0${second}.000 -07:00: ${text}`, level: 'INFO'});
        const merged = mergeByTime([{text: '=== Task Job #7 ===', level: 'INFO'}, at(1, 'one'), at(3, 'three'), at(5, 'five')], [at(3, 'three live'), at(4, 'four'), at(9, 'nine')]);
        expect(merged.map((line) => line.text.replace(/^.*: /, ''))).toEqual(['=== Task Job #7 ===', 'one', 'three', 'three live', 'four', 'five', 'nine']);
    });

    it('hides timestamps behind the switch and copies what it shows', async () => {
        render(record(7, 1, 'saved file'));
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: ''}));
        mountTaskLog();
        const pane = document.getElementById('task-log-modal-body');
        expect(pane.querySelector('.log-pane-time').textContent).toBe('2026-09-30 10:00:00.123 -07:00: ');
        expect(pane.classList.contains('log-pane--no-times')).toBe(false);
        const times = document.getElementById('task-log-times');
        times.checked = false;
        times.dispatchEvent(new Event('change'));
        expect(pane.classList.contains('log-pane--no-times')).toBe(true);
        const writeText = vi.fn().mockResolvedValue(undefined);
        Object.defineProperty(navigator, 'clipboard', {value: {writeText}, configurable: true});
        Object.defineProperty(window, 'isSecureContext', {value: true, configurable: true});
        const copy = document.createElement('button');
        copy.dataset.action = 'task-log.copy';
        document.getElementById('task-log-modal').appendChild(copy);
        copy.click();
        expect(writeText).toHaveBeenCalledWith('[INFO] saved file');
    });

    it('reads the frame lines at info whatever the record above them', () => {
        const warning = (text) => `[WARNING] 2026-09-30 10:00:00.123 -07:00: [job=7 pid=42 seq=1] ${text}`;
        render([
            '--- output ---', warning('careful'), '  detail', '', '-'.repeat(74), 'File: /media/a.mkv', '-'.repeat(74),
            warning('again'), '', '(per-file log no longer available)', '--- end output ---',
        ].join('\n'), false);
        mountTaskLog();
        expect([...document.querySelectorAll('#task-log-modal-body .log-pane-line')].map((line) => line.dataset.level))
            .toEqual(['INFO', 'WARNING', 'WARNING', 'INFO', 'INFO', 'INFO', 'INFO', 'WARNING', 'INFO', 'INFO', 'INFO']);
    });

    it('keeps every line of a finished log', () => {
        render(Array.from({length: 2500}, (_, index) => record(7, index + 1, `line ${index}`)).join('\n'), false);
        mountTaskLog();
        expect(document.querySelectorAll('#task-log-modal-body .log-pane-line')).toHaveLength(2500);
    });

    it('shows the waiting notice until the first live line', async () => {
        vi.useFakeTimers();
        render('(waiting for task output)');
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: record(7, 1, 'first') + '\n'}));
        mountTaskLog();
        expect(document.querySelector('#task-log-modal-body .log-pane-notice').textContent).toBe('(waiting for task output)');
        await settled();
        expect(document.querySelector('#task-log-modal-body .log-pane-notice')).toBeNull();
        expect(shown()).toContain('first');
    });
});

describe('live detail and status', () => {
    it('asks for debug lines only while the switch is on', async () => {
        vi.useFakeTimers();
        render();
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: ''}));
        mountTaskLog();
        await settled();
        document.getElementById('task-log-detail').checked = true;
        await vi.advanceTimersByTimeAsync(2000);
        document.getElementById('task-log-detail').checked = false;
        await vi.advanceTimersByTimeAsync(2000);
        const urls = globalThis.fetch.mock.calls.map((call) => String(call[0]));
        expect(urls.map((url) => url.includes('&detail=1'))).toEqual([false, true, false]);
    });

    it('reads the saved log as soon as the run has removed its live file', async () => {
        vi.useFakeTimers();
        render(record(7, 1, 'saved file'));
        globalThis.fetch = vi.fn((url) => Promise.resolve(String(url).includes('saved=1')
            ? answer({saved: record(7, 1, 'saved file') + '\n' + record(7, 2, 'last word')})
            : answer({chunk: '', terminal: true, workerStopped: false, ended: true})));
        mountTaskLog();
        await settled();
        await vi.advanceTimersByTimeAsync(10);
        expect(document.getElementById('task-log-status').textContent).toBe('Task finished');
        expect(shown()).toContain('last word');
        expect(document.getElementById('task-log-detail').disabled).toBe(true);
    });

    /** With detail on, a debug line released the header into the live file before the saved log held it. */
    it('keeps one copy of a header the saved log also holds', async () => {
        vi.useFakeTimers();
        render();
        const at = (seq, second, level, text) => `[${level}] 2026-09-30 10:00:0${second}.000 -07:00: [job=7 pid=42 seq=${seq}] ${text}`;
        globalThis.fetch = vi.fn((url) => Promise.resolve(String(url).includes('saved=1')
            ? answer({saved: [at(1, 1, 'INFO', 'File (1/1): a.mkv'), at(3, 2, 'INFO', 'Removed 1 subtitle track')].join('\n')})
            : answer({chunk: [at(1, 1, 'INFO', 'File (1/1): a.mkv'), at(2, 1, 'DEBUG', 'probing')].join('\n') + '\n', terminal: true, ended: true})));
        mountTaskLog();
        await settled();
        await vi.advanceTimersByTimeAsync(10);
        expect(shown().match(/File \(1\/1\)/g)).toHaveLength(1);
        expect(shown()).toContain('probing');
    });

    it('keeps a live-only line whose words repeat a saved one', async () => {
        vi.useFakeTimers();
        render();
        const at = (seq, second, text) => `[INFO] 2026-09-30 10:00:0${second}.000 -07:00: [job=7 pid=${seq} seq=1] ${text}`;
        globalThis.fetch = vi.fn((url) => Promise.resolve(String(url).includes('saved=1')
            ? answer({saved: at(42, 2, 'Waiting for the file lock')})
            : answer({chunk: at(43, 1, 'Waiting for the file lock') + '\n', terminal: true, ended: true})));
        mountTaskLog();
        await settled();
        await vi.advanceTimersByTimeAsync(10);
        expect(shown().match(/Waiting for the file lock/g)).toHaveLength(2);
    });

    it('shows the progress line and how long ago the run last showed it was working', async () => {
        vi.useFakeTimers();
        render();
        globalThis.fetch = vi.fn().mockResolvedValue(answer({chunk: '', progress: 'Processing file 3/57: a.mkv', lastActiveAge: 125}));
        mountTaskLog();
        await settled();
        expect(document.getElementById('task-log-progress').textContent).toBe('Processing file 3/57: a.mkv Last active 2 min ago');
    });

    it('says an age in its largest whole unit', () => {
        expect([lineAge(4), lineAge(59), lineAge(60), lineAge(3599), lineAge(7300)]).toEqual(['4 s', '59 s', '1 min', '59 min', '2 h']);
    });
});

describe('task record identity', () => {
    it('does not interpret an identity inside the message as attribution', () => {
        expect(taskLogLine('[INFO] time: message [job=8 pid=42 seq=1]').job).toBe('');
        expect(taskLogLine('[INFO] 2026-09-30 10:00:00.123 -07:00: message: [job=8 pid=42 seq=1] content').job).toBe('');
    });
});
