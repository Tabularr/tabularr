//! Closing the window is a reflex, so the close path asks the app first.
//!
//! The contract is docs/DESKTOP.md "Closing", and these four paths are its acceptance test:
//!
//!   * nothing running          the app stops, the window closes once the port is silent
//!   * a task running           the task is named, and the user picks from three options
//!   * the app cannot be asked  the reason is reported, "keep running" is the default
//!   * Windows is shutting down this window gets no vote, in `should_intervene`
//!
//! The ask runs in the page rather than here. `/ui/system/power/quit` is behind AuthGuard
//! and CSRF, and the signed-in session lives in a cookie the webview holds, so a request made
//! from this process would have to reproduce both while a `fetch` in the page already has
//! them. No cookie or token crosses into Rust.
//!
//! The busy question is drawn by the page too, in the app's own modal, because the page has
//! just answered when it is asked. The native dialog stays as the fallback for a page that
//! cannot draw it, and `await_busy_choice` decides when that is.

use std::sync::atomic::{AtomicBool, AtomicU64, Ordering};
use std::sync::mpsc::{Receiver, Sender};
use std::sync::Mutex;
use std::time::{Duration, Instant};

/// How long the page gets to answer before it is treated as unreachable.
///
/// The page always replies, including on its own failure, so this fires only when the page is
/// gone, wedged or not this shell's. It is long enough to cover a busy single-threaded server
/// and short enough that a stuck window is not a trap.
pub const ANSWER_TIMEOUT: Duration = Duration::from_secs(12);

/// How long the page gets to show the busy question before the native dialog asks it.
///
/// The page answered the quit request a moment earlier, so a live page shows the modal in
/// milliseconds. A silent one is wedged, reloading or gone. Once the page says it is showing
/// the question there is no bound, because the person is deciding.
pub const BUSY_SHOWN_TIMEOUT: Duration = Duration::from_secs(4);

/// How long to wait for the port to go silent after the app agreed to stop.
pub const DRAIN_ATTEMPTS: u32 = 30;
pub const DRAIN_INTERVAL: Duration = Duration::from_millis(500);

/// What the app said when asked to quit. Mirrors the JSON the page reads back.
#[derive(Debug, Clone, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase", tag = "verdict")]
pub enum Answer {
    /// It is stopping. Close the window once the port is silent.
    Quitting,
    /// Work is in progress, and `tasks` names it in the app's own wording.
    Busy { tasks: String },
    /// It could not be asked: no session, no page, or no answer.
    Unreachable { detail: String },
}

/// The busy question as the page receives it in `shell://quit-busy`.
#[derive(Debug, Clone, serde::Serialize)]
pub struct BusyQuestion {
    /// Which question this is. Every reply carries it back.
    pub id: u64,
    /// The running work in the app's own wording, as in `Answer::Busy`.
    pub tasks: String,
}

/// What the page says about the busy question, through `quit_busy_reply`.
#[derive(Debug, Clone, PartialEq, Eq, serde::Deserialize)]
#[serde(rename_all = "lowercase")]
pub enum BusyReply {
    /// The modal is on screen, so the native dialog is not needed.
    Shown,
    /// Quit Anyway.
    Quit,
    /// Keep Running.
    Keep,
    /// Cancel, Escape included.
    Cancel,
    /// The page could not draw the question.
    Unavailable,
}

/// The three answers to the busy question, whichever dialog asked it.
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
pub enum BusyChoice {
    /// Stop the app with `force=1`, which interrupts the running task.
    QuitAnyway,
    /// Close the window and leave the Server and its task running.
    KeepRunning,
    /// Keep the window open.
    Cancel,
}

/// What reaches the shell's wait while the page holds the busy question.
#[derive(Debug)]
pub enum BusySignal {
    /// The page replied.
    Reply(BusyReply),
    /// The window was closed again, so the page is asked whether it is still there.
    Recheck,
    /// The asking window started loading a page, which takes the modal with it.
    Lost,
}

/// The busy question the page holds, and where its replies go.
struct OpenBusyQuestion {
    id: u64,
    label: String,
    sender: Sender<BusySignal>,
}

/// Everything the close path has to remember between an event and its answer.
#[derive(Default)]
pub struct QuitState {
    /// Set once the decision is made, so the next CloseRequested stops intervening.
    agreed: AtomicBool,
    /// Set once the app has been told to stop and this window is only waiting for it.
    stopping: AtomicBool,
    /// Guards against a second close while the first is still being answered.
    in_flight: AtomicBool,
    /// Where a `quit_verdict` invocation delivers the page's answer.
    pending: Mutex<Option<Sender<Answer>>>,
    /// The busy question the page is asked, while the shell waits on it.
    busy: Mutex<Option<OpenBusyQuestion>>,
    /// The last busy question's id, so a late reply to an earlier one is told apart.
    last_busy_id: AtomicU64,
}

impl QuitState {
    pub fn agreed(&self) -> bool {
        self.agreed.load(Ordering::SeqCst)
    }

    pub fn agree(&self) {
        self.agreed.store(true, Ordering::SeqCst);
    }

    pub fn is_stopping(&self) -> bool {
        self.stopping.load(Ordering::SeqCst)
    }

    pub fn mark_stopping(&self) {
        self.stopping.store(true, Ordering::SeqCst);
    }

    /// True when this call claimed the in-flight slot; false when one is already running.
    pub fn claim(&self) -> bool {
        !self.in_flight.swap(true, Ordering::SeqCst)
    }

    pub fn release(&self) {
        self.in_flight.store(false, Ordering::SeqCst);
    }

    /// Arm the slot a `quit_verdict` invocation will deliver into.
    pub fn expect_answer(&self) -> Receiver<Answer> {
        let (sender, receiver) = std::sync::mpsc::channel();
        *self.pending.lock().expect("quit slot poisoned") = Some(sender);

        receiver
    }

    /// Deliver the page's answer. Returns false when nothing was waiting for it.
    pub fn deliver(&self, answer: Answer) -> bool {
        let taken = self.pending.lock().expect("quit slot poisoned").take();

        match taken {
            Some(sender) => sender.send(answer).is_ok(),
            None => false,
        }
    }

    /// Wait for the page, or give up and call it unreachable.
    pub fn await_answer(&self, receiver: &Receiver<Answer>) -> Answer {
        match receiver.recv_timeout(ANSWER_TIMEOUT) {
            Ok(answer) => answer,
            Err(_) => Answer::Unreachable {
                detail: UNANSWERED.into(),
            },
        }
    }

    /// Open a busy question for the window `label` and return its id and its signals.
    pub fn open_busy_question(&self, label: &str) -> (u64, Receiver<BusySignal>) {
        let id = self.last_busy_id.fetch_add(1, Ordering::SeqCst) + 1;
        let (sender, receiver) = std::sync::mpsc::channel();
        *self.busy.lock().expect("busy slot poisoned") = Some(OpenBusyQuestion {
            id,
            label: label.to_string(),
            sender,
        });

        (id, receiver)
    }

    /// Forget the question `id`, so a later reply to it is dropped.
    pub fn close_busy_question(&self, id: u64) {
        let mut slot = self.busy.lock().expect("busy slot poisoned");
        if slot.as_ref().is_some_and(|open| open.id == id) {
            *slot = None;
        }
    }

    /// Deliver the page's reply to question `id`. Returns false when that question is not open.
    pub fn reply_to_busy_question(&self, id: u64, reply: BusyReply) -> bool {
        self.signal_busy_question(|open| open.id == id, BusySignal::Reply(reply))
    }

    /// Ask the page again whether it still shows the question, after a second close.
    pub fn recheck_busy_question(&self) -> bool {
        self.signal_busy_question(|_| true, BusySignal::Recheck)
    }

    /// The window `label` started loading a page, so a question it held is gone.
    pub fn lose_busy_question(&self, label: &str) -> bool {
        self.signal_busy_question(|open| open.label == label, BusySignal::Lost)
    }

    fn signal_busy_question(&self, matches: impl Fn(&OpenBusyQuestion) -> bool, signal: BusySignal) -> bool {
        let slot = self.busy.lock().expect("busy slot poisoned");

        match slot.as_ref() {
            Some(open) if matches(open) => open.sender.send(signal).is_ok(),
            _ => false,
        }
    }
}

/// Wait for the page's answer to the busy question, or None when the native dialog must ask.
///
/// `ask` sends the question to the page and reports whether it was delivered. It runs once at
/// the start and again on every recheck. The page must say it shows the question within
/// `shown_within` of each ask, and after that the wait has no bound, because a person is
/// deciding. Nothing leaves the window waiting on a page that is gone: a recheck from a second
/// close, a page load in the window and a closed channel each end the wait or bound it again.
pub fn await_busy_choice(
    receiver: &Receiver<BusySignal>,
    shown_within: Duration,
    mut ask: impl FnMut() -> bool,
) -> Option<BusyChoice> {
    if !ask() {
        return None;
    }
    let mut deadline = Some(Instant::now() + shown_within);

    loop {
        let signal = match deadline {
            Some(at) => receiver.recv_timeout(at.saturating_duration_since(Instant::now())).ok()?,
            None => receiver.recv().ok()?,
        };

        match signal {
            BusySignal::Reply(BusyReply::Shown) => deadline = None,
            BusySignal::Reply(BusyReply::Quit) => return Some(BusyChoice::QuitAnyway),
            BusySignal::Reply(BusyReply::Keep) => return Some(BusyChoice::KeepRunning),
            BusySignal::Reply(BusyReply::Cancel) => return Some(BusyChoice::Cancel),
            BusySignal::Reply(BusyReply::Unavailable) | BusySignal::Lost => return None,
            BusySignal::Recheck => {
                if !ask() {
                    return None;
                }
                deadline.get_or_insert_with(|| Instant::now() + shown_within);
            }
        }
    }
}

/// Windows going down is the one close this window does not intervene in.
///
/// Every other path cancels the close so it can ask something first. During a logoff or a
/// shutdown that cancel is what puts this app on the "these apps are preventing you from
/// signing out" screen, and the question cannot be answered anyway. The page may already be
/// gone, and a dialog needs somebody still sitting at a desktop that is being torn down.
///
/// Nothing is stopped on that path either. The server is a scheduled task inside this user's
/// session, so ending the session takes it too, and an interrupted task is journaled and
/// reconciled on the next start.
///
/// Nothing is latched when it happens. On Windows this can run twice in a real shutdown, and
/// a flag set here would have to survive the gap. Measured on the C# shell, latching made the
/// next close skip the quit, so a shutdown the user then canceled left the window unable to
/// stop the app it owns.
pub fn should_intervene(windows_is_shutting_down: bool) -> bool {
    !windows_is_shutting_down
}

/// The three-way question for the native dialog, in the wording the C# shell arrived at.
///
/// It asks only when the page cannot draw its own, which `busyQuestionOptions` in
/// desktop-shell.js words for the app's dialog.
///
/// The default is Keep Running, because it is the only one of the three that cannot lose work.
pub struct BusyPrompt {
    pub message: String,
    pub quit_anyway: String,
    pub keep_running: String,
    pub cancel: String,
}

impl BusyPrompt {
    /// The buttons in the order the native dialog adds them.
    ///
    /// The first is the one Enter presses on every system: Windows gives a task dialog that names
    /// no default button its first, AppKit gives the first button of an alert the Return key, and
    /// GTK gives the first one the keyboard focus. So the first must be the one that loses no work.
    pub fn buttons_in_order(&self) -> [String; 3] {
        [self.keep_running.clone(), self.quit_anyway.clone(), self.cancel.clone()]
    }
}

pub fn busy_prompt(tasks: &str) -> BusyPrompt {
    let what = if tasks.trim().is_empty() {
        "Work is still running.".to_string()
    } else {
        format!("{tasks} still running.")
    };

    BusyPrompt {
        message: format!("{what}\n\nQuitting now interrupts it."),
        quit_anyway: "Quit Anyway".into(),
        keep_running: "Keep Running".into(),
        cancel: "Cancel".into(),
    }
}

/// The likely reason when the page gave none, which is what a timeout means.
pub const UNANSWERED: &str = "The window may be signed out, or its page may still be loading.";

/// The question for a close the page could not answer.
///
/// A native dialog has one block of text, so the layout is two short paragraphs: what
/// happened and why, then the question. A long sentence wraps unevenly in the dialog's width.
/// The three answers to the question about an app that could not be asked, in the order the native
/// dialog adds them.
///
/// Enter presses the first. The dialog plugin reports a dismissed dialog, Escape included, as the
/// last one, so a question of two whose last one stops the app would stop it on Escape.
pub const UNREACHABLE_BUTTONS: [&str; 3] = ["Keep Running", "Stop Anyway", "Cancel"];

pub fn unreachable_prompt(detail: &str) -> String {
    let reason = if detail.trim().is_empty() { UNANSWERED } else { detail.trim() };

    format!(
        "Tabularr could not be asked to stop. {reason}\n\n\
         Stop it anyway? A running task stops, and you can run it again later."
    )
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_shutdown_is_the_one_case_that_is_not_intervened_in() {
        assert!(should_intervene(false));
        assert!(!should_intervene(true));
    }

    #[test]
    fn the_in_flight_slot_is_claimed_once() {
        let state = QuitState::default();
        assert!(state.claim(), "the first close claims it");
        assert!(!state.claim(), "a second close while one is in flight does not");
        state.release();
        assert!(state.claim(), "and it is claimable again afterwards");
    }

    #[test]
    fn an_answer_reaches_the_waiter() {
        let state = QuitState::default();
        let receiver = state.expect_answer();

        assert!(state.deliver(Answer::Quitting));
        assert_eq!(state.await_answer(&receiver), Answer::Quitting);
    }

    #[test]
    fn an_answer_nobody_asked_for_is_dropped_rather_than_stored() {
        let state = QuitState::default();

        assert!(
            !state.deliver(Answer::Quitting),
            "a stray verdict must not be held and applied to the NEXT close"
        );
    }

    #[test]
    fn the_slot_is_consumed_so_one_ask_takes_one_answer() {
        let state = QuitState::default();
        let receiver = state.expect_answer();

        assert!(state.deliver(Answer::Quitting));
        assert!(!state.deliver(Answer::Quitting), "the slot is emptied by the first");
        assert_eq!(state.await_answer(&receiver), Answer::Quitting);
    }

    /// The busy wording carries which button is which, because a native dialog's own
    /// Yes/No/Cancel labels cannot.
    #[test]
    fn the_busy_prompt_names_the_task() {
        let prompt = busy_prompt("Library Scan is");

        assert!(prompt.message.contains("Library Scan is still running."));
        assert!(prompt.message.contains("interrupts it"));
        assert_eq!(prompt.quit_anyway, "Quit Anyway");
    }

    /// Enter presses the first button on every system, and it must not interrupt a task.
    #[test]
    fn enter_keeps_the_task_running() {
        let prompt = busy_prompt("Library Scan is");
        let [first, second, third] = prompt.buttons_in_order();

        assert_eq!(first, "Keep Running");
        assert_eq!(second, "Quit Anyway");
        assert_eq!(third, "Cancel");
    }

    /// Enter presses the first button, and a dismissed dialog reads as the last.
    #[test]
    fn enter_and_escape_leave_an_unreachable_app_running() {
        let [first, second, last] = UNREACHABLE_BUTTONS;

        assert_eq!(first, "Keep Running");
        assert_eq!(second, "Stop Anyway");
        assert_eq!(last, "Cancel");
    }

    /// The prompt fails closed. The endpoint answers `busy` with an empty task list when it
    /// could not find out, and "Work is still running." is the accurate reading of that.
    #[test]
    fn the_busy_prompt_still_warns_when_the_tasks_are_unknown() {
        let prompt = busy_prompt("   ");

        assert!(prompt.message.contains("Work is still running."));
    }

    #[test]
    fn the_unreachable_prompt_includes_a_detail_when_there_is_one() {
        assert!(unreachable_prompt("HTTP 401").contains(" stop. HTTP 401\n\n"));
        assert!(!unreachable_prompt("").contains("\n\n\n"));
    }

    /// Two short paragraphs: what happened and why, then the question. A page that gave no
    /// reason, which is what a timeout is, gets the likely one.
    #[test]
    fn the_unreachable_prompt_is_two_short_paragraphs() {
        let opening = "Tabularr could not be asked to stop. ";

        for detail in ["", "  ", "HTTP 401", UNANSWERED] {
            let prompt = unreachable_prompt(detail);
            let paragraphs: Vec<&str> = prompt.split("\n\n").collect();

            assert_eq!(paragraphs.len(), 2, "{prompt:?}");
            assert!(paragraphs[0].starts_with(opening), "{prompt:?}");
            assert!(!paragraphs[0][opening.len()..].trim().is_empty(), "{prompt:?}");
            assert!(paragraphs[1].starts_with("Stop it anyway?"), "{prompt:?}");
            assert!(!prompt.contains(" - ") && !prompt.contains(';'), "{prompt:?}");
        }
        assert!(unreachable_prompt("").starts_with(&format!("{opening}{UNANSWERED}\n\n")));
    }

    /// A page that is asked the busy question and says nothing falls back to the native
    /// dialog within the bound, rather than leaving the window waiting.
    #[test]
    fn a_page_that_never_shows_the_question_falls_back() {
        let state = QuitState::default();
        let (_, receiver) = state.open_busy_question("main");
        let started = std::time::Instant::now();

        let outcome = await_busy_choice(&receiver, Duration::from_millis(50), || true);

        assert_eq!(outcome, None);
        assert!(started.elapsed() < Duration::from_secs(2));
    }

    #[test]
    fn a_question_the_page_could_not_reach_falls_back_at_once() {
        let state = QuitState::default();
        let (_, receiver) = state.open_busy_question("main");

        assert_eq!(await_busy_choice(&receiver, Duration::from_secs(30), || false), None);
    }

    /// Once the page shows the question, the person may take as long as they like. The page
    /// says Shown while it is asked, before the bound starts, so a machine slow to start a
    /// thread cannot make the bound run out first, and the choice comes well past the bound.
    #[test]
    fn a_shown_question_waits_for_the_choice_past_the_bound() {
        let state = std::sync::Arc::new(QuitState::default());
        let (id, receiver) = state.open_busy_question("main");

        let outcome = await_busy_choice(&receiver, Duration::from_millis(40), || {
            assert!(state.reply_to_busy_question(id, BusyReply::Shown));
            let page = state.clone();
            std::thread::spawn(move || {
                std::thread::sleep(Duration::from_millis(150));
                assert!(page.reply_to_busy_question(id, BusyReply::Keep));
            });
            true
        });

        assert_eq!(outcome, Some(BusyChoice::KeepRunning));
    }

    #[test]
    fn each_reply_maps_to_the_choice_the_native_dialog_offers() {
        for (reply, choice) in [
            (BusyReply::Quit, Some(BusyChoice::QuitAnyway)),
            (BusyReply::Keep, Some(BusyChoice::KeepRunning)),
            (BusyReply::Cancel, Some(BusyChoice::Cancel)),
            (BusyReply::Unavailable, None),
        ] {
            let state = QuitState::default();
            let (id, receiver) = state.open_busy_question("main");
            state.reply_to_busy_question(id, BusyReply::Shown);
            state.reply_to_busy_question(id, reply.clone());

            assert_eq!(await_busy_choice(&receiver, Duration::from_secs(5), || true), choice, "{reply:?}");
        }
    }

    /// A reply carries the question's id, so a late answer to an earlier close cannot decide
    /// this one.
    #[test]
    fn a_reply_to_an_earlier_question_is_dropped() {
        let state = QuitState::default();
        let (old, _) = state.open_busy_question("main");
        state.close_busy_question(old);
        let (id, receiver) = state.open_busy_question("main");

        assert_ne!(old, id);
        assert!(!state.reply_to_busy_question(old, BusyReply::Quit));
        assert!(state.reply_to_busy_question(id, BusyReply::Cancel));
        assert_eq!(
            await_busy_choice(&receiver, Duration::from_secs(5), || true),
            Some(BusyChoice::Cancel)
        );
    }

    /// The page reloading takes its modal with it, so the native dialog asks instead.
    #[test]
    fn a_page_load_in_the_asking_window_falls_back() {
        let state = QuitState::default();
        let (id, receiver) = state.open_busy_question("main");
        state.reply_to_busy_question(id, BusyReply::Shown);

        assert!(!state.lose_busy_question("win-2"), "another window's load is not this page");
        assert!(state.lose_busy_question("main"));
        assert_eq!(await_busy_choice(&receiver, Duration::from_secs(5), || true), None);
    }

    /// A second close while the question is up asks the page again. A page that answers
    /// keeps the question, and one that stays silent hands it to the native dialog.
    #[test]
    fn a_second_close_rechecks_the_page() {
        let asked = std::sync::atomic::AtomicU32::new(0);

        let state = QuitState::default();
        let (id, receiver) = state.open_busy_question("main");
        state.reply_to_busy_question(id, BusyReply::Shown);
        assert!(state.recheck_busy_question());
        let outcome = await_busy_choice(&receiver, Duration::from_millis(50), || {
            asked.fetch_add(1, Ordering::SeqCst);
            true
        });
        assert_eq!(outcome, None, "a silent page falls back");
        assert_eq!(asked.load(Ordering::SeqCst), 2, "asked once, then once more on the recheck");

        asked.store(0, Ordering::SeqCst);
        let state = QuitState::default();
        let (id, receiver) = state.open_busy_question("main");
        state.reply_to_busy_question(id, BusyReply::Shown);
        state.recheck_busy_question();
        state.reply_to_busy_question(id, BusyReply::Shown);
        state.reply_to_busy_question(id, BusyReply::Cancel);
        let outcome = await_busy_choice(&receiver, Duration::from_millis(50), || {
            asked.fetch_add(1, Ordering::SeqCst);
            true
        });
        assert_eq!(outcome, Some(BusyChoice::Cancel), "a page that answers keeps the question");
        assert_eq!(asked.load(Ordering::SeqCst), 2);

        state.close_busy_question(id);
        assert!(!state.recheck_busy_question(), "nothing is open once it is closed");
    }

    #[test]
    fn a_recheck_with_no_question_open_does_nothing() {
        let state = QuitState::default();

        assert!(!state.recheck_busy_question());
        assert!(!state.lose_busy_question("main"));
        assert!(!state.reply_to_busy_question(1, BusyReply::Shown));
    }

    /// The reply names belong to the page, so a rename on the JS side fails here.
    #[test]
    fn busy_replies_deserialize_from_what_the_page_sends() {
        for (wire, reply) in [
            ("shown", BusyReply::Shown),
            ("quit", BusyReply::Quit),
            ("keep", BusyReply::Keep),
            ("cancel", BusyReply::Cancel),
            ("unavailable", BusyReply::Unavailable),
        ] {
            let parsed: BusyReply = serde_json::from_str(&format!("\"{wire}\"")).unwrap();
            assert_eq!(parsed, reply);
        }

        let asked = serde_json::to_value(BusyQuestion { id: 7, tasks: "Library Scan is".into() }).unwrap();
        assert_eq!(asked, serde_json::json!({"id": 7, "tasks": "Library Scan is"}));
    }

    /// The wire shape belongs to the page, so a rename on the JS side fails here.
    #[test]
    fn verdicts_deserialize_from_what_the_page_sends() {
        let quitting: Answer = serde_json::from_str(r#"{"verdict":"quitting"}"#).unwrap();
        assert_eq!(quitting, Answer::Quitting);

        let busy: Answer =
            serde_json::from_str(r#"{"verdict":"busy","tasks":"Library Scan is"}"#).unwrap();
        assert_eq!(busy, Answer::Busy { tasks: "Library Scan is".into() });

        let unreachable: Answer =
            serde_json::from_str(r#"{"verdict":"unreachable","detail":"HTTP 401"}"#).unwrap();
        assert_eq!(unreachable, Answer::Unreachable { detail: "HTTP 401".into() });
    }
}
