(() => {
    // libbitsub 1.13.3, vendored under /assets/js/libbitsub/ as esm.sh's bundle of it, with
    // the wasm of its pkg/ folder beside it. The module loads that wasm from beside itself
    // through `new URL("libbitsub_bg.wasm", import.meta.url)`, so both files sit in one
    // directory and the path below is the only one anything names.
    const MODULE_URL = "/assets/js/libbitsub/libbitsub.mjs";
    let modulePromise = null;

    function pathWithoutQuery(url) {
        const s = String(url || "");
        const q = s.indexOf("?");
        return q >= 0 ? s.slice(0, q) : s;
    }

    function hasFileExtension(name) {
        return /\.[a-z0-9]{2,8}$/i.test(String(name || "").trim());
    }

    function inferSubtitleFileName(sourceUrl, trackFormat, label) {
        const sourcePath = pathWithoutQuery(sourceUrl);
        const sourceBase = sourcePath.split("/").pop() || "";
        if (hasFileExtension(sourceBase)) {
            return sourceBase;
        }

        const fmt = String(trackFormat || "").toUpperCase();
        const isVob = fmt.includes("VOB") || /[?&]format=sub(?:&|$)/i.test(String(sourceUrl || ""));
        const ext = isVob ? ".sub" : ".sup";

        const cleanLabel = String(label || "").trim().replace(/[^a-z0-9_-]+/gi, "_").replace(/^_+|_+$/g, "");
        const stem = cleanLabel !== "" ? cleanLabel : "track";
        return stem + ext;
    }

    async function loadLibbitsubModule() {
        if (!modulePromise) {
            modulePromise = import(/* webpackIgnore: true */ MODULE_URL)
                .catch((err) => {
                    modulePromise = null;
                    throw err;
                });
        }
        return modulePromise;
    }

    async function createRenderer(options) {
        const video = options?.video;
        const sourceUrl = options?.sourceUrl || options?.subUrl || options?.url;
        const trackFmt = String(options?.subtitleTrack?.format || "").toUpperCase();
        const providedName = String(options?.subtitleTrack?.filename || "").trim();
        const fileName = hasFileExtension(providedName)
            ? providedName
            : inferSubtitleFileName(sourceUrl, trackFmt, options?.subtitleTrack?.label || "");

        if (!video || !sourceUrl) {
            throw new Error("libbitsub.createRenderer requires { video, sourceUrl }.");
        }

        const mod = await window.libbitsub.load();
        const factory = mod?.createAutoSubtitleRenderer;
        if (typeof factory !== "function") {
            throw new Error("libbitsub module did not expose createAutoSubtitleRenderer().");
        }

        // The stream is fetched here and handed over as bytes. Given a URL, libbitsub moves
        // the fetched buffer into its worker, and when the worker fails to start it fetches
        // the URL again, which for an embedded track is a second demux of the whole video.
        const response = await fetch(sourceUrl, {credentials: "same-origin"});
        if (!response.ok) {
            throw new Error("The subtitle stream could not be fetched (HTTP " + response.status + ").");
        }
        const subContent = new Uint8Array(await response.arrayBuffer());

        // libbitsub reads the stream in its worker after the renderer is made and reports how
        // that went only through these callbacks, so the handle is given back once they say
        // the stream was read, and a stream it could not read rejects with its own reason.
        let settle = {resolve: () => {}, reject: (_e) => {}};
        const loaded = new Promise((resolve, reject) => {
            settle = {resolve, reject};
        });
        const renderer = factory({
            video,
            subContent,
            fileName,
            onLoaded: () => settle.resolve(),
            onError: (err) => settle.reject(err),
        });

        if (!renderer) {
            throw new Error("libbitsub failed to create a subtitle renderer instance.");
        }

        const dispose = () => {
            video.removeEventListener("seeked", redrawAfterSeek);
            try {
                if (typeof renderer.dispose === "function") {
                    renderer.dispose();
                } else if (typeof renderer.destroy === "function") {
                    renderer.destroy();
                }
            } catch (_e) {
                // Ignore teardown errors during modal close/switch.
            }
        };

        // libbitsub's own seek handler sets the cue index it last drew to -1, which is also the
        // index of a gap between cues, so after a seek into a gap it took the frame for drawn
        // and left the later cue on screen. An index no cue has makes it draw the frame again.
        function redrawAfterSeek() {
            renderer.lastRenderedIndex = -2;
            renderer.renderAtMediaTime?.(video.currentTime);
        }

        try {
            await loaded;
        } catch (err) {
            dispose();
            throw err instanceof Error ? err : new Error(String(err?.message || err || "libbitsub could not read the subtitle stream."));
        }
        if (Number(renderer.getStats?.()?.totalEntries ?? 1) === 0) {
            dispose();
            throw new Error("The subtitle track holds no picture that this browser can read.");
        }
        video.addEventListener("seeked", redrawAfterSeek);

        return {
            renderer,
            destroy: dispose,
            // libbitsub fits its canvas to the video by an observer of its own, which hears nothing
            // once the player has moved to the Picture-in-Picture window.
            resize: () => renderer.updateCanvasSize?.(),
        };
    }

    window.libbitsub = window.libbitsub || {};
    window.libbitsub.version = "1.13.3";
    window.libbitsub.load = loadLibbitsubModule;
    window.libbitsub.createRenderer = createRenderer;
})();

