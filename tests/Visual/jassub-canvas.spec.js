import {expect, test} from "./fixtures.js";

/**
 * The canvas JASSUB draws ASS subtitles on stays see-through over the video.
 *
 * Chromium shows a WebGL canvas that asks for a low-latency (`desynchronized`) context as opaque,
 * so every ASS track played over a black picture in Chrome, Brave, and Vivaldi while Firefox,
 * which ignores the hint, played it over the video. The black is made where the graphics card
 * composes the screen, so no screenshot of the page shows it. This spec therefore holds the parts
 * a browser test can see: what the worker asks for when it opens its canvas, where the canvas
 * sits, and what the worker draws.
 *
 * The page mounts Tabularr's shipped JASSUB the way the player does, over a video fed from a
 * canvas stream, so no media file is needed. The worker's script is served with a few lines in
 * front that report each `getContext` call on a broadcast channel.
 */

const CHANNEL = "jassub-canvas-spec";

/** A red line with a white outline in the middle of a 640 by 360 picture, shown for an hour. */
const ASS = `[Script Info]
ScriptType: v4.00+
PlayResX: 640
PlayResY: 360
ScaledBorderAndShadow: yes

[V4+ Styles]
Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding
Style: Default,Liberation Sans,40,&H000000FF,&H000000FF,&H00FFFFFF,&H00000000,1,0,0,0,100,100,0,0,1,3,0,5,10,10,10,1

[Events]
Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text
Dialogue: 0,0:00:00.00,1:00:00.00,Default,,0,0,0,,{\\pos(320,180)}Subtitle over the video
`;

test("the ASS canvas is see-through and sits over the video", async ({page, context}, testInfo) => {
    test.skip(testInfo.project.name !== "desktop-light", "One browser run proves it; the theme and width change nothing here.");

    await context.route("**/jassub-worker-bundle.js*", async (route) => {
        const answer = await route.fetch();
        const spy = `(() => {
            const channel = new BroadcastChannel(${JSON.stringify(CHANNEL)});
            const getContext = OffscreenCanvas.prototype.getContext;
            OffscreenCanvas.prototype.getContext = function (type, options) {
                channel.postMessage({type, options: options ?? null});
                return getContext.call(this, type, options);
            };
        })();\n`;
        await route.fulfill({response: answer, body: spy + await answer.text()});
    });
    await page.goto("/settings/general");

    const result = await page.evaluate(async ({ass, channelName}) => {
        const contexts = [];
        new BroadcastChannel(channelName).onmessage = (event) => contexts.push(event.data);
        const {ensurePlayerRuntime} = await import("app/player-runtime");
        await ensurePlayerRuntime();

        const source = document.createElement("canvas");
        source.width = 640;
        source.height = 360;
        const paint = source.getContext("2d");
        const draw = () => {
            paint.fillStyle = "rgb(40, 160, 220)";
            paint.fillRect(0, 0, 640, 360);
            requestAnimationFrame(draw);
        };
        draw();
        const frame = document.createElement("div");
        frame.style.cssText = "position:fixed;left:40px;top:40px;width:640px;height:360px;z-index:1000";
        const video = document.createElement("video");
        video.muted = true;
        video.style.cssText = "display:block;width:640px;height:360px";
        video.srcObject = source.captureStream(30);
        frame.append(video);
        document.body.append(frame);
        await video.play();
        await new Promise((resolve) => video.requestVideoFrameCallback(resolve));

        const files = window.mediaUiBootstrap.playerAssets.jassub;
        const jassub = new window.JASSubModule.default({
            video,
            workerUrl: files.workerUrl,
            wasmUrl: files.wasmUrl,
            wasmWorkerUrl: files.wasmWorkerUrl,
            modernWasmUrl: files.modernWasmUrl,
            modernWasmWorkerUrl: files.modernWasmWorkerUrl,
            availableFonts: {"liberation sans": files.fontUrl},
            subContent: ass,
        });
        await jassub.ready;
        await jassub.resize(true);

        // JASSUB loads the face a style names only when libass first asks for it, and draws
        // nothing until then, so the frame is read again until the line is on it.
        let drawn = 0;
        let opaqueBlack = 0;
        let red = 0;
        let capture = null;
        for (let attempt = 0; attempt < 40 && drawn === 0; attempt++) {
            if (attempt > 0) {
                await new Promise((resolve) => setTimeout(resolve, 250));
            }
            capture = await jassub.renderer._drawCapture(video.currentTime);
            drawn = 0;
            opaqueBlack = 0;
            red = 0;
            const {data} = capture;
            for (let i = 0; i < data.length; i += 4) {
                if (data[i + 3] > 0) {
                    drawn++;
                }
                if (data[i + 3] > 250 && data[i] < 24 && data[i + 1] < 24 && data[i + 2] < 24) {
                    opaqueBlack++;
                }
                if (data[i + 3] > 250 && data[i] > 200 && data[i + 1] < 60 && data[i + 2] < 60) {
                    red++;
                }
            }
        }
        let cornersClear = true;
        const {data, width, height} = capture;
        for (const [x, y] of [[0, 0], [width - 1, 0], [0, height - 1], [width - 1, height - 1]]) {
            if (data[(y * width + x) * 4 + 3] !== 0) {
                cornersClear = false;
            }
        }
        const canvas = jassub._canvas;
        const canvasRect = canvas.getBoundingClientRect();
        const videoRect = video.getBoundingClientRect();
        const result = {
            contexts,
            pixels: width * height,
            drawn: drawn / (width * height),
            opaqueBlack: opaqueBlack / (width * height),
            red,
            cornersClear,
            canvasRect: [canvasRect.x, canvasRect.y, canvasRect.width, canvasRect.height],
            videoRect: [videoRect.x, videoRect.y, videoRect.width, videoRect.height],
            background: getComputedStyle(canvas).backgroundColor,
        };
        await jassub.destroy();

        return result;
    }, {ass: ASS, channelName: CHANNEL});

    // The worker opened its canvas, and asked for no low-latency context while doing so.
    expect(result.contexts.length).toBeGreaterThan(0);
    for (const {type, options} of result.contexts) {
        expect(options?.desynchronized ?? false, `the ${type} context asks for a low-latency canvas`).toBe(false);
        expect(options?.alpha ?? true, `the ${type} context has no alpha channel`).toBe(true);
    }

    // The canvas covers the picture of the video exactly and paints no background of its own.
    result.canvasRect.forEach((value, i) => expect(Math.abs(value - result.videoRect[i])).toBeLessThanOrEqual(1));
    expect(result.background).toBe("rgba(0, 0, 0, 0)");

    // The frame is see-through except for the subtitle, which is drawn in its red with its outline.
    expect(result.pixels).toBeGreaterThan(0);
    expect(result.cornersClear).toBe(true);
    expect(result.drawn).toBeGreaterThan(0.002);
    expect(result.drawn).toBeLessThan(0.2);
    expect(result.opaqueBlack).toBeLessThan(0.01);
    expect(result.red).toBeGreaterThan(50);
});
