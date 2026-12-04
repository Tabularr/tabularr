import {afterEach, describe, expect, it, vi} from 'vitest';
import {createLogFollower} from 'app/log-tail';

let follower;
afterEach(() => {
    follower?.dispose();
    follower = null;
    vi.useRealTimers();
    vi.restoreAllMocks();
    delete globalThis.fetch;
});

function response(data) {
    return {ok: true, status: 200, json: async () => ({data})};
}

describe('shared log follower', () => {
    it('catches up by offset and carries file identity to subsequent reads', async () => {
        vi.useFakeTimers();
        const chunks = [];
        globalThis.fetch = vi.fn()
            .mockResolvedValueOnce(response({chunk: 'one\n', nextOffset: 4, identity: 'file-a', truncated: true}))
            .mockResolvedValueOnce(response({chunk: 'two\n', nextOffset: 8, identity: 'file-a', truncated: false}));
        follower = createLogFollower({
            url: (offset, identity) => `/tail?offset=${offset}&identity=${identity}`,
            active: () => true, chunk: (data) => chunks.push(data.chunk),
        });
        await follower.tick();
        expect(globalThis.fetch.mock.calls.map(([url]) => url)).toEqual([
            '/tail?offset=-1&identity=', '/tail?offset=4&identity=file-a',
        ]);
        expect(chunks).toEqual(['one\n', 'two\n']);
    });

    it('ignores a stale file response after the source changes', async () => {
        vi.useFakeTimers();
        let resolveOld;
        const chunks = [];
        globalThis.fetch = vi.fn()
            .mockImplementationOnce(() => new Promise((resolve) => { resolveOld = resolve; }))
            .mockResolvedValueOnce(response({chunk: 'new\n', nextOffset: 4}));
        follower = createLogFollower({url: () => '/tail', active: () => true, chunk: (data) => chunks.push(data.chunk)});
        const oldTick = follower.tick();
        follower.reset();
        await follower.tick();
        resolveOld(response({chunk: 'old\n', nextOffset: 90}));
        await oldTick;
        expect(chunks).toEqual(['new\n']);
    });

    it('backs off after failures and releases timers and listeners on disposal', async () => {
        vi.useFakeTimers();
        const error = vi.fn();
        globalThis.fetch = vi.fn().mockRejectedValue(new Error('offline'));
        follower = createLogFollower({url: () => '/tail', active: () => true, chunk: vi.fn(), error});
        await follower.tick();
        await follower.tick();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
        await vi.advanceTimersByTimeAsync(2000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        await vi.advanceTimersByTimeAsync(2000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        follower.dispose();
        await vi.advanceTimersByTimeAsync(30000);
        expect(globalThis.fetch).toHaveBeenCalledTimes(2);
        expect(error).toHaveBeenCalledTimes(2);
    });

    it('suspends reads in a hidden tab and catches up when visible', async () => {
        vi.useFakeTimers();
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(true);
        globalThis.fetch = vi.fn().mockResolvedValue(response({chunk: '', nextOffset: 0}));
        follower = createLogFollower({url: () => '/tail', active: () => true, chunk: vi.fn()});
        await follower.tick();
        expect(globalThis.fetch).not.toHaveBeenCalled();
        vi.spyOn(document, 'hidden', 'get').mockReturnValue(false);
        document.dispatchEvent(new Event('visibilitychange'));
        await Promise.resolve();
        expect(globalThis.fetch).toHaveBeenCalledTimes(1);
    });
});
