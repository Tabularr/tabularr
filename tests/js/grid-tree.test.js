import {beforeEach, describe, expect, it, vi} from "vitest";

vi.mock("app/presets", () => ({collectFilterParams: () => new URLSearchParams("view=tree&sort=filename&path=/old")}));
vi.mock("app/json-request", () => ({requestJson: vi.fn()}));
vi.mock("app/media-grid", () => ({onMediaGrid: vi.fn()}));
vi.mock("app/toast", () => ({toast: {info: vi.fn(() => document.createElement("div")), error: vi.fn()}, dismissToast: vi.fn()}));
vi.mock("app/escape-layers", () => ({pushLayer: vi.fn(() => ({release: vi.fn(), isOpen: () => true}))}));

const {requestJson} = await import("app/json-request");
const {onMediaGrid} = await import("app/media-grid");
const {toast, dismissToast} = await import("app/toast");
const {pushLayer} = await import("app/escape-layers");
const {focusRowKey, getFocusedKey} = await import("app/row-focus");
const {GridTree, TreeModel, expandAllInTree, initGridTree, keepTreeAcrossReload, treeFor, wireTree} = await import("../../web/assets/js/app/grid-tree.js");

/**
 * @param {string} path
 * @param {number} depth
 * @param {object} [attrs]
 */
const folder = (path, depth, attrs = {}) => ({
    id: path, kind: "folder", attrs: {path, depth, parent_path: path.slice(0, path.lastIndexOf("/")), ...attrs}, cells: [""],
});
/**
 * @param {number} id
 * @param {string} parent
 * @param {number} depth
 */
const file = (id, parent, depth) => ({id, kind: "file", attrs: {parent_path: parent, depth}, cells: [""]});

/** The root page: two library roots, the second sent open with a title and a file. */
function rootRows() {
    return [
        folder("/lib/tv", 1, {parent_path: ""}),
        folder("/lib/movies", 1, {parent_path: "", expanded: true}),
        folder("/lib/movies/Film (2020)", 2),
        file(10, "/lib/movies", 2),
    ];
}

/**
 * A grid with what the tree uses: its rows, setRows(), the store's collapsed marks, and a
 * signal.
 *
 * @param {object[]} rows
 */
function fakeGrid(rows) {
    const collapsed = new Map();
    const grid = {
        listMode: true,
        listContext: {library_id: 4, column_preset_id: "8"},
        shell: {dataset: {view: "tree"}},
        signal: new AbortController().signal,
        rows,
        /** @type {any[]} */
        lastAdded: [],
        allRows: () => grid.rows,
        setRows: vi.fn((/** @type {any[]} */ next, /** @type {any} */ options = {}) => {
            grid.rows = next;
            grid.lastAdded = options.added || [];
            return true;
        }),
        store: {
            set: (/** @type {string} */ id, /** @type {any} */ patch) => collapsed.set(id, Boolean(patch.collapsed)),
            setMany: (/** @type {string[]} */ ids, /** @type {any} */ patch) => ids.forEach((id) => collapsed.set(id, Boolean(patch.collapsed))),
        },
        collapsed,
        ids: () => grid.rows.map((/** @type {any} */ row) => row.id),
        /** @type {((ids: string[] | null, folders?: string[]) => void) | null} */
        listRefresh: null,
        onListRefresh(/** @type {(ids: string[] | null, folders?: string[]) => void} */ handler) {
            grid.listRefresh = handler;
            return () => {};
        },
        /** @type {Array<(row: any) => void>} */
        replaceHandlers: [],
        onReplace(/** @type {(row: any) => void} */ handler) {
            grid.replaceHandlers.push(handler);
            return () => {};
        },
        replaceRow(/** @type {any} */ row) {
            grid.replaceHandlers.forEach((handler) => handler(row));
            grid.rows = grid.rows.map((/** @type {any} */ held) => (held.id === row.id ? row : held));
            return true;
        },
        visibleRange: () => ({first: 0, count: grid.rows.length}),
        rowAt: (/** @type {number} */ index) => grid.rows[index] ?? null,
        indexOfId: (/** @type {number | string} */ id) => grid.rows.findIndex((/** @type {any} */ row) => String(row.id) === String(id)),
        anchorCandidates: () => grid.rows.map((/** @type {any} */ row, /** @type {number} */ index) => ({row, index, server: index, offset: index * 10})),
        /** @type {string | null} */
        focusedId: null,
    };
    return grid;
}

/** @param {object[]} rows */
const answer = (rows) => Promise.resolve({ok: true, status: 200, message: "", data: {ok: true, data: {rows, column_keys: []}}});

beforeEach(() => {
    vi.mocked(requestJson).mockReset();
    keepTreeAcrossReload(null);
});

describe("TreeModel", () => {
    it("puts a pre-expanded folder's rows below it and opens it", () => {
        const model = new TreeModel(/** @type {any} */ (rootRows()));
        expect(model.roots.map((row) => row.id)).toEqual(["/lib/tv", "/lib/movies"]);
        expect(model.isOpen("/lib/movies")).toBe(true);
        expect(model.shown().map((row) => row.id)).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 10]);
    });

    it("closes a folder with the folders inside it, and shows its direct children when opened again", () => {
        const model = new TreeModel(/** @type {any} */ (rootRows()));
        model.add(/** @type {any} */ ([file(20, "/lib/movies/Film (2020)", 3)]), "/lib/movies/Film (2020)");
        model.open.add("/lib/movies/Film (2020)");
        expect(model.shown()).toHaveLength(5);
        expect(model.close("/lib/movies")).toEqual(["/lib/movies", "/lib/movies/Film (2020)"]);
        expect(model.shown().map((row) => row.id)).toEqual(["/lib/tv", "/lib/movies"]);
        model.open.add("/lib/movies");
        expect(model.shown().map((row) => row.id)).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 10]);
    });

    it("counts a folder whose listing came back empty as not loaded", () => {
        const model = new TreeModel(/** @type {any} */ (rootRows()));
        model.add([], "/lib/tv");
        expect(model.loaded("/lib/tv")).toBe(false);
        expect(model.loaded("/lib/movies")).toBe(true);
    });
});

describe("GridTree", () => {
    it("marks every closed folder collapsed when it starts", () => {
        const grid = fakeGrid(rootRows());
        new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        expect(grid.collapsed.get("/lib/tv")).toBe(true);
        expect(grid.collapsed.get("/lib/movies/Film (2020)")).toBe(true);
        expect(grid.collapsed.has("/lib/movies")).toBe(false);
    });

    it("fetches a folder's children once, with the folder, its depth and the tree's context", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        const children = [folder("/lib/tv/Show (2021)", 2), file(30, "/lib/tv", 2)];
        vi.mocked(requestJson).mockImplementation(() => answer(children));

        tree.toggle("/lib/tv");
        tree.toggle("/lib/tv");
        await vi.waitFor(() => expect(grid.ids()).toContain(30));

        expect(requestJson).toHaveBeenCalledTimes(1);
        const url = new URL(String(vi.mocked(requestJson).mock.calls[0][0]), "http://x");
        expect(url.pathname).toBe("/ui/media/tree/rows");
        expect(url.searchParams.get("path")).toBe("/lib/tv");
        expect(url.searchParams.get("depth")).toBe("2");
        expect(url.searchParams.get("library_id")).toBe("4");
        expect(url.searchParams.get("column_preset_id")).toBe("8");
        expect(url.searchParams.get("sort")).toBe("filename");
        expect(grid.ids().slice(0, 3)).toEqual(["/lib/tv", "/lib/tv/Show (2021)", 30]);
        expect(grid.lastAdded).toEqual(children);
        expect(grid.collapsed.get("/lib/tv")).toBe(false);
        expect(grid.collapsed.get("/lib/tv/Show (2021)")).toBe(true);
        expect(grid.setRows).toHaveBeenLastCalledWith(expect.any(Array), expect.objectContaining({keep: "/lib/tv"}));

        // Closing and opening again needs no request.
        tree.toggle("/lib/tv");
        expect(grid.ids()).not.toContain(30);
        await tree.open("/lib/tv");
        expect(grid.ids()).toContain(30);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    it("opens a folder whose children could not be listed to a row with the server's reason, and asks again next time", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockResolvedValue({
            ok: false, status: 403, message: "The folder is outside <every> library.", data: {ok: false, error: "The folder is outside <every> library."},
        });
        await tree.open("/lib/tv");

        expect(tree.model.isOpen("/lib/tv")).toBe(true);
        expect(grid.collapsed.get("/lib/tv")).toBe(false);
        const shown = grid.rows[1];
        expect(grid.ids().slice(0, 3)).toEqual(["/lib/tv", "message:error:/lib/tv", "/lib/movies"]);
        expect(shown).toMatchObject({kind: "message", attrs: {parent_path: "/lib/tv", depth: 2, message_type: "error"}});
        expect(shown.cells[0]).toContain("The folder is outside &lt;every&gt; library.");
        expect(shown.cells[0]).toContain("fa-triangle-exclamation");
        expect(tree.model.loaded("/lib/tv")).toBe(false);

        tree.close("/lib/tv");
        vi.mocked(requestJson).mockImplementation(() => answer([file(30, "/lib/tv", 2)]));
        await tree.open("/lib/tv");
        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(grid.ids().slice(0, 3)).toEqual(["/lib/tv", 30, "/lib/movies"]);
    });

    it("says a folder could not be listed when the request never reached the server", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 0, message: "Tabularr’s server could not be reached. Check that Tabularr is still running and that this computer can reach it, then try again.", data: null});
        await tree.open("/lib/tv");
        expect(grid.rows[1].cells[0]).toContain("The folder could not be listed.");
    });

    it("keeps an open folder's rows when listing it again fails", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 500, message: "Failed to load folder contents.", data: {ok: false, error: "Failed to load folder contents."}});
        await tree.relist("/lib/movies");
        expect(grid.setRows).not.toHaveBeenCalled();
        expect(tree.model.shown().map((row) => row.id)).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 10]);
    });

    it("keeps a row the grid replaced, such as a folder marked missing, when a folder opens or closes", () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        const marked = folder("/lib/movies/Film (2020)", 2, {missing: true});
        marked.cells = ["Film <span>Missing</span>"];
        const tv = folder("/lib/tv", 1, {parent_path: "", missing: true});

        grid.replaceRow(marked);
        grid.replaceRow(tv);
        tree.close("/lib/movies");
        expect(grid.rows[0]).toBe(tv);
        void tree.open("/lib/movies");

        expect(grid.rows[2]).toBe(marked);
        expect(tree.model.folders.get("/lib/tv")).toBe(tv);
    });

    it("refuses a path that is no folder of the tree", () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        expect(tree.toggle(10)).toBe(false);
    });
});

describe("the tree across a sort", () => {
    it("opens the folders a sort recorded, nested ones as their parents' children arrive, and closes the rest", async () => {
        const before = fakeGrid(rootRows());
        initGridTree();
        wireTree(/** @type {any} */ (before));
        const tree = /** @type {any} */ (treeFor(/** @type {any} */ (before)));
        vi.mocked(requestJson).mockImplementation(() => answer([folder("/lib/tv/Show (2021)", 2)]));
        await tree.open("/lib/tv");
        vi.mocked(requestJson).mockImplementation(() => answer([file(40, "/lib/tv/Show (2021)", 3)]));
        await tree.open("/lib/tv/Show (2021)");
        tree.close("/lib/movies");
        keepTreeAcrossReload(/** @type {any} */ (before));

        // The sort draws the root again, with the movies library sent open.
        vi.mocked(requestJson).mockReset();
        vi.mocked(requestJson)
            .mockImplementationOnce(() => answer([folder("/lib/tv/Show (2021)", 2)]))
            .mockImplementationOnce(() => answer([file(40, "/lib/tv/Show (2021)", 3)]));
        const after = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (after));
        await vi.waitFor(() => expect(after.ids()).toContain(40));

        expect(after.ids()).toEqual(["/lib/tv", "/lib/tv/Show (2021)", 40, "/lib/movies"]);
        expect(requestJson).toHaveBeenCalledTimes(2);

        // The record is used once.
        const third = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (third));
        expect(third.setRows).not.toHaveBeenCalled();
        expect(onMediaGrid).toHaveBeenCalledTimes(1);
    });

    it("makes no tree of a paged grid or another view", () => {
        const paged = fakeGrid(rootRows());
        paged.listMode = false;
        wireTree(/** @type {any} */ (paged));
        expect(treeFor(/** @type {any} */ (paged))).toBeNull();
        const folderView = fakeGrid(rootRows());
        folderView.shell.dataset.view = "folder";
        wireTree(/** @type {any} */ (folderView));
        expect(treeFor(/** @type {any} */ (folderView))).toBeNull();
    });
});

describe("the tree's rows after a change on the server", () => {
    /** @param {Record<string, object[]>} byPath */
    const answerByPath = (byPath) => (/** @type {unknown} */ url) => {
        const path = new URL(String(url), "http://x").searchParams.get("path") || "";
        return answer(byPath[path] || []);
    };

    /** A tree with /lib/movies open, and its title open with one file. */
    async function openTree() {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockImplementation(() => answer([file(20, "/lib/movies/Film (2020)", 3)]));
        await tree.open("/lib/movies/Film (2020)");
        vi.mocked(requestJson).mockReset();
        return {grid, tree};
    }

    it("lists the folder of a changed row again, keeping the folders open in it", async () => {
        const {grid} = await openTree();
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 20, 10]);
        const fresh = {...file(10, "/lib/movies", 2), cells: ["fresh"]};
        vi.mocked(requestJson).mockImplementation(answerByPath({"/lib/movies": [folder("/lib/movies/Film (2020)", 2), fresh, file(11, "/lib/movies", 2)]}));

        grid.listRefresh?.(["10"]);
        await vi.waitFor(() => expect(grid.ids()).toContain(11));

        expect(requestJson).toHaveBeenCalledTimes(1);
        const url = new URL(String(vi.mocked(requestJson).mock.calls[0][0]), "http://x");
        expect(url.searchParams.get("path")).toBe("/lib/movies");
        expect(url.searchParams.get("depth")).toBe("2");
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 20, 10, 11]);
        expect(grid.rows[4].cells).toEqual(["fresh"]);
        expect(grid.lastAdded.map((/** @type {any} */ row) => row.id)).toEqual(["/lib/movies/Film (2020)", 10, 11]);
    });

    it("lists the folders of the rows on screen again on a reload, so a removed row goes", async () => {
        const {grid} = await openTree();
        vi.mocked(requestJson).mockImplementation(answerByPath({
            "/lib/movies": [folder("/lib/movies/Film (2020)", 2)],
            "/lib/movies/Film (2020)": [file(20, "/lib/movies/Film (2020)", 3)],
        }));

        grid.listRefresh?.(null);
        await vi.waitFor(() => expect(grid.ids()).not.toContain(10));

        const paths = vi.mocked(requestJson).mock.calls.map(([url]) => new URL(String(url), "http://x").searchParams.get("path"));
        expect(paths.sort()).toEqual(["/lib/movies", "/lib/movies/Film (2020)"]);
        await vi.waitFor(() => expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 20]));
    });

    it("keeps a folder closed that the reader closed, though the server sends it open", async () => {
        const {grid, tree} = await openTree();
        tree.close("/lib/movies/Film (2020)");
        vi.mocked(requestJson).mockImplementation(answerByPath({"/lib/movies": [folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(10, "/lib/movies", 2)]}));

        grid.listRefresh?.(["10"]);
        await vi.waitFor(() => expect(grid.lastAdded).toHaveLength(2));

        expect(tree.model.isOpen("/lib/movies/Film (2020)")).toBe(false);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 10]);
    });

    it("forgets a closed folder's listing rather than fetching it, so opening it asks again", async () => {
        const {grid, tree} = await openTree();
        tree.close("/lib/movies/Film (2020)");

        grid.listRefresh?.(["20"]);
        expect(requestJson).not.toHaveBeenCalled();
        expect(tree.model.loaded("/lib/movies/Film (2020)")).toBe(false);

        vi.mocked(requestJson).mockImplementation(() => answer([file(21, "/lib/movies/Film (2020)", 3)]));
        await tree.open("/lib/movies/Film (2020)");
        expect(grid.ids()).toContain(21);
        expect(grid.ids()).not.toContain(20);
    });

    it("lists a folder once at a time, and once more for a change that came meanwhile", async () => {
        const {grid} = await openTree();
        /** @type {Array<() => void>} */
        const answers = [];
        vi.mocked(requestJson).mockImplementation(() => new Promise((done) => {
            answers.push(() => done(answer([folder("/lib/movies/Film (2020)", 2), file(10, "/lib/movies", 2)])));
        }));
        const before = grid.setRows.mock.calls.length;

        grid.listRefresh?.(["10"]);
        grid.listRefresh?.(["10"]);
        grid.listRefresh?.(["10"]);
        expect(answers).toHaveLength(1);
        answers[0]();
        await vi.waitFor(() => expect(answers).toHaveLength(2));
        answers[1]();
        await vi.waitFor(() => expect(grid.setRows).toHaveBeenCalledTimes(before + 2));
        expect(answers).toHaveLength(2);
    });

    it("keeps a renamed open folder open, with the folders open in it, once its parent lists it again", async () => {
        const {grid, tree} = await openTree();
        tree.model.add(/** @type {any} */ ([folder("/lib/movies/Film (2020)/Extras", 3)]), "/lib/movies/Film (2020)");
        vi.mocked(requestJson).mockImplementation(() => answer([file(50, "/lib/movies/Film (2020)/Extras", 4)]));
        await tree.open("/lib/movies/Film (2020)/Extras");
        vi.mocked(requestJson).mockReset();

        document.body.dispatchEvent(new CustomEvent("ctx:pathRenamed", {detail: {kind: "folder", folderPath: "/lib/movies/Film (2020)", newName: "Film (2021)"}}));
        vi.mocked(requestJson).mockImplementation(answerByPath({
            "/lib/movies": [folder("/lib/movies/Film (2021)", 2), file(10, "/lib/movies", 2)],
            "/lib/movies/Film (2021)": [folder("/lib/movies/Film (2021)/Extras", 3)],
            "/lib/movies/Film (2021)/Extras": [file(50, "/lib/movies/Film (2021)/Extras", 4)],
        }));
        grid.listRefresh?.(["10"]);
        await vi.waitFor(() => expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2021)", "/lib/movies/Film (2021)/Extras", 50, 10]));

        expect(grid.collapsed.get("/lib/movies/Film (2021)")).toBe(false);
    });

    it("records nothing for a renamed folder that was closed, or a renamed file", async () => {
        const {grid, tree} = await openTree();
        tree.close("/lib/movies/Film (2020)");
        document.body.dispatchEvent(new CustomEvent("ctx:pathRenamed", {detail: {kind: "folder", folderPath: "/lib/movies/Film (2020)", newName: "Film (2021)"}}));
        document.body.dispatchEvent(new CustomEvent("ctx:pathRenamed", {detail: {kind: "file", fileId: 10, newName: "b.mkv"}}));
        vi.mocked(requestJson).mockImplementation(answerByPath({"/lib/movies": [folder("/lib/movies/Film (2021)", 2), file(10, "/lib/movies", 2)]}));

        grid.listRefresh?.(["10"]);
        await vi.waitFor(() => expect(grid.ids()).toContain("/lib/movies/Film (2021)"));

        expect(requestJson).toHaveBeenCalledTimes(1);
        expect(tree.model.isOpen("/lib/movies/Film (2021)")).toBe(false);
    });

    it("lists nothing for a root row, which no folder of the tree holds", async () => {
        const {grid} = await openTree();
        grid.listRefresh?.(["/lib/tv"]);
        expect(requestJson).not.toHaveBeenCalled();
    });
});

describe("folders that files left or came to", () => {
    /** @param {Record<string, object[]>} byPath what each folder holds now */
    function serve(byPath) {
        /** @type {string[]} */
        const asked = [];
        vi.mocked(requestJson).mockImplementation((url) => {
            const path = new URL(String(url), "http://x").searchParams.get("path") || "";
            asked.push(path);
            return answer(byPath[path] || []);
        });
        return asked;
    }

    /** A tree with /lib/movies open, and its title open with one file. */
    async function openTree() {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        serve({"/lib/movies/Film (2020)": [file(20, "/lib/movies/Film (2020)", 3)]});
        await tree.open("/lib/movies/Film (2020)");
        return {grid, tree};
    }

    it("takes out an open folder that its last file left, and hands its focus to the next row", async () => {
        const {grid, tree} = await openTree();
        grid.focusedId = "/lib/movies/Film (2020)";
        focusRowKey("path:/lib/movies/Film (2020)");
        const asked = serve({"/lib/movies": [file(10, "/lib/movies", 2)]});

        grid.listRefresh?.(["20"], ["/lib/movies/Film (2020)"]);
        await vi.waitFor(() => expect(getFocusedKey()).toBe("10"));

        expect(asked).toEqual(["/lib/movies/Film (2020)", "/lib/movies"]);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", 10]);
        expect(tree.model.folders.has("/lib/movies/Film (2020)")).toBe(false);
    });

    it("takes out a closed folder, whose files the tree does not hold, from the listing above it", async () => {
        const {grid, tree} = await openTree();
        tree.close("/lib/movies/Film (2020)");
        const asked = serve({"/lib/movies": [file(10, "/lib/movies", 2)]});

        grid.listRefresh?.([], ["/lib/movies/Film (2020)/Season 01"]);
        await vi.waitFor(() => expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", 10]));

        expect(asked).toEqual(["/lib/movies"]);
    });

    it("keeps a folder that still holds a file, and asks no folder above it", async () => {
        const {grid} = await openTree();
        const asked = serve({"/lib/movies/Film (2020)": [file(21, "/lib/movies/Film (2020)", 3)]});

        grid.listRefresh?.(["20"], ["/lib/movies/Film (2020)"]);
        await vi.waitFor(() => expect(grid.ids()).toContain(21));

        expect(asked).toEqual(["/lib/movies/Film (2020)"]);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 21, 10]);
    });

    it("lists a folder that came back afresh, with none of the rows it held before", async () => {
        const {grid, tree} = await openTree();
        serve({"/lib/movies": [file(10, "/lib/movies", 2)]});
        grid.listRefresh?.(["20"], ["/lib/movies/Film (2020)"]);
        await vi.waitFor(() => expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", 10]));

        serve({"/lib/movies": [folder("/lib/movies/Film (2020)", 2), file(10, "/lib/movies", 2)], "/lib/movies/Film (2020)": [file(30, "/lib/movies/Film (2020)", 3)]});
        grid.listRefresh?.([], ["/lib/movies/Film (2020)"]);
        await vi.waitFor(() => expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 10]));
        expect(tree.model.isOpen("/lib/movies/Film (2020)")).toBe(false);
        await tree.open("/lib/movies/Film (2020)");
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 30, 10]);
    });

    it("takes out every folder a run emptied with one listing of the folder above them", async () => {
        const films = Array.from({length: 200}, (_, index) => "/lib/movies/Film " + index);
        const grid = fakeGrid([folder("/lib/movies", 1, {parent_path: "", expanded: true}), ...films.map((path) => folder(path, 2, {expanded: true}))]);
        new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        const asked = serve({"/lib/movies": [folder("/lib/movies/Film 7", 2)]});

        grid.listRefresh?.([], films);
        await vi.waitFor(() => expect(asked).toContain("/lib/movies/Film 7"));

        expect(asked).toEqual(["/lib/movies", "/lib/movies/Film 7"]);
        expect(grid.ids()).toEqual(["/lib/movies", "/lib/movies/Film 7"]);
    });
});

describe("Expand All and Collapse All", () => {
    /**
     * @param {object[]} rows
     * @param {{stopped?: boolean, limit?: number}} [extra]
     */
    const expansion = (rows, extra = {}) => Promise.resolve({ok: true, status: 200, message: "", data: {ok: true, data: {rows, column_keys: [], stopped: false, limit: 5000, ...extra}}});

    it("opens a folder and everything under it from one request, in place of what it had loaded", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockImplementation(() => expansion([
            folder("/lib/movies/Film (2020)", 2, {expanded: true}),
            folder("/lib/movies/Film (2020)/Extras", 3),
            file(11, "/lib/movies/Film (2020)", 3),
            file(10, "/lib/movies", 2),
        ]));

        const outcome = await tree.expandAll("/lib/movies");

        expect(outcome).toEqual({added: 4, stopped: false, largeFolder: false, highest: false, limit: 5000, error: "", canceled: false});
        expect(requestJson).toHaveBeenCalledTimes(1);
        const url = new URL(String(vi.mocked(requestJson).mock.calls[0][0]), "http://x");
        expect(url.pathname).toBe("/ui/media/tree/expand");
        expect(url.searchParams.get("path")).toBe("/lib/movies");
        expect(url.searchParams.get("depth")).toBe("2");
        expect(url.searchParams.get("room")).toBeNull();
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", "/lib/movies/Film (2020)/Extras", 11, 10]);
        expect(grid.collapsed.get("/lib/movies/Film (2020)")).toBe(false);
        expect(grid.collapsed.get("/lib/movies/Film (2020)/Extras")).toBe(true);
        expect(grid.setRows).toHaveBeenLastCalledWith(expect.any(Array), expect.objectContaining({keep: "/lib/movies"}));
    });

    it("expands the whole tree a root at a time within one limit, and stops at the first root that does not fit", async () => {
        const grid = fakeGrid([folder("/a", 1, {parent_path: ""}), folder("/b", 1, {parent_path: ""}), folder("/c", 1, {parent_path: ""})]);
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson)
            .mockImplementationOnce(() => expansion([file(1, "/a", 2), file(2, "/a", 2)], {limit: 3}))
            .mockImplementationOnce(() => expansion([file(3, "/b", 2)], {limit: 3, stopped: true}));

        const outcome = await tree.expandEverything();

        expect(outcome).toEqual({added: 3, stopped: true, largeFolder: false, highest: false, limit: 3, error: "", canceled: false});
        expect(requestJson).toHaveBeenCalledTimes(2);
        const room = new URL(String(vi.mocked(requestJson).mock.calls[1][0]), "http://x").searchParams.get("room");
        expect(room).toBe("1");
        expect(grid.ids()).toEqual(["/a", 1, 2, "/b", 3, "/c"]);
    });

    it("says why when the server could not expand a folder, and changes nothing", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockResolvedValue({ok: false, status: 500, message: "Failed to load folder contents.", data: {ok: false}});

        expect(await tree.expandAll("/lib/movies")).toEqual({added: 0, stopped: false, largeFolder: false, highest: false, limit: 0, error: "Failed to load folder contents.", canceled: false});
        expect(grid.setRows).not.toHaveBeenCalled();
        expect(await tree.expandAll("/not/a/folder")).toBeNull();
    });

    it("closes every folder, the roots too, and keeps the root that held the top row in place", () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        grid.visibleRange = () => ({first: 2, count: 2});

        tree.collapseAll();

        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies"]);
        expect(grid.collapsed.get("/lib/movies")).toBe(true);
        expect(grid.setRows).toHaveBeenLastCalledWith(expect.any(Array), {keep: "/lib/movies"});
    });
});

describe("Expand All in parts", () => {
    /**
     * @param {object[]} rows
     * @param {object} [extra]
     */
    const part = (rows, extra = {}) => ({ok: true, status: 200, message: "", data: {ok: true, data: {rows, column_keys: [], stopped: false, limit: 25000, parts: 1, rows_planned: 0, ...extra}}});

    /** A request that answers only when the test says so. */
    function held() {
        /** @type {(value: any) => void} */
        let answer = () => {};
        const promise = new Promise((resolve) => {
            answer = resolve;
        });
        return {promise, answer};
    }

    it("asks for each part in turn, and each part follows the rows of the one before", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson)
            .mockResolvedValueOnce(part([folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(11, "/lib/movies/Film (2020)", 3)], {parts: 2, rows_planned: 4}))
            .mockResolvedValueOnce(part([file(12, "/lib/movies/Film (2020)", 3), file(10, "/lib/movies", 2)], {parts: 2, rows_planned: 4}));
        /** @type {any[]} */
        const progress = [];

        const outcome = await tree.expandAll("/lib/movies", undefined, (state) => progress.push(state));

        expect(outcome).toEqual({added: 4, stopped: false, largeFolder: false, highest: false, limit: 25000, error: "", canceled: false});
        expect(vi.mocked(requestJson).mock.calls.map((call) => new URL(String(call[0]), "http://x").searchParams.get("part"))).toEqual([null, "1"]);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 11, 12, 10]);
        expect(progress).toEqual([{added: 2, planned: 4, more: true}, {added: 4, planned: 4, more: false}]);
        expect(tree.expandedWhole.get("/lib/movies")).toBe(4);
        expect(tree.isExpanding()).toBe(false);
    });

    it("shows a row a later part repeats once", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson)
            .mockResolvedValueOnce(part([folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(11, "/lib/movies/Film (2020)", 3)], {parts: 2}))
            .mockResolvedValueOnce(part([file(11, "/lib/movies/Film (2020)", 3), file(10, "/lib/movies", 2)], {parts: 2}));

        const outcome = await tree.expandAll("/lib/movies");

        expect(outcome?.added).toBe(3);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 11, 10]);
    });

    it("drops the part in flight when asked to stop, and keeps the parts that arrived", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        const second = held();
        vi.mocked(requestJson)
            .mockResolvedValueOnce(part([folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(11, "/lib/movies/Film (2020)", 3)], {parts: 3}))
            .mockImplementationOnce(() => second.promise);

        const running = tree.expandAll("/lib/movies");
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(2));
        expect(tree.isExpanding()).toBe(true);
        const signal = /** @type {AbortSignal} */ (vi.mocked(requestJson).mock.calls[1][1]?.signal);
        tree.stopExpansion();
        expect(signal.aborted).toBe(true);
        second.answer({ok: false, status: 0, message: "", data: null});

        expect(await running).toEqual({added: 2, stopped: false, largeFolder: false, highest: false, limit: 25000, error: "", canceled: true});
        expect(requestJson).toHaveBeenCalledTimes(2);
        expect(grid.ids()).toEqual(["/lib/tv", "/lib/movies", "/lib/movies/Film (2020)", 11]);
    });

    it("stops a loading Expand All on Collapse All, and on closing the folder it opens", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        for (const stop of [() => tree.collapseAll(), () => tree.close("/lib/movies")]) {
            vi.mocked(requestJson).mockReset();
            const second = held();
            vi.mocked(requestJson)
                .mockResolvedValueOnce(part([folder("/lib/movies/Film (2020)", 2, {expanded: true})], {parts: 2}))
                .mockImplementationOnce(() => second.promise);
            const running = tree.expandAll("/lib/movies");
            await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(2));
            stop();
            second.answer(part([file(10, "/lib/movies", 2)], {parts: 2}));

            expect((await running)?.canceled).toBe(true);
            expect(grid.ids()).not.toContain(10);
        }
    });

    it("stops the whole tree's expansion at the root being expanded", async () => {
        const grid = fakeGrid([folder("/a", 1, {parent_path: ""}), folder("/b", 1, {parent_path: ""})]);
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        const first = held();
        vi.mocked(requestJson).mockImplementationOnce(() => first.promise);

        const running = tree.expandEverything();
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(1));
        tree.stopExpansion();
        first.answer({ok: false, status: 0, message: "", data: null});

        expect((await running).canceled).toBe(true);
        expect(requestJson).toHaveBeenCalledTimes(1);
    });

    it("names the row limit and where to raise it when Expand All stops there", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        vi.mocked(requestJson).mockResolvedValueOnce(part([file(10, "/lib/movies", 2)], {stopped: true, limit: 10000}));

        await expandAllInTree(/** @type {any} */ (grid), "/lib/movies");

        expect(toast.info).toHaveBeenCalledExactlyOnceWith("Expand All stopped at 10,000 rows, its row limit. To open more, raise the Expand All Row Limit in the Tree View section of the table options.");
    });

    it("says the highest row limit is the highest, rather than to raise it", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        vi.mocked(requestJson).mockResolvedValueOnce(part([file(10, "/lib/movies", 2)], {stopped: true, limit: 50000, limit_highest: true}));

        await expandAllInTree(/** @type {any} */ (grid), "/lib/movies");

        expect(toast.info).toHaveBeenCalledExactlyOnceWith("Expand All stopped at 50,000 rows, the highest row limit it offers. Folder View lists every file.");
    });

    it("gives the whole tree's total once its last root is expanding", async () => {
        const grid = fakeGrid([folder("/a", 1, {parent_path: ""}), folder("/b", 1, {parent_path: ""})]);
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson)
            .mockResolvedValueOnce(part([file(1, "/a", 2)], {rows_planned: 1}))
            .mockResolvedValueOnce(part([file(2, "/b", 2)], {parts: 2, rows_planned: 2}))
            .mockResolvedValueOnce(part([file(3, "/b", 2)], {parts: 2, rows_planned: 2}));
        /** @type {any[]} */
        const progress = [];

        await tree.expandEverything((state) => progress.push(state));

        expect(progress).toEqual([
            {added: 1, planned: 0, more: true},
            {added: 2, planned: 3, more: true},
            {added: 3, planned: 3, more: false},
        ]);
    });

    it("says so when it stops at a folder too large to open, which no limit opens", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        vi.mocked(requestJson).mockResolvedValueOnce(part([file(10, "/lib/movies", 2)], {stopped: true, stopped_at_large_folder: true}));

        await expandAllInTree(/** @type {any} */ (grid), "/lib/movies");

        expect(vi.mocked(toast.info).mock.calls[0][0]).toContain("more than 5,000 files of its own");
    });

    it("shows how far a long expansion got, stops on Escape, and says how many rows it opened", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        vi.mocked(dismissToast).mockClear();
        const clock = vi.spyOn(performance, "now").mockReturnValue(0);
        const second = held();
        vi.mocked(requestJson)
            .mockImplementationOnce(() => {
                clock.mockReturnValue(1000);
                return Promise.resolve(part([folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(11, "/lib/movies/Film (2020)", 3)], {parts: 3, rows_planned: 12000}));
            })
            .mockImplementationOnce(() => second.promise);

        const running = expandAllInTree(/** @type {any} */ (grid), "/lib/movies");
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(2));
        expect(toast.info).toHaveBeenCalledWith("Expand All has opened 2 of 12,000 rows. Press Escape to stop it.", expect.objectContaining({timeoutMs: 0, action: expect.objectContaining({label: "Stop"})}));
        const layer = vi.mocked(pushLayer).mock.calls.at(-1)?.[0];
        layer?.dismiss();
        second.answer({ok: false, status: 0, message: "", data: null});
        await running;
        clock.mockRestore();

        expect(dismissToast).toHaveBeenCalledTimes(1);
        expect(toast.info).toHaveBeenLastCalledWith("Expand All stopped after 2 rows.");
        expect(vi.mocked(pushLayer).mock.results.at(-1)?.value.release).toHaveBeenCalled();
    });

    it("says it opened nothing when Escape stops it before the first part arrives", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        const first = held();
        vi.mocked(requestJson).mockImplementationOnce(() => first.promise);
        const before = grid.ids();

        const running = expandAllInTree(/** @type {any} */ (grid), null);
        await vi.waitFor(() => expect(requestJson).toHaveBeenCalledTimes(1));
        vi.mocked(pushLayer).mock.calls.at(-1)?.[0]?.dismiss();
        first.answer({ok: false, status: 0, message: "", data: null});
        await running;

        expect(toast.info).toHaveBeenCalledExactlyOnceWith("Expand All stopped before it opened any folders.");
        expect(grid.ids()).toEqual(before);
    });

    it("shows no progress for an expansion that ends quickly", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        vi.mocked(toast.info).mockClear();
        vi.mocked(requestJson)
            .mockResolvedValueOnce(part([folder("/lib/movies/Film (2020)", 2, {expanded: true})], {parts: 2}))
            .mockResolvedValueOnce(part([file(10, "/lib/movies", 2)], {parts: 2}));

        await expandAllInTree(/** @type {any} */ (grid), "/lib/movies");

        expect(toast.info).not.toHaveBeenCalled();
    });
});

describe("Expand All across a sort", () => {
    /** @param {object[]} rows */
    const expansion = (rows) => Promise.resolve({ok: true, status: 200, message: "", data: {ok: true, data: {rows, column_keys: [], stopped: false, limit: 5000}}});

    it("expands a folder Expand All opened again in one request, with the rows it had, after a sort", async () => {
        const grid = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (grid));
        const tree = /** @type {any} */ (treeFor(/** @type {any} */ (grid)));
        const opened = [
            folder("/lib/movies/Film (2020)", 2, {expanded: true}),
            folder("/lib/movies/Film (2020)/Extras", 3, {expanded: true}),
            file(12, "/lib/movies/Film (2020)/Extras", 4),
            file(10, "/lib/movies", 2),
        ];
        vi.mocked(requestJson).mockImplementation(() => expansion(opened));
        await tree.expandAll("/lib/movies");
        keepTreeAcrossReload(/** @type {any} */ (grid));

        vi.mocked(requestJson).mockClear();
        const sorted = fakeGrid(rootRows());
        wireTree(/** @type {any} */ (sorted));
        const next = /** @type {any} */ (treeFor(/** @type {any} */ (sorted)));
        await vi.waitFor(() => expect(sorted.ids()).toContain(12));

        expect(requestJson).toHaveBeenCalledTimes(1);
        const url = new URL(String(vi.mocked(requestJson).mock.calls[0][0]), "http://x");
        expect(url.pathname).toBe("/ui/media/tree/expand");
        expect(url.searchParams.get("path")).toBe("/lib/movies");
        expect(url.searchParams.get("room")).toBe("4");
        expect(next.expandedWhole.get("/lib/movies")).toBe(4);
    });

    it("forgets a whole expansion once a folder in it closes, and Collapse All forgets them all", async () => {
        const grid = fakeGrid(rootRows());
        const tree = new GridTree(/** @type {any} */ (grid), grid.listContext, null);
        vi.mocked(requestJson).mockImplementation(() => expansion([folder("/lib/movies/Film (2020)", 2, {expanded: true}), file(11, "/lib/movies/Film (2020)", 3)]));
        await tree.expandAll("/lib/movies");
        expect([...tree.expandedWhole.keys()]).toEqual(["/lib/movies"]);

        tree.close("/lib/movies/Film (2020)");
        expect(tree.expandedWhole.size).toBe(0);

        await tree.expandAll("/lib/movies");
        tree.collapseAll();
        expect(tree.expandedWhole.size).toBe(0);
    });
});
