//! Starting and stopping the Linux Server from the window, through polkit.
//!
//! The Server is the package's systemd unit, and starting or stopping it needs an administrator.
//! The window runs `pkexec` on a helper the package installs, and polkit asks for an
//! administrator's password under the action the package also installs. The helper takes
//! `start` or `stop` and nothing else, so the action allows those two verbs on that one unit
//! rather than any `systemctl` command. See docs/DESKTOP.md "Linux".
//!
//! Without `pkexec`, the helper or the action, the window says how to start the Server from a
//! terminal, as it did before L4.
//!
//! On macOS the Server is the user's own launchd agent, so the menu bar icon starts it through
//! `launch_agent.rs` and stops it with the power intent, and neither asks a password.

#[cfg(target_os = "linux")]
use std::path::Path;
use std::sync::atomic::{AtomicBool, Ordering};
#[cfg(target_os = "linux")]
use std::process::Command;

#[cfg(target_os = "linux")]
use crate::pkexec;

/// The helper `pkexec` runs as root. The package installs it root-owned at 0755.
#[cfg(target_os = "linux")]
pub const HELPER: &str = "/opt/tabularr/desktop/tabularr-service";

/// Where the package installs the polkit action, whose id is the AppStream component id followed
/// by `.manage-service`.
#[cfg(target_os = "linux")]
pub const POLICY: &str = "/usr/share/polkit-1/actions/com.tabularr.tabularr.manage-service.policy";

/// What to do to the Server.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum Verb {
    Start,
    Stop,
}

impl Verb {
    /// The word the helper takes.
    #[cfg_attr(target_os = "macos", allow(dead_code))]
    pub fn word(self) -> &'static str {
        match self {
            Self::Start => "start",
            Self::Stop => "stop",
        }
    }
}

/// How a request ended.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum Outcome {
    /// systemd carried it out.
    Done,
    /// The person closed the password dialog, which is an answer rather than a failure.
    #[cfg_attr(target_os = "macos", allow(dead_code))]
    Dismissed,
    /// It did not happen, with the sentence the page shows.
    Failed(String),
}

/// The command a person types instead, named wherever the window cannot do it.
#[cfg(target_os = "linux")]
pub const TERMINAL_START: &str = "sudo systemctl start tabularr";
#[cfg(target_os = "linux")]
pub const TERMINAL_STOP: &str = "sudo systemctl stop tabularr";

/// Whether the window can start and stop the Server on this machine.
#[cfg(target_os = "linux")]
pub fn is_available() -> bool {
    pkexec::program().is_some() && Path::new(HELPER).is_file() && Path::new(POLICY).is_file()
}

/// Whether systemd runs the unit, which it does too while the Server waits for a port or is
/// tried again. Any account may ask.
#[cfg(target_os = "linux")]
pub fn is_active() -> bool {
    Command::new("systemctl")
        .args(["is-active", "--quiet", "tabularr.service"])
        .stdin(std::process::Stdio::null())
        .status()
        .is_ok_and(|status| status.success())
}

/// Ask polkit, then systemd. It blocks until both answer, which for a stop includes the
/// Server's drain, so it runs off the main thread.
#[cfg(target_os = "linux")]
pub fn request(verb: Verb) -> Outcome {
    let Some(pkexec) = pkexec::program().filter(|_| is_available()) else {
        return Outcome::Failed(unavailable(verb));
    };

    match Command::new(pkexec).arg(HELPER).arg(verb.word()).output() {
        Ok(output) => outcome_of(verb, output.status.code(), &String::from_utf8_lossy(&output.stderr)),
        Err(error) => Outcome::Failed(format!("pkexec could not be run ({error}).\n\n{}", unavailable(verb))),
    }
}

/// Read `pkexec`'s exit code. The helper passes `systemctl`'s own code and words through.
#[cfg(target_os = "linux")]
pub fn outcome_of(verb: Verb, code: Option<i32>, said: &str) -> Outcome {
    let said = said.trim();

    match code {
        Some(0) => Outcome::Done,
        Some(pkexec::DISMISSED) => Outcome::Dismissed,
        Some(pkexec::NOT_AUTHORIZED) => Outcome::Failed(format!(
            "Your account was not allowed to {} Tabularr Server.{}\n\nFrom a terminal:\n{}",
            verb.word(),
            match refusal_reason(said) {
                reason if reason.is_empty() => String::new(),
                reason => format!("\n\n{reason}"),
            },
            terminal(verb),
        )),
        _ if said.is_empty() => Outcome::Failed(format!("systemd could not {} Tabularr Server.", verb.word())),
        _ => Outcome::Failed(format!("systemd could not {} Tabularr Server.\n\n{said}", verb.word())),
    }
}

/// What pkexec printed beside a refusal, without the two lines that say only that it refused.
/// The second one, about an incident, is reported to nobody a home user knows.
#[cfg(target_os = "linux")]
fn refusal_reason(said: &str) -> String {
    said.lines()
        .map(str::trim)
        .filter(|line| {
            !line.is_empty()
                && *line != "Error executing command as another user: Not authorized"
                && *line != "This incident has been reported."
        })
        .collect::<Vec<_>>()
        .join("\n")
}

/// The sentence for a machine where the window cannot ask polkit.
#[cfg(target_os = "linux")]
pub fn unavailable(verb: Verb) -> String {
    format!("Tabularr Server can be {} from a terminal:\n{}", past(verb), terminal(verb))
}

/// The agent is this app's own when it carries a Server, or when one is registered already.
#[cfg(target_os = "macos")]
pub fn is_available() -> bool {
    crate::launch_agent::is_registered() || crate::launch_agent::bundled_program().is_some()
}

/// How long a stop waits for the Server to drain and close its port, the agent's `ExitTimeOut`.
#[cfg(target_os = "macos")]
const STOP_WAIT: std::time::Duration = std::time::Duration::from_secs(45);

/// Start the agent, or ask the Server to stop and wait until its port closes. It blocks, so it
/// runs off the main thread.
#[cfg(target_os = "macos")]
pub fn request(verb: Verb) -> Outcome {
    let endpoint = crate::endpoint::Endpoint::resolve(None);

    match verb {
        Verb::Start => match crate::launch_agent::start() {
            Ok(None) => Outcome::Done,
            Ok(Some(said)) => Outcome::Failed(said),
            Err(error) => Outcome::Failed(format!("launchctl could not be run ({error}).")),
        },
        Verb::Stop => {
            if let Err(error) = endpoint.request_shutdown() {
                return Outcome::Failed(format!("Tabularr Server could not be asked to stop ({error})."));
            }
            let asked_at = std::time::Instant::now();
            while asked_at.elapsed() < STOP_WAIT {
                if !endpoint.is_held_by_the_server(std::time::Duration::from_millis(300)) {
                    return Outcome::Done;
                }
                std::thread::sleep(std::time::Duration::from_millis(250));
            }

            Outcome::Failed(format!("Tabularr Server was asked to stop and still answers after {} seconds.", STOP_WAIT.as_secs()))
        }
    }
}

#[cfg(target_os = "linux")]
fn past(verb: Verb) -> &'static str {
    match verb {
        Verb::Start => "started",
        Verb::Stop => "stopped",
    }
}

#[cfg(target_os = "linux")]
fn terminal(verb: Verb) -> &'static str {
    match verb {
        Verb::Start => TERMINAL_START,
        Verb::Stop => TERMINAL_STOP,
    }
}

/// The tray's Stop Server while it runs, so the windows hear one report of it.
///
/// systemd closes the Server's port as soon as the stop begins, and `systemctl stop` returns
/// when the Server has drained, seconds later. The watcher sees the closed port first, and
/// whichever of the two reports it first tells the windows the Server is stopping. A second
/// report would repaint an overlay that already says the Server is not running.
#[derive(Default)]
pub struct TrayStop {
    running: AtomicBool,
    told: AtomicBool,
}

impl TrayStop {
    pub fn begin(&self) {
        self.told.store(false, Ordering::SeqCst);
        self.running.store(true, Ordering::SeqCst);
    }

    pub fn end(&self) {
        self.running.store(false, Ordering::SeqCst);
    }

    pub fn is_running(&self) -> bool {
        self.running.load(Ordering::SeqCst)
    }

    /// Whether the caller is the one to tell the windows, which is true once per stop.
    pub fn claim(&self) -> bool {
        !self.told.swap(true, Ordering::SeqCst)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn one_stop_is_reported_once() {
        let stop = TrayStop::default();
        assert!(!stop.is_running());

        stop.begin();
        assert!(stop.is_running());
        assert!(stop.claim(), "The first to see the stop tells the windows.");
        assert!(!stop.claim(), "The second report would repaint the not-running overlay.");
        stop.end();
        assert!(!stop.is_running());

        stop.begin();
        assert!(stop.claim(), "The next stop is reported again.");
    }

    /// The helper takes these two words and refuses any other.
    #[test]
    fn the_verbs_are_the_words_the_helper_takes() {
        assert_eq!(Verb::Start.word(), "start");
        assert_eq!(Verb::Stop.word(), "stop");
    }

    /// A closed password dialog is the person's answer, and the window shows no error for it.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_closed_password_dialog_is_not_a_failure() {
        assert_eq!(outcome_of(Verb::Start, Some(0), ""), Outcome::Done);
        assert_eq!(outcome_of(Verb::Start, Some(126), "Error"), Outcome::Dismissed);
    }

    /// A refusal names the terminal command, which works where polkit said no.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_refusal_names_the_terminal_command() {
        let Outcome::Failed(said) = outcome_of(Verb::Stop, Some(127), "No authentication agent found.") else {
            panic!("a refusal is a failure");
        };
        assert!(said.contains("No authentication agent found."), "{said}");
        assert!(said.contains(TERMINAL_STOP), "{said}");
    }

    /// pkexec's own two lines say nothing the first line does not, and one says it was reported.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_refusal_leaves_out_pkexecs_own_lines() {
        let said = "Error executing command as another user: Not authorized\n\nThis incident has been reported.\n";
        assert_eq!(
            outcome_of(Verb::Start, Some(127), said),
            Outcome::Failed(
                "Your account was not allowed to start Tabularr Server.\n\nFrom a terminal:\nsudo systemctl start tabularr".into()
            ),
        );
    }

    /// systemd's own words reach the page, because they say which unit failed and why.
    #[cfg(target_os = "linux")]
    #[test]
    fn a_systemd_failure_carries_its_own_words() {
        let Outcome::Failed(said) = outcome_of(Verb::Start, Some(1), "Job for tabularr.service failed.\n") else {
            panic!("a non-zero exit is a failure");
        };
        assert!(said.ends_with("Job for tabularr.service failed."), "{said}");
        assert!(matches!(outcome_of(Verb::Start, None, ""), Outcome::Failed(_)), "killed by a signal");
    }

    /// The action id is the AppStream component id with `.manage-service`.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_action_is_named_for_the_component() {
        assert!(POLICY.ends_with("/com.tabularr.tabularr.manage-service.policy"));
    }
}
