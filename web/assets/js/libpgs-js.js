(() => {
    // Compatibility alias: if libbitsub bootstrap exists, expose a libpgsjs-compatible surface.
    const ensureAdapter = () => {
        if (window.libpgsjs?.createRenderer) {
            return;
        }

        const createRenderer = async (options) => {
            if (window.libbitsub?.createRenderer) {
                return window.libbitsub.createRenderer(options);
            }

            // Last-resort direct import path using libbitsub's API surface.
            const mod = await import(/* webpackIgnore: true */ "/assets/js/libbitsub/libbitsub.mjs");
            if (typeof mod?.createAutoSubtitleRenderer !== "function") {
                throw new Error("Unable to initialize libpgs-js compatibility layer.");
            }

            const video = options?.video;
            const sourceUrl = options?.sourceUrl || options?.subUrl || options?.url;
            const fileName = options?.subtitleTrack?.filename || options?.subtitleTrack?.label || sourceUrl || "subtitle.sup";
            const renderer = mod.createAutoSubtitleRenderer({video, subUrl: sourceUrl, fileName});
            return {
                renderer,
                destroy: () => {
                    try {
                        if (typeof renderer.dispose === "function") {
                            renderer.dispose();
                        } else if (typeof renderer.destroy === "function") {
                            renderer.destroy();
                        }
                    } catch (_e) {
                    }
                },
            };
        };

        window.libpgsjs = {
            version: window.libbitsub?.version || "compat",
            createRenderer,
        };
    };

    ensureAdapter();
})();

