// eslint-disable-next-line @typescript-eslint/no-unused-expressions -- server_overlay.rs appends the call
(function (tauri, label, lost) {
    if (!tauri || !tauri.core || !tauri.event || window.tabularrServerOverlay
        || document.querySelector("[data-window-controls]")) {
        return;
    }
    window.tabularrServerOverlay = true;

    let overlay = null;
    let title = null;
    let detail = null;
    let actions = null;
    let state = "";

    // Styles go through the CSSOM, which the page's Content-Security-Policy allows, and carry the
    // app's tokens where the page loads them and plain values where it does not.
    function element(tag, parent, style) {
        const made = document.createElement(tag);
        made.style.cssText = style;
        parent.appendChild(made);
        return made;
    }

    function build() {
        const others = Array.from(document.body.children);
        overlay = element("div", document.body, "position:fixed;inset:0;z-index:2147483000;display:flex;"
            + "align-items:center;justify-content:center;background:var(--backdrop, rgba(0, 0, 0, 0.55));"
            + "font:15px/1.5 system-ui, sans-serif;");
        overlay.id = "shell-server-overlay";
        overlay.setAttribute("role", "status");
        overlay.setAttribute("aria-live", "polite");
        const box = element("div", overlay, "box-sizing:border-box;max-width:460px;margin:16px;padding:28px 32px;"
            + "text-align:center;background:var(--bg-elevated, #fff);color:var(--text, #333);"
            + "border:1px solid var(--border, #ccc);border-radius:var(--radius-lg, 10px);"
            + "box-shadow:0 10px 32px var(--shadow, rgba(0, 0, 0, 0.3));");
        title = element("p", box, "margin:0;font-weight:600;color:var(--text-emphasis, #111);");
        detail = element("p", box, "margin:8px 0 0;white-space:pre-line;");
        actions = element("div", box, "display:flex;justify-content:center;gap:8px;margin-top:18px;");
        // The page behind takes no keys either, or Enter would send its form again.
        for (const other of others) {
            other.inert = true;
        }
    }

    function button(text, style, run) {
        const made = element("button", actions, "");
        made.type = "button";
        made.className = style;
        made.textContent = text;
        made.addEventListener("click", run);
        return made;
    }

    function paint(heading, text) {
        if (!overlay) {
            build();
        }
        title.textContent = heading;
        detail.textContent = text;
        actions.replaceChildren();
        actions.style.display = "none";
    }

    function ask(command) {
        return Promise.resolve(tauri.core.invoke(command));
    }

    function showDown(failure) {
        state = "down";
        if (failure) {
            paint("Tabularr Server did not start", failure);
        } else {
            paint("Tabularr Server is not running",
                "Start it here, or close this window. This page comes back once the server answers.");
        }
        actions.style.display = "flex";
        button("Start", "btn btn--primary", function () {
            state = "starting";
            paint("Starting Tabularr Server", "This page comes back once it answers.");
            ask("start_server").catch(function (error) {
                showDown(String(error));
            });
        }).focus();
        button("Close", "btn btn--ghost", function () {
            ask("close_this_window").catch(function () {});
        });
    }

    function hear(name, run) {
        tauri.event.listen(name, run, {target: label}).catch(function () {});
    }

    hear("shell://server-gone", function () {
        if (state === "") {
            showDown();
        }
    });
    hear("shell://server-stopped", function () {
        showDown();
    });
    hear("shell://server-restarting", function () {
        state = "restarting";
        paint("Restarting Tabularr", "This page reloads by itself once Tabularr is back.");
        // The wait the app's own overlay gives a restart, after which a start is offered.
        window.setTimeout(function () {
            if (state === "restarting") {
                showDown();
            }
        }, 120000);
    });
    hear("shell://starting", function (event) {
        const text = String((event && event.payload) || "");
        if (state === "starting" && text !== "") {
            detail.textContent = text;
        }
    });
    hear("shell://failed", function (event) {
        if (state === "starting") {
            showDown(String((event && event.payload) || ""));
        }
    });
    // A plain GET of the same address. A reload of a page that answered a POST would send it again.
    hear("shell://server-back", function () {
        if (state !== "") {
            window.location.replace(window.location.pathname + window.location.search);
        }
    });

    if (lost) {
        showDown();
    }
})
