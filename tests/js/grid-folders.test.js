import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/tree-view", () => ({navigateToFolderPath: vi.fn(), showFolderTitle: vi.fn()}));
vi.mock("app/state", () => ({appState: {selectMode: false}}));
vi.mock("app/media-grid", () => ({onMediaGrid: vi.fn(), rowFocusKey: (/** @type {any} */ row) => (row.kind === "folder" ? "path:" : "") + row.id}));
const trees = new Map();
vi.mock("app/grid-tree", () => ({treeFor: (/** @type {any} */ grid) => trees.get(grid) || null}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/toast", () => ({toast: {error: vi.fn(), info: vi.fn()}}));
vi.mock("app/row-focus", () => {
    let key = "";
    return {getFocusedKey: () => key, focusRowKey: vi.fn((/** @type {string} */ next) => { key = next; })};
});

const {navigateToFolderPath, showFolderTitle} = await import("app/tree-view");
const {appState} = await import("app/state");
const {onMediaGrid} = await import("app/media-grid");
const {focusRowKey, getFocusedKey} = await import("app/row-focus");
const {requestJson} = await import("app/json-request");
const {toast} = await import("app/toast");
const {
    FOLDER_CLICK_DELAY_MS, collapseAllFolders, expandAllFolders, foldersCollapsed, initGridFolders, resetFolderChoiceForTests, wireFolders,
} = await import("../../web/assets/js/app/grid-folders.js");

/**
 * A grid with the surface the folder rows use: its events, and a set of collapsed folders.
 */
function fakeGrid() {
    /** @type {Map<string, Set<(detail: any) => void>>} */
    const handlers = new Map();
    const collapsed = new Set();
    const controller = new AbortController();
    return {
        collapsed,
        signal: controller.signal,
        destroy: () => controller.abort(),
        on(/** @type {string} */ type, /** @type {(detail: any) => void} */ handler) {
            const set = handlers.get(type) || new Set();
            set.add(handler);
            handlers.set(type, set);
            return () => set.delete(handler);
        },
        isCollapsed: (/** @type {string} */ id) => collapsed.has(id),
        collapse: vi.fn((/** @type {string} */ id) => collapsed.add(id) && true),
        expand: vi.fn((/** @type {string} */ id) => collapsed.delete(id)),
        /**
         * Sends an event the way the grid does, and says whether a handler took it.
         *
         * @param {string} type
         * @param {{act?: object | null, kind?: string, detail?: number, ctrlKey?: boolean, id?: string, path?: string}} [options]
         */
        emit(type, {act = null, kind = "folder", detail = 1, ctrlKey = false, id = "/media/tv/Show", path = id} = {}) {
            let prevented = false;
            const event = {
                type, index: 0, columnKey: null, act,
                row: {id, kind, attrs: {path, file_count: 4}, cells: []},
                event: {detail, ctrlKey, shiftKey: false, metaKey: false},
                preventDefault() {
                    prevented = true;
                },
            };
            for (const handler of handlers.get(type) || []) {
                handler(event);
            }
            return prevented;
        },
    };
}

beforeEach(() => {
    vi.useFakeTimers();
    vi.mocked(navigateToFolderPath).mockReset();
    vi.mocked(showFolderTitle).mockReset();
    appState.selectMode = false;
    document.body.innerHTML = "<section id=\"media-table-wrapper\" data-tree-double-click-navigate=\"1\"></section>";
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = "";
});

describe("grid folder rows", () => {
    it("opens nothing for a folder whose name is not UTF-8, whose path the row cannot hold", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        const odd = {id: "bytes:%2Fmedia%2FShow%20%E9", path: ""};

        grid.emit("click", odd);
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS);
        grid.emit("dblclick", odd);

        expect(showFolderTitle).not.toHaveBeenCalled();
        expect(navigateToFolderPath).not.toHaveBeenCalled();
        grid.destroy();
    });

    it("collapses and expands a folder from its chevron and takes the click", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        expect(grid.emit("click", {act: {toggle: true}})).toBe(true);
        expect(grid.collapse).toHaveBeenCalledWith("/media/tv/Show");
        expect(grid.emit("click", {act: {toggle: true}})).toBe(true);
        expect(grid.expand).toHaveBeenCalledWith("/media/tv/Show");
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS * 2);
        expect(showFolderTitle).not.toHaveBeenCalled();
    });

    it("shows the folder's title a moment after a plain click, and not after a double click", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        expect(grid.emit("click")).toBe(false);
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS);
        expect(showFolderTitle).toHaveBeenCalledWith("/media/tv/Show", expect.any(Function));

        vi.mocked(showFolderTitle).mockReset();
        grid.emit("click");
        expect(grid.emit("click", {detail: 2})).toBe(true);
        expect(grid.emit("dblclick")).toBe(true);
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS * 2);
        expect(showFolderTitle).not.toHaveBeenCalled();
        expect(navigateToFolderPath).toHaveBeenCalledWith("/media/tv/Show");
    });

    it("leaves a modified click, a select mode click, a crumb and a file row to others", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        expect(grid.emit("click", {ctrlKey: true})).toBe(false);
        expect(grid.emit("click", {act: {path: "/media/tv"}})).toBe(false);
        expect(grid.emit("click", {kind: "file"})).toBe(false);
        expect(grid.emit("dblclick", {kind: "file"})).toBe(false);
        appState.selectMode = true;
        expect(grid.emit("click")).toBe(false);
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS * 2);
        expect(showFolderTitle).not.toHaveBeenCalled();
    });

    it("collapses on a double click rather than opening when the setting is off", () => {
        document.querySelector("#media-table-wrapper")?.setAttribute("data-tree-double-click-navigate", "0");
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        grid.emit("dblclick");
        expect(navigateToFolderPath).not.toHaveBeenCalled();
        expect(grid.isCollapsed("/media/tv/Show")).toBe(true);
    });

    it("never opens the folder from a double click on its chevron", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        expect(grid.emit("dblclick", {act: {toggle: true}})).toBe(false);
        expect(navigateToFolderPath).not.toHaveBeenCalled();
    });

    it("puts the folder row's focus back once the side panel has changed", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        focusRowKey("path:/media/tv/Show");
        grid.emit("click");
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS);
        const hold = vi.mocked(showFolderTitle).mock.calls[0][1];
        const restore = /** @type {() => () => void} */ (hold)();
        // The panel drops the focus, and the hold puts it back.
        focusRowKey("");
        restore();
        expect(getFocusedKey()).toBe("path:/media/tv/Show");
    });

    it("opens and closes a tree view folder through the tree, which fetches what it needs", () => {
        const grid = fakeGrid();
        const tree = {toggle: vi.fn(() => true)};
        trees.set(grid, tree);
        wireFolders(/** @type {any} */ (grid));
        expect(grid.emit("click", {act: {toggle: true}})).toBe(true);
        expect(tree.toggle).toHaveBeenCalledWith("/media/tv/Show");
        expect(grid.collapse).not.toHaveBeenCalled();
        trees.delete(grid);
    });

    it("binds itself to every grid the page builds, once", () => {
        initGridFolders();
        initGridFolders();
        expect(onMediaGrid).toHaveBeenCalledTimes(1);
        expect(onMediaGrid).toHaveBeenCalledWith(wireFolders);
    });

    it("drops a click still waiting when its grid goes", () => {
        const grid = fakeGrid();
        wireFolders(/** @type {any} */ (grid));
        grid.emit("click");
        grid.destroy();
        vi.advanceTimersByTime(FOLDER_CLICK_DELAY_MS * 2);
        expect(showFolderTitle).not.toHaveBeenCalled();
    });
});

describe("Collapse All and Expand All in Folder view", () => {
    /**
     * A Folder view grid with what Collapse All and Expand All use: its query, its held rows,
     * the handlers of its arriving rows, and the two changes the grid makes.
     *
     * @param {any[]} [held] the rows of the grid's first block
     */
    function folderGrid(held = []) {
        const grid = fakeGrid();
        /** @type {Array<(rows: any[]) => void>} */
        const rowHandlers = [];
        return Object.assign(grid, {
            listMode: false,
            shell: {dataset: {view: "folder"}},
            params: new URLSearchParams("view=folder&library_ids=4&page=3&known_total_rows=99&sort=filename"),
            totalRows: 10,
            blocks: {held: () => [[1, held]]},
            onRows: (/** @type {(rows: any[]) => void} */ handler) => {
                rowHandlers.push(handler);
                return () => {};
            },
            arrive: (/** @type {any[]} */ rows) => rowHandlers.forEach((handler) => handler(rows)),
            collapseFolders: vi.fn((/** @type {any[]} */ runs) => runs.length),
            expandFolders: vi.fn(() => 0),
        });
    }

    /** @param {Array<[string, number]>} folders */
    const outline = (folders) => Promise.resolve({ok: true, status: 200, message: "", data: {ok: true, data: {sort_pending: false, folders}}});

    beforeEach(() => {
        vi.useRealTimers();
        resetFolderChoiceForTests();
        vi.mocked(requestJson).mockReset();
        vi.mocked(toast.error).mockReset();
        vi.mocked(toast.info).mockReset();
    });

    it("asks for every folder's place in one request and hides the files of each folder that has any", async () => {
        const grid = folderGrid();
        vi.mocked(requestJson).mockImplementation(() => outline([["/a", 2], ["/b", 0], ["/c", 3]]));

        expect(await collapseAllFolders(/** @type {any} */ (grid))).toBe(true);

        const url = new URL(String(vi.mocked(requestJson).mock.calls[0][0]), "http://x");
        expect(url.pathname).toBe("/ui/media/folders");
        expect(url.searchParams.get("library_ids")).toBe("4");
        expect(url.searchParams.has("page")).toBe(false);
        expect(url.searchParams.has("known_total_rows")).toBe(false);
        expect(grid.collapseFolders).toHaveBeenCalledExactlyOnceWith([["/a", 1, 2], ["/c", 5, 3]]);
        expect(foldersCollapsed()).toBe(true);
    });

    it("keeps the choice for the next grid, with the folders the reader expanded since", async () => {
        const grid = folderGrid();
        wireFolders(/** @type {any} */ (grid));
        vi.mocked(requestJson).mockImplementation(() => outline([["/a", 2], ["/c", 3]]));
        await collapseAllFolders(/** @type {any} */ (grid));
        grid.collapsed.add("/a");
        grid.emit("click", {act: {toggle: true}, id: "/a"});

        const next = folderGrid();
        wireFolders(/** @type {any} */ (next));
        await vi.waitFor(() => expect(next.collapseFolders).toHaveBeenCalled());

        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(next.collapseFolders).toHaveBeenCalledExactlyOnceWith([["/c", 4, 3]]);
    });

    it("lists the folders again when the row count of a collapsed view changes", async () => {
        vi.mocked(requestJson).mockImplementation(() => outline([["/a", 2]]));
        await collapseAllFolders(/** @type {any} */ (folderGrid()));
        const grid = folderGrid();
        wireFolders(/** @type {any} */ (grid));
        await vi.waitFor(() => expect(grid.collapseFolders).toHaveBeenCalledTimes(1));

        grid.arrive([]);
        expect(requestJson).toHaveBeenCalledTimes(2);
        grid.totalRows = 12;
        grid.arrive([]);
        await vi.waitFor(() => expect(grid.collapseFolders).toHaveBeenCalledTimes(2));
        expect(requestJson).toHaveBeenCalledTimes(3);
    });

    it("shows every folder's files with no request, and the next grid stays open", () => {
        const grid = folderGrid();

        expect(expandAllFolders(/** @type {any} */ (grid))).toBe(true);
        expect(grid.expandFolders).toHaveBeenCalledTimes(1);
        const next = folderGrid([{id: "/a", kind: "folder", attrs: {file_count: 2}, cells: []}]);
        wireFolders(/** @type {any} */ (next));

        expect(requestJson).not.toHaveBeenCalled();
        expect(next.collapse).not.toHaveBeenCalled();
        expect(foldersCollapsed()).toBe(false);
    });

    it("collapses in the next grid a folder the reader collapsed by itself, as its row arrives", () => {
        const grid = folderGrid();
        wireFolders(/** @type {any} */ (grid));
        grid.emit("click", {act: {toggle: true}, id: "/b"});
        expect(grid.collapse).toHaveBeenCalledWith("/b");

        const next = folderGrid([{id: "/b", kind: "folder", attrs: {file_count: 2}, cells: []}]);
        wireFolders(/** @type {any} */ (next));
        expect(next.collapse).toHaveBeenCalledExactlyOnceWith("/b");
        const later = folderGrid();
        wireFolders(/** @type {any} */ (later));
        later.arrive([{id: "/b", kind: "folder", attrs: {file_count: 2}, cells: []}, {id: 7, kind: "file", attrs: {}, cells: []}]);
        expect(later.collapse).toHaveBeenCalledExactlyOnceWith("/b");
        expect(requestJson).not.toHaveBeenCalled();
    });

    it("keeps the folders open when Expand All comes while they are being listed", async () => {
        const grid = folderGrid();
        /** @type {(value: any) => void} */
        let answer = () => {};
        vi.mocked(requestJson).mockImplementation((url, options) => new Promise((resolve) => {
            answer = resolve;
            options?.signal?.addEventListener("abort", () => resolve({ok: false, status: 0, message: "", data: null}));
        }));

        const collapsing = collapseAllFolders(/** @type {any} */ (grid));
        expandAllFolders(/** @type {any} */ (grid));
        answer({ok: true, status: 200, message: "", data: {ok: true, data: {folders: [["/a", 2]]}}});

        expect(await collapsing).toBe(false);
        expect(grid.collapseFolders).not.toHaveBeenCalled();
        expect(toast.error).not.toHaveBeenCalled();
    });

    it("leaves the rows as they are while the folders wait for their sort, and keeps the choice", async () => {
        const grid = folderGrid();
        vi.mocked(requestJson).mockResolvedValue({ok: true, status: 200, message: "", data: {ok: true, data: {sort_pending: true, folders: []}}});

        expect(await collapseAllFolders(/** @type {any} */ (grid))).toBe(false);

        expect(grid.collapseFolders).not.toHaveBeenCalled();
        expect(toast.info).toHaveBeenCalledExactlyOnceWith("The folders are still being sorted, so Collapse All waits. Try it again in a moment.");
        expect(foldersCollapsed()).toBe(true);
    });

    it("says why when the folders could not be listed, and does nothing outside Folder view", async () => {
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 500, message: "The table could not be read.", data: {ok: false}});

        expect(await collapseAllFolders(/** @type {any} */ (folderGrid()))).toBe(false);
        expect(toast.error).toHaveBeenCalledExactlyOnceWith("Could not collapse the folders. The table could not be read.");

        const tree = Object.assign(folderGrid(), {listMode: true, shell: {dataset: {view: "tree"}}});
        expect(await collapseAllFolders(/** @type {any} */ (tree))).toBe(false);
        expect(expandAllFolders(/** @type {any} */ (tree))).toBe(false);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });
});
