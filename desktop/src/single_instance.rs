//! One window process for each account on macOS.
//!
//! tauri-plugin-single-instance names its socket `/tmp/<identifier>_si.sock` on macOS. Every
//! account on a Mac shares `/tmp`, and its sticky bit lets only the account that made a file there
//! remove it, so a socket that another account left behind can be neither reached nor replaced. The plugin then
//! lets every launch run as a process of its own, with its own window and its own menu bar icon,
//! which is how a second launch was measured on the rented Mac. Any other account could also
//! listen on that name and read this account's launch arguments.
//!
//! This module keeps the plugin's contract in the account's own temporary folder, which macOS
//! makes for each account and lets only that account enter. The first process takes an exclusive
//! `flock` on a lock file there and listens on a socket beside it. A later process finds the lock
//! taken, sends its working folder and its arguments over the socket in the plugin's format, waits
//! until the first process has read them, and exits. The kernel lets go of the lock when the first process ends, however it ends, so a socket
//! that a crash left behind is replaced by the next launch rather than blocking it. Windows and
//! Linux keep the plugin, whose named mutex and session bus name already belong to one account.

use std::ffi::OsString;
use std::fs::{File, OpenOptions};
use std::io::{ErrorKind, Read, Write};
use std::os::fd::AsRawFd;
use std::os::unix::ffi::OsStringExt;
use std::os::unix::fs::OpenOptionsExt;
use std::os::unix::net::{UnixListener, UnixStream};
use std::path::{Path, PathBuf};
use std::time::{Duration, Instant};

/// How long a later launch keeps trying the socket, because the first process takes the lock a
/// moment before it listens.
const HAND_ON_WAIT: Duration = Duration::from_secs(10);

/// How long the first process waits for a later launch to finish writing its arguments.
const READ_WAIT: Duration = Duration::from_secs(5);

/// The most bytes a later launch may send: macOS's ARG_MAX, the most a program's arguments and
/// environment together may hold, so a real launch always fits.
const LAUNCH_LIMIT: usize = 1024 * 1024;

/// How this launch stands with the account's other Tabularr window processes.
pub enum Claim {
    /// This is the account's first window process. It keeps the value and serves it once the
    /// app is built.
    First(Instance),
    /// A running process took this launch's arguments, so this process exits.
    HandedOn,
    /// Nothing could be checked, and this launch runs on its own as it did before this module.
    Unchecked(String),
}

/// The lock and the socket of the first process.
pub struct Instance {
    lock: File,
    listener: UnixListener,
}

impl Instance {
    /// Answer every later launch for the rest of this process, on a thread of its own.
    ///
    /// `on_launch` gets the later launch's whole argument list, its own path first, as the
    /// plugin's callback does. The thread keeps the lock, and it never ends, so the lock is held
    /// until the process exits.
    pub fn serve(self, on_launch: impl Fn(Vec<String>) + Send + 'static) {
        std::thread::spawn(move || {
            let _lock = self.lock;
            for stream in self.listener.incoming() {
                let Ok(mut stream) = stream else {
                    continue;
                };
                if let Some(args) = read_launch(&mut stream) {
                    on_launch(args);
                }
            }
        });
    }
}

/// Take this account's window lock, or hand this launch to the process that holds it.
pub fn claim() -> Claim {
    let Some(folder) = account_temp_folder() else {
        return Claim::Unchecked("macOS named no temporary folder for this account".into());
    };
    let cwd = std::env::current_dir().unwrap_or_default().to_string_lossy().into_owned();
    let args: Vec<String> = std::env::args().collect();

    claim_in(&folder, crate::settings::MAC_SHELL_ID, &cwd, &args, HAND_ON_WAIT)
}

/// [`claim`] in `folder`, under `name`, for tests that use a folder of their own.
pub fn claim_in(folder: &Path, name: &str, cwd: &str, args: &[String], wait: Duration) -> Claim {
    let (lock_path, socket_path) = paths_in(folder, name);
    let lock = match OpenOptions::new().read(true).write(true).create(true).truncate(false).mode(0o600).open(&lock_path) {
        Ok(lock) => lock,
        Err(error) => return Claim::Unchecked(format!("the lock file could not be opened ({error})")),
    };

    // SAFETY: flock reads only the descriptor, which `lock` keeps open for this call.
    if unsafe { libc::flock(lock.as_raw_fd(), libc::LOCK_EX | libc::LOCK_NB) } != 0 {
        let error = std::io::Error::last_os_error();
        if error.kind() != ErrorKind::WouldBlock {
            return Claim::Unchecked(format!("the lock could not be taken ({error})"));
        }

        return match hand_on(&socket_path, cwd, args, wait) {
            Ok(()) => Claim::HandedOn,
            Err(error) => Claim::Unchecked(format!("the running window did not take this launch ({error})")),
        };
    }

    // The lock is this process's, so a socket file still there belongs to a process that ended.
    match std::fs::remove_file(&socket_path) {
        Ok(()) => {}
        Err(error) if error.kind() == ErrorKind::NotFound => {}
        Err(error) => return Claim::Unchecked(format!("an old socket could not be removed ({error})")),
    }
    match UnixListener::bind(&socket_path) {
        Ok(listener) => Claim::First(Instance { lock, listener }),
        Err(error) => Claim::Unchecked(format!("the socket could not be opened ({error})")),
    }
}

/// The lock file and the socket for `name` in `folder`.
fn paths_in(folder: &Path, name: &str) -> (PathBuf, PathBuf) {
    (folder.join(format!("{name}.lock")), folder.join(format!("{name}.sock")))
}

/// Send this launch's working folder and arguments to the first process, in the plugin's format:
/// the folder, two NUL bytes, then the arguments joined by NUL bytes.
///
/// The connection stays open until the first process has read the launch and closed its end,
/// because macOS refuses to hand the first process a connection whose sender closed it before
/// the first process took it, and drops what was sent with it. Shutting down only the sending
/// side still tells the first process where the launch ends.
fn hand_on(socket: &Path, cwd: &str, args: &[String], wait: Duration) -> std::io::Result<()> {
    let deadline = Instant::now() + wait;
    let mut stream = loop {
        match UnixStream::connect(socket) {
            Ok(stream) => break stream,
            Err(error) if Instant::now() >= deadline => return Err(error),
            Err(_) => std::thread::sleep(Duration::from_millis(100)),
        }
    };
    stream.set_write_timeout(Some(wait))?;
    stream.write_all(format!("{cwd}\0\0{}", args.join("\0")).as_bytes())?;
    stream.flush()?;
    stream.shutdown(std::net::Shutdown::Write)?;
    wait_for_close(&mut stream, Instant::now() + wait);

    Ok(())
}

/// Wait until the first process closes its end of `stream`, which it does once it has read the
/// launch, or until `deadline`. The first process sends nothing, so any byte is skipped.
fn wait_for_close(stream: &mut UnixStream, deadline: Instant) {
    let mut byte = [0u8; 1];
    while let Some(left) = deadline.checked_duration_since(Instant::now()).filter(|left| !left.is_zero()) {
        if stream.set_read_timeout(Some(left)).is_err() {
            return;
        }
        match stream.read(&mut byte) {
            Ok(0) => return,
            Ok(_) => {}
            Err(error) if error.kind() == ErrorKind::Interrupted => {}
            Err(_) => return,
        }
    }
}

/// Read one later launch's arguments, or None when it sent nothing readable in time.
///
/// The wait is for the whole launch, so a sender that keeps writing a byte at a time cannot hold
/// this thread, which answers every later launch, and a launch longer than [`LAUNCH_LIMIT`] is
/// refused rather than read into memory whole.
fn read_launch(stream: &mut UnixStream) -> Option<Vec<String>> {
    let deadline = Instant::now() + READ_WAIT;
    let mut bytes = Vec::new();
    let mut chunk = [0u8; 16 * 1024];
    loop {
        let left = deadline.checked_duration_since(Instant::now()).filter(|left| !left.is_zero())?;
        stream.set_read_timeout(Some(left)).ok()?;
        match stream.read(&mut chunk) {
            Ok(0) => break,
            Ok(read) if bytes.len() + read <= LAUNCH_LIMIT => bytes.extend_from_slice(&chunk[..read]),
            Ok(_) => return None,
            Err(error) if error.kind() == ErrorKind::Interrupted => continue,
            Err(_) => return None,
        }
    }
    let text = String::from_utf8(bytes).ok()?;
    let (_cwd, args) = text.split_once("\0\0")?;

    Some(args.split('\0').map(String::from).collect())
}

/// The account's own temporary folder, `/var/folders/.../T/`, which only the account can enter.
///
/// It is asked of the system rather than read from `TMPDIR`, because a launch agent or a shell
/// may set that variable to something else.
fn account_temp_folder() -> Option<PathBuf> {
    let mut buffer = vec![0u8; 1024];
    // SAFETY: confstr writes at most `buffer.len()` bytes, its NUL included, and returns the
    // length it needs, or 0 on a failure.
    let needed = unsafe { libc::confstr(libc::_CS_DARWIN_USER_TEMP_DIR, buffer.as_mut_ptr().cast(), buffer.len()) };
    if needed == 0 || needed > buffer.len() {
        return None;
    }
    buffer.truncate(needed - 1);

    Some(PathBuf::from(OsString::from_vec(buffer)))
}

#[cfg(test)]
mod tests {
    use super::*;
    use std::sync::mpsc;

    fn folder(name: &str) -> PathBuf {
        let folder = account_temp_folder().expect("a temporary folder").join(format!("si-test-{name}-{}", std::process::id()));
        let _ = std::fs::remove_dir_all(&folder);
        std::fs::create_dir_all(&folder).expect("the test folder");

        folder
    }

    fn args(list: &[&str]) -> Vec<String> {
        list.iter().map(|arg| arg.to_string()).collect()
    }

    #[test]
    fn the_account_folder_is_its_own() {
        let folder = account_temp_folder().expect("a temporary folder");

        assert!(folder.starts_with("/var/folders/") || folder.starts_with("/private/var/folders/"), "{folder:?}");
    }

    #[test]
    fn a_later_launch_hands_its_arguments_to_the_first() {
        let folder = folder("hand-on");
        let Claim::First(first) = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_secs(2)) else {
            panic!("the first launch did not take the lock");
        };
        let (sender, received) = mpsc::channel();
        first.serve(move |args| {
            let _ = sender.send(args);
        });

        let later = claim_in(&folder, "app", "/Users", &args(&["Tabularr", "--focus"]), Duration::from_secs(2));

        assert!(matches!(later, Claim::HandedOn));
        assert_eq!(received.recv_timeout(Duration::from_secs(5)).unwrap(), args(&["Tabularr", "--focus"]));
        let _ = std::fs::remove_dir_all(&folder);
    }

    /// A later launch that has sent everything before the first process takes its connection
    /// still arrives. macOS refuses to hand over a connection whose sender closed it first, and
    /// drops what it sent with it, which is how a launch went missing on a loaded Mac, where the
    /// first process's thread reached its accept after the later launch had already sent and gone.
    #[test]
    fn a_launch_sent_before_the_first_process_takes_it_still_arrives() {
        let folder = folder("early");
        let Claim::First(first) = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_secs(2)) else {
            panic!("the first launch did not take the lock");
        };
        let later_folder = folder.clone();
        let later = std::thread::spawn(move || {
            claim_in(&later_folder, "app", "/Users", &args(&["Tabularr", "--focus"]), Duration::from_secs(5))
        });
        std::thread::sleep(Duration::from_millis(500));
        let (sender, received) = mpsc::channel();
        first.serve(move |args| {
            let _ = sender.send(args);
        });

        assert_eq!(received.recv_timeout(Duration::from_secs(5)).unwrap(), args(&["Tabularr", "--focus"]));
        assert!(matches!(later.join().expect("the later launch"), Claim::HandedOn));
        let _ = std::fs::remove_dir_all(&folder);
    }

    /// A sender that keeps writing a byte at a time never holds the first process past the wait,
    /// because the wait is for the whole launch, not for each read.
    #[test]
    fn a_launch_that_never_ends_is_dropped_in_time() {
        let (mut ours, mut theirs) = UnixStream::pair().expect("a socket pair");
        let writer = std::thread::spawn(move || {
            let started = Instant::now();
            while started.elapsed() < READ_WAIT * 3 {
                if theirs.write_all(b"a").is_err() {
                    break;
                }
                std::thread::sleep(Duration::from_millis(200));
            }
        });

        let started = Instant::now();
        let launch = read_launch(&mut ours);
        let took = started.elapsed();
        drop(ours);
        let _ = writer.join();

        assert_eq!(launch, None);
        assert!(took < READ_WAIT + Duration::from_secs(1), "the read took {took:?}");
    }

    /// A launch longer than any argument list macOS hands a program is refused, rather than read
    /// into memory whole.
    #[test]
    fn an_overlong_launch_is_refused() {
        let (mut ours, mut theirs) = UnixStream::pair().expect("a socket pair");
        let writer = std::thread::spawn(move || {
            let mut sent = b"/\0\0Tabularr\0".to_vec();
            sent.resize(LAUNCH_LIMIT + 4096, b'a');
            let _ = theirs.write_all(&sent);
        });

        assert_eq!(read_launch(&mut ours), None);
        drop(ours);
        let _ = writer.join();
    }

    /// A launch that is not UTF-8, or that holds no separator after the working folder, is refused.
    #[test]
    fn a_launch_that_is_not_text_or_has_no_arguments_part_is_refused() {
        for sent in [&b"/\0\0Tabularr\0--focu\xFF"[..], &b"/ Tabularr --focus"[..], &b""[..]] {
            let (mut ours, mut theirs) = UnixStream::pair().expect("a socket pair");
            theirs.write_all(sent).expect("the launch is written");
            drop(theirs);

            assert_eq!(read_launch(&mut ours), None, "{sent:?}");
        }
    }

    #[test]
    fn a_socket_left_by_an_ended_process_is_replaced() {
        let folder = folder("stale");
        let (_, socket) = paths_in(&folder, "app");
        drop(UnixListener::bind(&socket).expect("a stale socket"));

        let claim = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_secs(1));

        assert!(matches!(claim, Claim::First(_)));
        let _ = std::fs::remove_dir_all(&folder);
    }

    #[test]
    fn the_lock_is_free_again_once_the_first_process_lets_go() {
        let folder = folder("released");
        let first = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_secs(1));
        assert!(matches!(first, Claim::First(_)));
        drop(first);

        let next = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_secs(1));

        assert!(matches!(next, Claim::First(_)));
        let _ = std::fs::remove_dir_all(&folder);
    }

    #[test]
    fn a_holder_that_never_listens_lets_the_launch_run_on_its_own() {
        let folder = folder("silent");
        let (lock_path, _) = paths_in(&folder, "app");
        let holder = OpenOptions::new().write(true).create(true).truncate(false).open(&lock_path).unwrap();
        // SAFETY: flock reads only the descriptor, which `holder` keeps open.
        assert_eq!(unsafe { libc::flock(holder.as_raw_fd(), libc::LOCK_EX | libc::LOCK_NB) }, 0);

        let claim = claim_in(&folder, "app", "/", &args(&["Tabularr"]), Duration::from_millis(300));

        assert!(matches!(claim, Claim::Unchecked(_)));
        let _ = std::fs::remove_dir_all(&folder);
    }
}
