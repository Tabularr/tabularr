(() => {
    /**
     * Best-effort runtime adapter for JS bitmap subtitle renderers.
     * Supports explicit custom factory first, then common global constructor/function patterns.
     */
    function normalizeRendererHandle(instance) {
        if (!instance) {
            return null;
        }
        if (typeof instance.destroy === "function") {
            return {destroy: () => instance.destroy(), resize: () => instance.resize?.()};
        }
        if (typeof instance.dispose === "function") {
            return {destroy: () => instance.dispose()};
        }
        if (typeof instance.close === "function") {
            return {destroy: () => instance.close()};
        }
        return null;
    }

    async function tryCreateWithConstructor(Ctor, video, sourceUrl, subtitleTrack) {
        if (typeof Ctor !== "function") {
            return null;
        }

        const optionsByPriority = [
            {video, sourceUrl, subtitleTrack},
            {video, src: sourceUrl, track: subtitleTrack},
            {video, url: sourceUrl, trackIndex: subtitleTrack?.trackIndex ?? null},
            {videoElement: video, sourceUrl, subtitleTrack},
        ];

        for (const opts of optionsByPriority) {
            try {
                const instance = new Ctor(opts);
                if (instance && typeof instance.load === "function") {
                    await instance.load(sourceUrl);
                } else if (instance && typeof instance.open === "function") {
                    await instance.open(sourceUrl);
                } else if (instance && typeof instance.attach === "function") {
                    await instance.attach(video, sourceUrl);
                }
                const handle = normalizeRendererHandle(instance);
                if (handle) {
                    return handle;
                }
            } catch {
                // Try next option shape.
            }
        }

        return null;
    }

    async function tryCreateWithFunction(fn, video, sourceUrl, subtitleTrack) {
        if (typeof fn !== "function") {
            return null;
        }
        const argVariants = [
            {video, sourceUrl, subtitleTrack},
            {video, src: sourceUrl, track: subtitleTrack},
            {videoElement: video, url: sourceUrl, trackIndex: subtitleTrack?.trackIndex ?? null},
        ];

        for (const arg of argVariants) {
            try {
                const out = await fn(arg);
                const handle = normalizeRendererHandle(out?.renderer || out);
                if (handle) {
                    return handle;
                }
            } catch {
                // Try next signature.
            }
        }

        return null;
    }

    const BitmapSubtitleRendererFactory = {
        async create({video, sourceUrl, subtitleTrack}) {
            if (!video || !sourceUrl) {
                throw new Error("Missing video/sourceUrl for bitmap subtitle renderer.");
            }

            // 1) Explicit project-level custom hook wins.
            if (window.CustomBitmapSubtitleFactory?.create) {
                const custom = await window.CustomBitmapSubtitleFactory.create({video, sourceUrl, subtitleTrack});
                const customHandle = normalizeRendererHandle(custom);
                if (customHandle) {
                    return customHandle;
                }
            }

            // 2) The vendored libbitsub, through its loader, whose signature is known. It is asked
            // once and its error is passed out, because the badge shows it, and asking again in
            // another shape would fetch the stream, and demux the video, once more.
            if (typeof window.libbitsub?.createRenderer === "function") {
                const out = await window.libbitsub.createRenderer({video, sourceUrl, subtitleTrack});
                const handle = normalizeRendererHandle(out);
                if (handle) {
                    return handle;
                }
                throw new Error("libbitsub did not give back a renderer.");
            }

            // 3) Common function factory names.
            const fnFactories = [
                window.libpgsjs?.createRenderer,
                window.libpgs?.createRenderer,
            ];
            for (const fn of fnFactories) {
                const handle = await tryCreateWithFunction(fn, video, sourceUrl, subtitleTrack);
                if (handle) {
                    return handle;
                }
            }

            // 4) Common constructor names.
            const ctors = [
                window.LibBitSubRenderer,
                window.BitSubRenderer,
                window.libbitsub?.Renderer,
                window.LibBitSub?.Renderer,
                window.LibPgsRenderer,
                window.PgsRenderer,
                window.libpgsjs?.Renderer,
                window.libpgs?.Renderer,
            ];
            for (const Ctor of ctors) {
                const handle = await tryCreateWithConstructor(Ctor, video, sourceUrl, subtitleTrack);
                if (handle) {
                    return handle;
                }
            }

            throw new Error([
                "No compatible JS bitmap subtitle renderer API was detected.",
                "Expected one of: window.libbitsub.createRenderer, window.libpgsjs.createRenderer, window.libpgs.createRenderer, or known renderer constructors.",
            ].join(" "));
        },
    };

    window.BitmapSubtitleRendererFactory = BitmapSubtitleRendererFactory;
})();
