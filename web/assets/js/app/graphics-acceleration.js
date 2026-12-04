/**
 * Says whether this browser draws through the GPU or through a software rasterizer.
 *
 * A video player asks because a message saying the browser cannot decode H.265 reads as a
 * property of the file and cannot be acted on. On the desktop it is usually a property of one
 * checkbox: Chrome and Edge decode HEVC through the GPU's own decoder and have no software
 * fallback, so graphics acceleration switched off makes every HEVC file in the library
 * unplayable at once. The same browser and the same build play it the moment the box is
 * checked. The alternative offer, which is reencoding on the server, costs a live encode per
 * viewer, so someone who only has to flip a setting is told so first.
 *
 * There is no API for whether hardware acceleration is on. WebGL is the usable proxy: with
 * acceleration off the context is refused or served by a software rasterizer, and
 * `WEBGL_debug_renderer_info` names it, as SwiftShader on Chromium, llvmpipe or softpipe on
 * Mesa, or "Microsoft Basic Render Driver" on a Windows VM with no GPU passthrough.
 *
 * The answer is a proxy rather than a reading of the video pipeline, so it has three values
 * and the caller keeps them apart. `true` means a GPU renderer was named, and nothing is said
 * about acceleration. `false` means a known software renderer was named, and it is worth
 * reporting. `null` means WebGL will not say what is behind it, because the extension is
 * absent, the browser masks it against fingerprinting, or no context could be had. That is
 * unknown rather than off, and claiming acceleration is disabled would send someone to toggle
 * a setting that was never the problem.
 *
 * Only a named software renderer gives `false`, and a refused context does not. Chrome and
 * Edge with graphics acceleration switched off still hand out a WebGL context, a SwiftShader
 * one, which the patterns below catch by name, so the refused-context case never covered the
 * browsers this exists for. What it did cover was WebGL blocked for privacy, where video
 * decoding is untouched and the advice would be wrong.
 *
 * The context is created once and released at once, and the answer is memoized, because every
 * WebGL context costs GPU memory and the answer cannot change within a page.
 */

/**
 * The renderer strings that mean no GPU is drawing.
 *
 * They are matched against the unmasked renderer without regard to case, and anything else is
 * taken to be hardware, because GPU naming is open-ended and an allowlist would call every
 * new card software.
 */
const SOFTWARE_RENDERER_PATTERNS = [
    /swiftshader/i,
    /llvmpipe/i,
    /softpipe/i,
    /\bsoftware\b/i,
    /basic render/i,
    /mesa offscreen/i,
    /generic renderer/i,
];

/** @type {{accelerated: boolean|null, renderer: string} | null} */
let cached = null;

/**
 * @typedef {object} GraphicsAcceleration
 * @property {boolean|null} accelerated true = GPU, false = software, null = unknown.
 * @property {string} renderer The unmasked renderer string, or "" when unavailable.
 */

/**
 * @returns {GraphicsAcceleration}
 */
export function detectGraphicsAcceleration() {
    if (cached === null) {
        cached = probe();
    }

    return cached;
}

/** The seam a test uses to run the probe again, because the probe memoizes its answer. */
export function _resetGraphicsAccelerationCache() {
    cached = null;
}

/**
 * Says whether a software renderer was identified.
 *
 * An unknown answer reads as false here, because the caller uses this to decide whether to
 * add a sentence and an unknown produces none.
 *
 * @returns {boolean}
 */
export function graphicsAccelerationLooksDisabled() {
    return detectGraphicsAcceleration().accelerated === false;
}

/**
 * Returns the sentence to append to a message about a codec the browser cannot decode, or
 * "" when there is nothing to add.
 *
 * @returns {string}
 */
export function graphicsAccelerationNote() {
    const {accelerated, renderer} = detectGraphicsAcceleration();
    if (accelerated !== false) {
        return "";
    }

    const named = renderer !== "" ? ` (this browser is rendering through ${renderer})` : "";

    // Only H.265 is claimed here. Chrome, Edge and Firefox all ship dav1d and decode AV1 in
    // software, so an unplayable AV1 file is a browser too old to know the codec and a
    // graphics setting is not what is wrong. HEVC has no software path in those browsers.
    return "Hardware acceleration appears to be switched off in this browser" + named
        + ". Browsers decode H.265 on the GPU and have no software fallback for it,"
        + " so turning it back on may play this file with no conversion at all.";
}

/** @returns {GraphicsAcceleration} */
function probe() {
    /** @type {HTMLCanvasElement | null} */
    let canvas = null;
    /** @type {WebGLRenderingContext | null} */
    let gl = null;

    try {
        canvas = document.createElement("canvas");
        gl = /** @type {WebGLRenderingContext | null} */ (
            canvas.getContext("webgl") || canvas.getContext("experimental-webgl")
        );
    } catch {
        gl = null;
    }

    // No context at all is unknown rather than off. The browsers this module explains still
    // give out a software context when acceleration is off, so a refusal is a privacy setting
    // far more often than it is the GPU. The header covers it.
    if (!gl) {
        return {accelerated: null, renderer: ""};
    }

    let renderer = "";
    try {
        const info = gl.getExtension("WEBGL_debug_renderer_info");
        if (info) {
            renderer = String(gl.getParameter(info.UNMASKED_RENDERER_WEBGL) || "").trim();
        }
    } catch {
        renderer = "";
    }

    // Hand the context back rather than waiting for garbage collection. A leaked WebGL
    // context costs tens of megabytes of GPU memory, and this one existed for one string.
    try {
        gl.getExtension("WEBGL_lose_context")?.loseContext();
    } catch { /* nothing to release */
    }

    if (renderer === "") {
        return {accelerated: null, renderer: ""};
    }

    const isSoftware = SOFTWARE_RENDERER_PATTERNS.some((pattern) => pattern.test(renderer));

    return {accelerated: !isSoftware, renderer};
}
