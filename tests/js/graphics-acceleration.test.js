/**
 * Tests for graphics-acceleration.js. The "is the GPU doing this?" proxy the video
 * player uses to explain why a file will not decode.
 *
 * Mirrors: web/assets/js/app/graphics-acceleration.js
 */

import {afterEach, beforeEach, describe, expect, it, vi} from "vitest";
import {
    _resetGraphicsAccelerationCache,
    detectGraphicsAcceleration,
    graphicsAccelerationLooksDisabled,
    graphicsAccelerationNote,
} from "app/graphics-acceleration";

/**
 * jsdom has no WebGL, so the probe is fed a canvas whose getContext returns a stub.
 *
 * @param {string|null} renderer The unmasked renderer string, or null for "no context".
 * @param {boolean} [extensionAvailable] Whether WEBGL_debug_renderer_info exists.
 */
function stubWebGl(renderer, extensionAvailable = true) {
    const gl = {
        getExtension: (name) => {
            if (name === "WEBGL_lose_context") {
                return {loseContext: () => {}};
            }

            return extensionAvailable ? {UNMASKED_RENDERER_WEBGL: 37446} : null;
        },
        getParameter: () => renderer,
    };

    vi.spyOn(HTMLCanvasElement.prototype, "getContext").mockImplementation(
        () => (renderer === null ? null : /** @type {*} */ (gl)),
    );
}

beforeEach(() => {
    _resetGraphicsAccelerationCache();
});

afterEach(() => {
    vi.restoreAllMocks();
    _resetGraphicsAccelerationCache();
});

describe("detectGraphicsAcceleration()", () => {
    it("reads a named GPU as accelerated", () => {
        stubWebGl("ANGLE (NVIDIA, NVIDIA GeForce RTX 4080 Direct3D11 vs_5_0 ps_5_0, D3D11)");

        expect(detectGraphicsAcceleration().accelerated).toBe(true);
    });

    it.each([
        ["ANGLE (Google, Vulkan 1.3.0 (SwiftShader Device (Subzero)), SwiftShader driver)"],
        ["Mesa/X.org, llvmpipe (LLVM 15.0.7, 256 bits)"],
        ["softpipe"],
        ["Microsoft Basic Render Driver"],
        ["Mesa OffScreen"],
    ])("reads the software rasteriser %s as unaccelerated", (renderer) => {
        stubWebGl(renderer);

        expect(detectGraphicsAcceleration().accelerated).toBe(false);
    });

    /**
     * A refused context is UNKNOWN, not off.
     *
     * This asserted the opposite, on the reasoning that a browser which cannot draw a
     * triangle is not decoding HEVC on a GPU either. The reasoning does not survive
     * looking at the browser this module was written for: Chrome and Edge with
     * acceleration switched off still hand out a context, a SwiftShader one, caught
     * below by name. A refusal instead means WebGL was blocked. Tor at its higher
     * security levels, Firefox with `webgl.disabled`, a hardening extension. None of
     * which touch video decoding, all of which would have been told to go and flip a
     * setting that was already correct.
     */
    it("reads a refused context as unknown rather than as off", () => {
        stubWebGl(null);

        expect(detectGraphicsAcceleration()).toEqual({accelerated: null, renderer: ""});
    });

    /**
     * Unknown is not off.
     *
     * Some browsers mask the renderer string for fingerprinting reasons while running
     * perfectly well on the GPU. Reading that silence as "acceleration is disabled"
     * would send someone to toggle a browser setting that was never the problem, and
     * leave them with the file still not playing and no idea why.
     */
    it("reads a masked renderer as unknown rather than as off", () => {
        stubWebGl("", true);

        expect(detectGraphicsAcceleration()).toEqual({accelerated: null, renderer: ""});
    });

    it("reads a missing debug-renderer extension as unknown", () => {
        stubWebGl("irrelevant", false);

        expect(detectGraphicsAcceleration().accelerated).toBeNull();
    });

    it("probes once and reuses the answer", () => {
        stubWebGl("llvmpipe");
        const getContext = /** @type {*} */ (HTMLCanvasElement.prototype.getContext);

        detectGraphicsAcceleration();
        detectGraphicsAcceleration();
        detectGraphicsAcceleration();

        expect(getContext).toHaveBeenCalledTimes(1);
    });
});

describe("graphicsAccelerationLooksDisabled()", () => {
    it("is true only for a positively identified software renderer", () => {
        stubWebGl("SwiftShader");
        expect(graphicsAccelerationLooksDisabled()).toBe(true);

        _resetGraphicsAccelerationCache();
        stubWebGl("");
        expect(graphicsAccelerationLooksDisabled()).toBe(false);
    });
});

describe("graphicsAccelerationNote()", () => {
    it("says nothing when the GPU is doing the work", () => {
        stubWebGl("Apple M2 Pro");

        expect(graphicsAccelerationNote()).toBe("");
    });

    /** Unknown must produce no sentence at all. See the "unknown is not off" test. */
    it("says nothing when the renderer is unknown", () => {
        stubWebGl("");

        expect(graphicsAccelerationNote()).toBe("");
    });

    it("names the software renderer it found", () => {
        stubWebGl("Mesa/X.org, llvmpipe (LLVM 15.0.7, 256 bits)");

        const note = graphicsAccelerationNote();

        expect(note).toContain("switched off");
        expect(note).toContain("llvmpipe");
    });

    it("says nothing when WebGL was refused outright", () => {
        stubWebGl(null);

        expect(graphicsAccelerationNote()).toBe("");
    });

    /**
     * The note may claim H.265 has no software fallback. It may NOT claim that of AV1.
     *
     * It did. Chrome, Edge and Firefox all ship dav1d and decode AV1 in software
     * perfectly well, so an AV1 file that will not play is a browser too old to know
     * the codec, and the sentence sent that reader off to toggle graphics acceleration,
     * which would not have helped and was never the problem. HEVC is the codec the
     * claim is actually true of.
     */
    it("does not blame hardware acceleration for AV1", () => {
        stubWebGl("SwiftShader");

        const note = graphicsAccelerationNote();

        expect(note).toContain("H.265");
        expect(note).not.toContain("AV1");
    });
});
