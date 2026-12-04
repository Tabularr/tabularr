// eslint-disable-next-line @typescript-eslint/no-unused-expressions -- claim.rs appends the call
(function (tauri) {
    const field = document.querySelector("form.auth-form[action=\"/claim\"] input[name=\"code\"]");
    if (!tauri || !tauri.core || !field || document.getElementById("shell-claim")) {
        return;
    }

    // Styles go through the CSSOM, which the page's Content-Security-Policy allows.
    function element(tag, parent, className, style) {
        const made = document.createElement(tag);
        made.className = className;
        made.style.cssText = style;
        parent.appendChild(made);
        return made;
    }

    const NOTE = "Asks for an administrator's password.";

    const part = element("div", field.form.parentNode, "",
        "margin-top:var(--space-8);padding-top:var(--space-8);border-top:1px solid var(--border);");
    part.id = "shell-claim";
    const ask = element("button", part, "btn btn--secondary auth-submit", "margin-top:0;");
    ask.type = "button";
    ask.textContent = "Enter the Claim Code";
    const note = element("p", part, "", "margin:var(--space-4) 0 0;font-size:var(--text-sm);text-align:center;");
    note.textContent = NOTE;
    const said = element("div", part, "callout callout--danger", "display:none;margin-top:var(--space-6);");
    said.setAttribute("role", "alert");
    const words = element("span", said, "", "");

    // An install that was claimed meanwhile is opened, because this page has no reload of its own.
    function tell(text, claimed) {
        words.textContent = text;
        said.style.display = text === "" ? "none" : "";
        if (claimed) {
            words.append(" ");
            const open = element("a", words, "", "");
            open.href = "/";
            open.textContent = "Open Tabularr";
        }
    }

    ask.addEventListener("click", function () {
        tell("", false);
        ask.disabled = true;
        note.textContent = "Waiting for an administrator's password.";
        // The shell leaves this page itself once the code is entered.
        Promise.resolve(tauri.core.invoke("enter_claim_code")).catch(function (error) {
            tell(String((error && error.said) || error), Boolean(error && error.claimed));
            field.focus();
        }).then(function () {
            ask.disabled = false;
            note.textContent = NOTE;
        });
    });
})
