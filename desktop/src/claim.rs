//! The claim page's Enter the Claim Code button, which the Linux window alone has.
//!
//! A packaged Server's data root is closed to the window's account, so the window cannot read the
//! code a fresh install waits for. The button asks polkit for an administrator's password, a
//! helper the package installs prints the code, and the window enters it. Only an administrator
//! can claim, as with the file. docs/SECURITY.md "The optional claim code" has
//! the rules.
//!
//! The code is in this process and in the helper's pipe, and nowhere else. It is not handed to
//! the page, which is told only how it went. It is sent to a connection the package's own service
//! account holds, whoever else this window trusts with a page.
//!
//! Windows and macOS have no button, because their windows enter the code themselves where the
//! account may read it.

/// The page the button is on.
#[cfg(any(target_os = "linux", test))]
const CLAIM_PATH: &str = "/claim";

/// The button, a function in parentheses that takes the Tauri handle.
/// `desktop-claim-button.test.js` runs it.
#[cfg(any(target_os = "linux", test))]
const BUTTON: &str = include_str!("claim_button.js");

/// Is this URL the claim page of the Server on `port`?
#[cfg(any(target_os = "linux", test))]
fn is_claim_page(url: &tauri::Url, port: u16) -> bool {
    crate::is_the_servers_origin(url, Some(port)) && url.path() == CLAIM_PATH
}

/// What the claim helper printed, which no log or error can print again.
#[cfg(any(target_os = "linux", test))]
#[derive(Clone, PartialEq, Eq)]
pub struct ClaimCode(String);

#[cfg(any(target_os = "linux", test))]
impl std::fmt::Debug for ClaimCode {
    fn fmt(&self, formatter: &mut std::fmt::Formatter<'_>) -> std::fmt::Result {
        formatter.write_str("ClaimCode(..)")
    }
}

#[cfg(any(target_os = "linux", test))]
impl ClaimCode {
    /// The code in a helper's output, when that is one code and nothing else.
    fn in_output(stdout: &[u8]) -> Option<Self> {
        let text = std::str::from_utf8(stdout).ok()?;
        let text = text.strip_suffix('\n').unwrap_or(text);
        let groups: Vec<&str> = text.split('-').collect();
        let whole = groups.len() == 4
            && groups.iter().all(|group| {
                group.len() == 4 && group.bytes().all(|byte| byte.is_ascii_uppercase() || byte.is_ascii_digit())
            });

        whole.then(|| Self(text.to_string()))
    }
}

/// Why the code was not entered, as the page gets it.
#[derive(Debug, Clone, PartialEq, Eq, serde::Serialize)]
pub struct NotEntered {
    /// The sentence the page shows.
    said: String,
    /// The install was claimed by somebody else, so the page offers to open it. A page in this
    /// window has no reload of its own.
    claimed: bool,
}

impl NotEntered {
    pub fn saying(said: impl Into<String>) -> Self {
        Self { said: said.into(), claimed: false }
    }

    #[cfg(any(target_os = "linux", test))]
    fn claimed() -> Self {
        Self { said: CLAIMED.into(), claimed: true }
    }
}

/// How the question for the code ended.
#[cfg(any(target_os = "linux", test))]
#[derive(Debug, Clone, PartialEq, Eq)]
enum Asked {
    Code(ClaimCode),
    Not(NotEntered),
}

/// What the page says when the person closed the question.
#[cfg(any(target_os = "linux", test))]
const DISMISSED: &str =
    "The password prompt was closed, so the code was not entered. Enter it above, or try again.";

/// `pkexec` answers a wrong password, an account that may not, and a question KDE closed alike.
#[cfg(any(target_os = "linux", test))]
const NOT_AUTHORIZED: &str =
    "No administrator's password was accepted, so the code was not entered. Enter it above, or try again.";

#[cfg(any(target_os = "linux", test))]
const NO_AGENT: &str =
    "This desktop has no program that asks for an administrator's password, so the code was not entered. Enter it above.";

#[cfg(any(target_os = "linux", test))]
const CLAIMED: &str = "Tabularr was claimed already, so there is no code to enter.";

#[cfg(any(target_os = "linux", test))]
const UNREADABLE: &str = "The claim code could not be read. Enter it above.";

/// What `pkexec` prints, in the C locale, when nothing on the desktop can ask.
#[cfg(any(target_os = "linux", test))]
const NO_AGENT_SAID: &str = "No authentication agent found";

/// The helper's exit code for an install with no code, which was claimed.
#[cfg(any(target_os = "linux", test))]
const EXIT_CLAIMED: i32 = 3;

/// Read `pkexec`'s exit code and the helper's output.
#[cfg(any(target_os = "linux", test))]
fn asked(code: Option<i32>, stdout: &[u8], stderr: &str) -> Asked {
    let not = |said: &str| Asked::Not(NotEntered::saying(said));

    match code {
        Some(0) => match ClaimCode::in_output(stdout) {
            Some(code) => Asked::Code(code),
            None => not(UNREADABLE),
        },
        Some(crate::pkexec::DISMISSED) => not(DISMISSED),
        Some(crate::pkexec::NOT_AUTHORIZED) if stderr.contains(NO_AGENT_SAID) => not(NO_AGENT),
        Some(crate::pkexec::NOT_AUTHORIZED) => not(NOT_AUTHORIZED),
        Some(EXIT_CLAIMED) => Asked::Not(NotEntered::claimed()),
        _ => not(&format!("The claim code could not be read. {}Enter it above.", last_line(stderr))),
    }
}

/// The helper's own last line with a space after it, or nothing.
#[cfg(any(target_os = "linux", test))]
fn last_line(stderr: &str) -> String {
    stderr.lines().map(str::trim).rfind(|line| !line.is_empty()).map_or_else(String::new, |line| format!("{line} "))
}

/// What the page says about a claim the Server did not take.
#[cfg(any(target_os = "linux", test))]
fn refused(reason: &crate::endpoint::ClaimRefusal) -> NotEntered {
    use crate::endpoint::ClaimRefusal;

    NotEntered::saying(match reason {
        ClaimRefusal::Answered(302) => return NotEntered::claimed(),
        ClaimRefusal::Answered(401) => "Tabularr Server did not take the code that was read. Try again.",
        ClaimRefusal::Answered(429) => "Too many wrong codes were entered. Try again in 15 minutes.",
        ClaimRefusal::Answered(500) => {
            "The code is right, but Tabularr could not save that it was entered. Restart Tabularr Server, then try again."
        }
        ClaimRefusal::Answered(_) | ClaimRefusal::Unreachable(_) => {
            "Tabularr Server could not be reached, so the code was not entered. Try again."
        }
    })
}

/// Put the button on the page in view, when it is the claim page of this computer's own Server
/// and the package that can read the code is here. It runs when a page finishes loading.
pub fn offer(window: &tauri::WebviewWindow, shell: &crate::Shell) {
    #[cfg(target_os = "linux")]
    linux::offer(window, shell);

    #[cfg(not(target_os = "linux"))]
    let _ = (window, shell);
}

/// Ask an administrator for the code, enter it, and open what the Server answers with. It blocks
/// until the person answers, so it runs off the main thread.
pub fn enter(window: &tauri::WebviewWindow, shell: &crate::Shell) -> Result<(), NotEntered> {
    #[cfg(target_os = "linux")]
    {
        linux::enter(window, shell)
    }

    #[cfg(not(target_os = "linux"))]
    {
        let _ = (window, shell);

        Err(NotEntered::saying("This window does not enter the claim code for you."))
    }
}

#[cfg(target_os = "linux")]
mod linux {
    use std::path::Path;
    use std::process::{Command, Stdio};
    use std::sync::atomic::{AtomicBool, Ordering};
    use std::time::Duration;

    use super::{asked, is_claim_page, refused, Asked, NotEntered, BUTTON, UNREADABLE};
    use crate::endpoint::ClaimRefusal;
    use crate::Shell;

    /// The helper `pkexec` runs as root. The package installs it root-owned at 0755.
    const HELPER: &str = "/opt/tabularr/desktop/tabularr-claim";

    /// Where the package installs the polkit action, whose id is the AppStream component id
    /// followed by `.claim`.
    const POLICY: &str = "/usr/share/polkit-1/actions/com.tabularr.tabularr.claim.policy";

    /// How long the Server has to answer one request of the claim.
    const ANSWER: Duration = Duration::from_secs(5);

    /// One question at a time, whichever window asks.
    static ASKING: AtomicBool = AtomicBool::new(false);

    /// Ends the question when the caller returns, however it returns.
    struct Question;

    impl Question {
        fn begin() -> Option<Self> {
            (!ASKING.swap(true, Ordering::SeqCst)).then_some(Self)
        }
    }

    impl Drop for Question {
        fn drop(&mut self) {
            ASKING.store(false, Ordering::SeqCst);
        }
    }

    pub fn offer(window: &tauri::WebviewWindow, shell: &Shell) {
        if shell.settings.manages_this_machine() && is_available() && is_on_claim_page(window, shell) {
            let _ = window.eval(format!("{}(window.__TAURI__);", BUTTON.trim_end()));
        }
    }

    pub fn enter(window: &tauri::WebviewWindow, shell: &Shell) -> Result<(), NotEntered> {
        // The window decides where it is, because a page could name any address.
        if !shell.settings.manages_this_machine() || !is_on_claim_page(window, shell) {
            return Err(NotEntered::saying(
                "The claim code is entered from the claim page of this computer's own Tabularr.",
            ));
        }
        let Some(_question) = Question::begin() else {
            return Err(NotEntered::saying("A window is asking for the password already."));
        };

        // Nobody is asked for a password a claimed install has no use for.
        match shell.endpoint.awaits_its_claim(ANSWER) {
            Ok(true) => {}
            Ok(false) => return Err(NotEntered::claimed()),
            Err(reason) => return Err(report(&ClaimRefusal::Unreachable(reason))),
        }

        let code = match ask() {
            Asked::Code(code) => code,
            // The helper found no file. The Server says whether that is a claim.
            Asked::Not(not) if not.claimed && shell.endpoint.awaits_its_claim(ANSWER) == Ok(true) => {
                return Err(NotEntered::saying(UNREADABLE));
            }
            Asked::Not(not) => return Err(not),
        };
        // The person may have left the page or claimed by hand while the question was up.
        if !is_on_claim_page(window, shell) {
            return Err(NotEntered::saying("The page was left, so the code was not entered."));
        }

        let landing =
            shell.endpoint.claim_as_the_package(&code.0, ANSWER).map_err(|refusal| report(&refusal))?;
        eprintln!("[shell] entered this install's claim code");
        if let Ok(url) = format!("{}{}", shell.endpoint.url().trim_end_matches('/'), landing).parse() {
            let _ = window.navigate(url);
        }

        Ok(())
    }

    /// The page's words for a refusal, with the reason in the shell's log. No reason holds the code.
    fn report(refusal: &ClaimRefusal) -> NotEntered {
        eprintln!("[shell] the claim code was not entered: {refusal:?}");

        refused(refusal)
    }

    fn is_available() -> bool {
        crate::pkexec::program().is_some() && Path::new(HELPER).is_file() && Path::new(POLICY).is_file()
    }

    fn is_on_claim_page(window: &tauri::WebviewWindow, shell: &Shell) -> bool {
        window.url().is_ok_and(|url| is_claim_page(&url, shell.endpoint.port()))
    }

    /// Ask polkit, then the helper.
    ///
    /// pkexec's own text agent is off, because it would ask in the terminal this window was
    /// started from, where nobody looks. The C locale keeps pkexec's words the ones `asked` reads.
    fn ask() -> Asked {
        let Some(pkexec) = crate::pkexec::program().filter(|_| is_available()) else {
            return Asked::Not(NotEntered::saying(
                "This computer cannot ask for an administrator's password. Enter the code above.",
            ));
        };

        let output = Command::new(pkexec)
            .arg("--disable-internal-agent")
            .arg(HELPER)
            .env("LC_ALL", "C")
            .stdin(Stdio::null())
            .output();
        match output {
            Ok(output) => asked(output.status.code(), &output.stdout, &String::from_utf8_lossy(&output.stderr)),
            Err(error) => {
                Asked::Not(NotEntered::saying(format!("pkexec could not be run ({error}). Enter the code above.")))
            }
        }
    }
}

#[cfg(test)]
mod tests {
    use super::*;
    use crate::endpoint::ClaimRefusal;

    fn not(code: Option<i32>, stderr: &str) -> String {
        match asked(code, b"", stderr) {
            Asked::Not(not) => not.said,
            Asked::Code(_) => panic!("no code was printed"),
        }
    }

    /// Only the claim page of the Server's own origin has the button and may ask.
    #[test]
    fn only_the_servers_claim_page_is_the_claim_page() {
        let at = |url: &str| is_claim_page(&url.parse().expect("a valid URL"), 7676);

        assert!(at("http://127.0.0.1:7676/claim"));
        assert!(at("http://127.0.0.1:7676/claim?next=%2F"));
        for url in [
            "http://127.0.0.1:7676/",
            "http://127.0.0.1:7676/claim/",
            "http://127.0.0.1:7676/claims",
            "http://127.0.0.1:7676/login#/claim",
            "http://127.0.0.1:7676/login?/claim",
            "http://127.0.0.1:7677/claim",
            "http://localhost:7676/claim",
            "https://127.0.0.1:7676/claim",
            "http://192.168.1.9:7676/claim",
            "tauri://localhost/claim",
        ] {
            assert!(!at(url), "{url}");
        }
    }

    /// Anything but one code is no code, so a helper's other output never reaches a form.
    #[test]
    fn only_a_whole_code_is_a_code() {
        assert_eq!(
            asked(Some(0), b"ABCD-EFGH-JKLM-NPQ2\n", ""),
            Asked::Code(ClaimCode("ABCD-EFGH-JKLM-NPQ2".into())),
        );
        for other in [
            "",
            "\n",
            "ABCD-EFGH-JKLM",
            "abcd-efgh-jklm-npqr",
            "ABCD-EFGH-JKLM-NPQR-STUV",
            "root:x:0:0\n",
            "ABCD-EFGH-JKLM-NPQ2\nmore",
        ] {
            assert!(matches!(asked(Some(0), other.as_bytes(), ""), Asked::Not(_)), "{other:?}");
        }
    }

    /// The code has no printed form, so no log line can carry it.
    #[test]
    fn the_code_cannot_be_printed() {
        let shown = format!("{:?}", asked(Some(0), b"ABCD-EFGH-JKLM-NPQ2\n", ""));

        assert!(!shown.contains("ABCD"), "{shown}");
    }

    /// Every way the question can end says what happened, and each in its own words.
    #[test]
    fn every_ending_says_what_happened() {
        let by_polkit = "Error executing command as another user: Not authorized\n\nThis incident has been reported.\n";
        let no_agent = "Error executing command as another user: No authentication agent found.\n";

        assert_eq!(not(Some(126), "Error executing command as another user: Request dismissed"), DISMISSED);
        assert_eq!(not(Some(127), by_polkit), NOT_AUTHORIZED);
        assert_eq!(not(Some(127), no_agent), NO_AGENT);
        assert_eq!(asked(Some(3), b"", ""), Asked::Not(NotEntered::claimed()));
        assert_eq!(
            not(Some(4), "Tabularr Server is not running.\n"),
            "The claim code could not be read. Tabularr Server is not running. Enter it above.",
        );
        assert_eq!(not(None, ""), UNREADABLE);
    }

    /// Each refusal of the Server is told apart.
    #[test]
    fn every_refusal_of_the_server_says_what_happened() {
        let said: std::collections::HashSet<String> = [
            ClaimRefusal::Answered(302),
            ClaimRefusal::Answered(401),
            ClaimRefusal::Answered(429),
            ClaimRefusal::Answered(500),
            ClaimRefusal::Unreachable("refused".into()),
        ]
        .iter()
        .map(|refusal| refused(refusal).said)
        .collect();

        assert_eq!(said.len(), 5);
        assert!(refused(&ClaimRefusal::Answered(302)).claimed);
        assert!(!refused(&ClaimRefusal::Answered(401)).claimed);
    }

    /// The button calls the command the shell registers, on the form the claim page renders.
    #[test]
    fn the_button_speaks_the_pages_and_the_shells_vocabulary() {
        let view = include_str!("../../src/Web/Views/pages/claim.php");

        assert!(BUTTON.contains("\n(function (tauri) {\n"), "the call passes one argument to it");
        assert!(BUTTON.trim_end().ends_with("})"));
        assert!(BUTTON.contains("invoke(\"enter_claim_code\")"));
        let refusal = serde_json::to_value(NotEntered::claimed()).expect("JSON");
        for key in ["said", "claimed"] {
            assert!(!refusal[key].is_null() && BUTTON.contains(&format!("error.{key}")), "{key}");
        }
        assert!(BUTTON.contains(r#"form.auth-form[action=\"/claim\"] input[name=\"code\"]"#));
        for word in ["class=\"auth-form\"", "name=\"code\""] {
            assert!(view.contains(word), "{word} is missing from the claim page");
        }
    }
}
