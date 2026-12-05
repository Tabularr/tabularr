//! Where this machine's app answers, and how to start it.
//!
//! Every answer here is the answer `deploy\windows\app-port.ps1` gives, because the tray, the
//! Start-menu shortcut and this window agree about which port the app is on and whether it is
//! up. A second opinion is a second thing to keep correct.
//!
//! On Linux the same rule names `deploy/linux/tabularr-ui.sh`, the menu entry's
//! launcher, and the window never starts the Server, because systemd owns it.
//!
//! On macOS the Server is the signed-in user's launchd agent, which this window registers and
//! starts the way the Windows window runs its scheduled task. See `launch_agent.rs`.

use std::io::{Read, Write};
use std::net::{IpAddr, Ipv4Addr, SocketAddr, TcpStream};
use std::path::{Path, PathBuf};
#[cfg(windows)]
use std::process::Command;
use std::sync::atomic::{AtomicU16, Ordering};
use std::time::{Duration, SystemTime};

/// The number the installer opens in the firewall and prints on its finish page.
pub const DEFAULT_PORT: u16 = 7676;

/// The longest a probe waits for the port to accept a connection.
///
/// A listening loopback port accepts in well under a millisecond, because the handshake never
/// leaves the kernel. A port nobody holds is refused only after Windows retries the connect for
/// about two seconds, measured at 2023 to 2079 ms, so while the Server is down every probe
/// costs this whole wait. It was 400 ms, which put that much before every start and between
/// every poll of one.
pub const LOOPBACK_CONNECT: Duration = Duration::from_millis(100);

/// The scheduled task both user-session modes register. Running it starts the app.
///
/// It is not how the app stops. Ending the task leaves the supervisor and the server running.
/// [`Endpoint::request_shutdown`] is the stop.
pub const TASK_NAME: &str = "Tabularr";

/// The file the supervisor watches, and the one word this process ever writes into it.
///
/// It is a fixed vocabulary shared across four languages: `App\Core\Lifecycle\PowerAction`
/// in PHP, `deploy\run-app.ps1` in PowerShell, the tray in C#, and this file. Renaming any of
/// them turns a stop into a continue with nothing to show for it, so
/// `AppStartSurfaceDeploymentTest::testThePowerIntentContractMatchesEverywhereItIsWritten`
/// gates them.
pub const POWER_INTENT_FILE: &str = "power-intent";
pub const STARTUP_ISSUE_FILE: &str = "startup-issue.txt";
pub const POWER_INTENT_SHUTDOWN: &str = "shutdown";

/// Where the Linux packages' Server leaves the reason it is not up yet for every account to read.
///
/// The packages' data root is closed to the window's account, so its [`STARTUP_ISSUE_FILE`] is
/// too. systemd makes this folder for the unit, and only root and the service account write in it.
#[cfg(target_os = "linux")]
pub const PUBLIC_ISSUE_FILE: &str = "/run/tabularr/startup-issue.txt";

/// The most of [`PUBLIC_ISSUE_FILE`] the window shows, which is several times a port report.
#[cfg(target_os = "linux")]
const PUBLIC_ISSUE_LIMIT: u64 = 8 * 1024;

/// The runtime subfolder that holds [`STARTUP_ISSUE_FILE`], as `deploy\windows\startup-issue.ps1`
/// names it. Windows Setup lets local users read it and nothing else in the data root.
pub const STARTUP_ISSUE_DIR: &str = "startup";

/// The Windows supervisor's served marker beside [`STARTUP_ISSUE_FILE`]. A report older than it
/// is one the Server has outgrown, which another account may be holding open so that it cannot
/// be removed.
pub const STARTUP_SERVED_FILE: &str = "served";

/// How recently a shutdown must have been asked for to still be in progress.
///
/// The same 120 seconds `deploy\run-app.ps1` uses for `$freshIntentSeconds`, read off the
/// file's modification time for the same reason: three languages write this file and mtime
/// is the one question with the same answer for all of them.
pub const FRESH_INTENT_SECONDS: u64 = 120;

/// The fresh install's claim code, in the data root, as `App\Config\Deployment\ClaimCodeFile`
/// writes it. The install answers only its claim page while the file exists.
pub const CLAIM_CODE_FILE: &str = "claim-code.txt";

/// The most of a claim page or answer read back, which holds the whole sign-in shell page.
const CLAIM_ANSWER_LIMIT: u64 = 512 * 1024;

/// The time an upgrade moved this Desktop install to this computer alone, in the runtime
/// folder, as `App\Config\Deployment\ListenScopeNotice` writes it.
pub const LISTEN_MOVE_FILE: &str = "listen-scope-moved.txt";

/// The move this window last told its user about, beside [`LISTEN_MOVE_FILE`].
pub const LISTEN_MOVE_TOLD_FILE: &str = "listen-scope-moved.told";

pub struct Endpoint {
    /// Where the Server was last found, which [`Self::search`] may move.
    port: AtomicU16,
    /// Whether the port is only the default, because this account cannot read config.json and
    /// nothing else names one. The window then looks for the Server.
    port_is_a_guess: bool,
    pub data_dir: PathBuf,
    /// Whether `--port=N` chose the port, which means this window hosts a developer's
    /// checkout rather than the installed app. See [`Self::request_shutdown`].
    port_overridden: bool,
    /// Whether the port is config.json's `server.port`, which a person may change while this
    /// window is open. Neither `--port=N` nor `TABULARR_PORT` chose it.
    follows_config: bool,
}

impl Endpoint {
    /// Reads a startup diagnosis written after this launch asked the supervisor to start.
    pub fn startup_issue_after(&self, launch_requested_at: SystemTime) -> Option<String> {
        if self.port_overridden {
            return None;
        }

        let path = self.startup_issue_path();
        let modified = std::fs::metadata(&path).ok()?.modified().ok()?;
        if modified <= launch_requested_at {
            return None;
        }

        self.read_unserved_issue()
    }

    /// The startup diagnosis on file, however old it is.
    ///
    /// The installer writes it when its last run could not finish, so on a machine with
    /// nothing registered it is the reason, even though it predates this launch.
    pub fn startup_issue(&self) -> Option<String> {
        if self.port_overridden {
            return None;
        }

        self.read_unserved_issue()
    }

    /// The report, unless the Server served after it was written.
    fn read_unserved_issue(&self) -> Option<String> {
        let path = self.startup_issue_path();
        let written = std::fs::metadata(&path).ok()?.modified().ok()?;
        let served = std::fs::metadata(path.with_file_name(STARTUP_SERVED_FILE)).and_then(|marker| marker.modified());
        if served.is_ok_and(|served| served > written) {
            return None;
        }

        read_issue(&path)
    }

    /// The reason the packaged Linux Server is not up yet, when it was written after `since`.
    ///
    /// `run-app.sh` removes the file once the Server listens and when the unit is stopped or
    /// started, so one that is there tells of now, whatever its age.
    #[cfg(target_os = "linux")]
    pub fn public_issue_after(&self, since: SystemTime) -> Option<String> {
        if self.port_overridden {
            return None;
        }

        read_public_issue(Path::new(PUBLIC_ISSUE_FILE), since)
    }

    fn startup_issue_path(&self) -> PathBuf {
        self.data_dir.join("runtime").join(STARTUP_ISSUE_DIR).join(STARTUP_ISSUE_FILE)
    }

    /// `port_override` is `--port=N`, or `None` to resolve from config.json.
    ///
    /// Off Windows the cascade is `tabularr-ui`'s: `TABULARR_PORT`, then
    /// `server.port` from config.json when readable, then [`DEFAULT_PORT`].
    pub fn resolve(port_override: Option<u16>) -> Self {
        let data_dir = data_root();
        let chosen = port_override.or_else(environment_port);
        let known = chosen.or_else(|| read_port(&data_dir.join("config.json")));

        Self {
            port: AtomicU16::new(known.unwrap_or(DEFAULT_PORT)),
            port_is_a_guess: known.is_none(),
            data_dir,
            port_overridden: port_override.is_some(),
            follows_config: chosen.is_none(),
        }
    }

    /// The port the Server is expected on.
    pub fn port(&self) -> u16 {
        self.port.load(Ordering::Relaxed)
    }

    /// The window's address for the Server, on 127.0.0.1 and never `localhost`.
    ///
    /// WebView2 tries `::1` first for `localhost`, and a Server that holds IPv4 alone leaves
    /// `[::1]` on its port to any account. The port check judges 127.0.0.1, so the window
    /// opens the address that was judged.
    pub fn url(&self) -> String {
        format!("http://127.0.0.1:{}/", self.port())
    }

    /// Whether nothing here says where the Server is, because the port is a guess and nothing
    /// listens on it. The Server may answer on a port this account cannot see.
    #[cfg(any(windows, test))]
    fn port_is_hidden(&self) -> bool {
        let address = SocketAddr::new(IpAddr::V4(Ipv4Addr::LOCALHOST), self.port());

        self.port_is_a_guess && TcpStream::connect_timeout(&address, LOOPBACK_CONNECT).is_err()
    }

    /// Whether another account of the computer has the Server. A developer's window asks nobody.
    fn of_another_account(&self) -> bool {
        !self.port_overridden && crate::shape::belongs_to_another_account()
    }

    /// What this account can tell about a Server that another account of the computer runs.
    ///
    /// The window shows no page of it, because any account can hold the port and say it is Tabularr.
    /// So whoever answers is only named as an address.
    fn other_server(&self) -> OtherServer {
        if self.launch_from(self.port(), OTHER_SERVER_PROBE, |_| true).is_some() {
            OtherServer::Answers
        } else if self.port_is_a_guess {
            OtherServer::PortUnknown
        } else {
            OtherServer::Silent
        }
    }

    /// What the splash says when a program of this account holds the port without the signature of
    /// Tabularr's team, or None when none does. A developer's window trusts every program of its
    /// account, so it says nothing.
    #[cfg(target_os = "macos")]
    pub fn unsigned_holder_report(&self) -> Option<String> {
        if self.port_overridden {
            return None;
        }
        let (holder, program, homebrew) = crate::listener::unsigned_listener(self.port())?;

        Some(crate::unsigned_holder_report(
            self.port(),
            &holder,
            &program,
            &self.data_dir.join("config.json"),
            crate::signature::trusted().is_some(),
            homebrew,
        ))
    }

    /// Is Tabularr answering?
    ///
    /// The health response identifies the app before this window opens the port. It is a 200
    /// while the app serves and a 503 while it waits for a person, and the window opens on
    /// either, because the page it shows then says what to do.
    pub fn is_answering(&self, timeout: Duration) -> bool {
        self.launch(timeout).is_some()
    }

    /// Which launch of the Server answers, or None when Tabularr does not answer.
    ///
    /// It is the health response's `launch`, which the supervisor changes on every start. It
    /// is empty when nothing supervises the Server, as under `php -S`.
    pub fn launch(&self, timeout: Duration) -> Option<String> {
        self.launch_trusting(timeout, self.trusts())
    }

    /// Who this window trusts with a connection: the installed Server's own program, or, in a
    /// developer's window opened with `--port=N`, every program of this account, because a
    /// checkout serves with a program of its own.
    fn trusts(&self) -> fn(&TcpStream) -> bool {
        if self.port_overridden {
            crate::listener::serves_this_account
        } else {
            crate::listener::serves
        }
    }

    /// [`Self::launch`] with the check of who holds a connection that `trusted` makes.
    fn launch_trusting(&self, timeout: Duration, trusted: fn(&TcpStream) -> bool) -> Option<String> {
        self.launch_on_the_setting(timeout, trusted)
            .or_else(|| self.launch_from(self.port(), timeout, trusted))
            .or_else(|| self.search(timeout))
    }

    /// Which launch answers on the port config.json names now, when that is not the port this
    /// window asks, and the window then asks it from now on.
    ///
    /// A person who reads that another program holds the port sets `server.port` to a free one
    /// while this window is open, and the Server starts there. The port moves only once the
    /// Server answers on it, because a setting saved before a restart names a port nothing
    /// serves yet, and the Server keeps answering on the old one until then.
    fn launch_on_the_setting(&self, timeout: Duration, trusted: fn(&TcpStream) -> bool) -> Option<String> {
        if !self.follows_config {
            return None;
        }
        let setting = read_port(&self.data_dir.join("config.json"))?;
        if setting == self.port() {
            return None;
        }
        let launch = self.launch_from(setting, timeout, trusted)?;
        self.port.store(setting, Ordering::Relaxed);

        Some(launch)
    }

    /// Look for the Server where the system says it listens, when its port is a guess.
    ///
    /// config.json is closed to most accounts that open this window. The sockets of the Server's
    /// own account, or under its own service, are not, and no other program's are asked. A port
    /// the Server still holds is kept, because one slow answer is not a move.
    fn search(&self, timeout: Duration) -> Option<String> {
        if !self.port_is_a_guess {
            return None;
        }

        self.search_among(&crate::listener::server_ports(), timeout)
    }

    fn search_among(&self, held: &[u16], timeout: Duration) -> Option<String> {
        if !self.port_is_a_guess || held.contains(&self.port()) {
            return None;
        }

        held.iter().find_map(|&port| {
            let launch = self.launch_on(port, timeout)?;
            self.port.store(port, Ordering::Relaxed);

            Some(launch)
        })
    }

    fn launch_on(&self, port: u16, timeout: Duration) -> Option<String> {
        // Any program can claim to be Tabularr, so who holds this connection is asked of the system.
        self.launch_from(port, timeout, self.trusts())
    }

    /// The launch that answers on `port`, from a connection `trusted` accepts.
    fn launch_from(&self, port: u16, timeout: Duration, trusted: fn(&TcpStream) -> bool) -> Option<String> {
        let address = SocketAddr::new(IpAddr::V4(Ipv4Addr::LOCALHOST), port);
        let mut stream = TcpStream::connect_timeout(&address, timeout.min(LOOPBACK_CONNECT)).ok()?;
        if !trusted(&stream) {
            return None;
        }
        if stream.set_read_timeout(Some(timeout)).is_err()
            || stream.set_write_timeout(Some(timeout)).is_err()
            || stream.write_all(loopback_request("GET /api/health", port).as_bytes()).is_err()
        {
            return None;
        }

        let mut response = String::new();
        if stream.take(8192).read_to_string(&mut response).is_err() {
            return None;
        }

        launch_in(&response)
    }

    /// Enters this install's claim code when it still waits for one and this account can read it.
    ///
    /// The user of this window is at the machine, which is who the code is for. It returns
    /// None when there is nothing to claim, else what happened, for the shell's log.
    pub fn claim_if_pending(&self, timeout: Duration) -> Option<Result<(), String>> {
        let code = std::fs::read_to_string(self.data_dir.join(CLAIM_CODE_FILE)).ok()?;
        let code = code.trim();
        if code.is_empty() {
            return None;
        }

        let claimed = self.claim(code, timeout, self.trusts());

        Some(claimed.map(|_| ()).map_err(|refusal| match refusal {
            ClaimRefusal::Answered(status) => format!("the claim was answered {status}"),
            ClaimRefusal::Unreachable(reason) => reason,
        }))
    }

    /// Whether the package's Server still waits for its claim code.
    #[cfg(target_os = "linux")]
    pub fn awaits_its_claim(&self, timeout: Duration) -> Result<bool, String> {
        let page = self.exchange(&loopback_request("GET /claim", self.port()), timeout, crate::listener::serves_as_the_package)?;

        match status_of(&page) {
            Some(200) => Ok(true),
            Some(302) => Ok(false),
            _ => Err("the claim page was not answered".into()),
        }
    }

    /// Enters a code read with an administrator's password, and returns the page the Server
    /// answers with.
    ///
    /// Only the package's own account is sent it. The window trusts this account's and root's
    /// sockets with a page, and a container's published port is root's.
    #[cfg(target_os = "linux")]
    pub fn claim_as_the_package(&self, code: &str, timeout: Duration) -> Result<String, ClaimRefusal> {
        self.claim(code, timeout, crate::listener::serves_as_the_package)
    }

    /// The time of a move to this computer alone that this window has not told about yet.
    ///
    /// It is None when no upgrade moved this install, when the move was told already, or when
    /// this account cannot read the notice.
    pub fn untold_listen_move(&self) -> Option<String> {
        let runtime = self.data_dir.join("runtime");
        let moved = std::fs::read_to_string(runtime.join(LISTEN_MOVE_FILE)).ok()?;
        let moved = moved.trim();
        if moved.is_empty() {
            return None;
        }
        let told = std::fs::read_to_string(runtime.join(LISTEN_MOVE_TOLD_FILE)).unwrap_or_default();
        if told.trim() == moved {
            return None;
        }

        Some(moved.to_string())
    }

    /// Records that the move at `moved` was told, so the next window says nothing.
    pub fn mark_listen_move_told(&self, moved: &str) -> std::io::Result<()> {
        std::fs::write(self.data_dir.join("runtime").join(LISTEN_MOVE_TOLD_FILE), format!("{moved}\n"))
    }

    /// Reads the claim page for its session and form token, then posts the code with both.
    ///
    /// `trusted` judges each connection before anything is sent on it.
    fn claim(&self, code: &str, timeout: Duration, trusted: fn(&TcpStream) -> bool) -> Result<String, ClaimRefusal> {
        let page = self.exchange(&loopback_request("GET /claim", self.port()), timeout, trusted)?;
        let cookie = session_cookie_in(&page).ok_or("the claim page set no session cookie".to_string())?;
        let token = form_token_in(&page).ok_or("the claim page carried no form token".to_string())?;
        let body = format!("_csrf={}&code={}", form_encode(&token), form_encode(code));
        let request = format!(
            "{}Cookie: {cookie}\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: {}\r\n\r\n{body}",
            loopback_head("POST /claim", self.port()),
            body.len()
        );
        let answer = self.exchange(&request, timeout, trusted)?;

        match status_of(&answer) {
            Some(303) => Ok(landing_in(&answer)),
            Some(status) => Err(ClaimRefusal::Answered(status)),
            None => Err(ClaimRefusal::Unreachable("the claim got no answer".into())),
        }
    }

    /// Sends one request to the app on loopback and reads the whole answer.
    fn exchange(
        &self,
        request: &str,
        timeout: Duration,
        trusted: fn(&TcpStream) -> bool,
    ) -> Result<String, String> {
        let address = SocketAddr::new(IpAddr::V4(Ipv4Addr::LOCALHOST), self.port());
        let mut stream = TcpStream::connect_timeout(&address, timeout.min(LOOPBACK_CONNECT))
            .map_err(|error| format!("Tabularr did not accept a connection: {error}"))?;
        if !trusted(&stream) {
            return Err("another program holds Tabularr's port".into());
        }
        stream
            .set_read_timeout(Some(timeout))
            .and_then(|_| stream.set_write_timeout(Some(timeout)))
            .and_then(|_| stream.write_all(request.as_bytes()))
            .map_err(|error| format!("the request did not reach Tabularr: {error}"))?;

        let mut bytes = Vec::new();
        stream
            .take(CLAIM_ANSWER_LIMIT)
            .read_to_end(&mut bytes)
            .map_err(|error| format!("the answer could not be read: {error}"))?;

        Ok(String::from_utf8_lossy(&bytes).into_owned())
    }

    /// Does this machine's Server hold the app's port?
    ///
    /// It is the cheap half of [`Self::is_answering`], a connect with no request, so the
    /// window's watcher can ask it every second without a request or a log line in the
    /// Server. Who holds the connection is asked of the system, as the start check asks it, so
    /// a port another program took while the Server was down reads as the Server gone.
    pub fn is_held_by_the_server(&self, timeout: Duration) -> bool {
        let address = SocketAddr::new(IpAddr::V4(Ipv4Addr::LOCALHOST), self.port());

        TcpStream::connect_timeout(&address, timeout).is_ok_and(|stream| self.trusts()(&stream))
    }

    /// Is this machine's app on its way down right now?
    ///
    /// True while a shutdown asked for in the last [`FRESH_INTENT_SECONDS`] is still being
    /// carried out. The supervisor drains the server and sweeps its children before it
    /// exits, and the scheduled task stays `Running` for all of it, so a start issued in
    /// that gap is refused by `MultipleInstancesPolicy=IgnoreNew` and nothing happens.
    ///
    /// The window uses this to say what is going on rather than counting silently at a
    /// splash. It does not decide whether to start: [`Self::start`] is re-issued until the
    /// port answers, which is what actually gets past the refusal.
    ///
    /// It goes false before the shutdown finishes. The supervisor deletes the intent file as
    /// soon as it reads it, which is after the server has drained and before it sweeps the
    /// children, so the splash says "Starting" for the rest of that sweep. That is the
    /// honest word for it, because the start is already being re-issued by then.
    pub fn shutdown_is_in_progress(&self) -> bool {
        let intent = self.data_dir.join("runtime").join(POWER_INTENT_FILE);

        let Ok(metadata) = std::fs::metadata(&intent) else {
            return false;
        };
        let Ok(modified) = metadata.modified() else {
            return false;
        };
        // A clock that has stepped either way must not turn a file written a moment ago
        // into one from the future, so the age is absolute.
        let age = match modified.elapsed() {
            Ok(elapsed) => elapsed,
            Err(ahead) => ahead.duration(),
        };
        if age.as_secs() > FRESH_INTENT_SECONDS {
            return false;
        }

        let Ok(contents) = std::fs::read_to_string(&intent) else {
            return false;
        };

        contents.lines().next().map(str::trim) == Some(POWER_INTENT_SHUTDOWN)
    }

    /// Start the app by running its scheduled task.
    ///
    /// It runs the task directly rather than handing off to `start-app.ps1`, because that
    /// call is a cycle and App mode's window then starts nothing.
    ///
    /// `start-app.ps1`'s answer for App mode is to open TabularrShell.exe, which is this
    /// process. The window asked the script to start the app, the script started the window,
    /// the single-instance plugin saw a window already open, brought it forward and exited,
    /// and `Start-ScheduledTask` was never reached. Measured on a real App-mode install, the
    /// task's Last Run Time was still `11/30/1999` after every launch, no `frankenphp` ran,
    /// and the window sat on its splash for the full 90 seconds.
    ///
    /// The script is a dispatcher that sits above this process and chooses it rather than a
    /// peer to call back into, and nothing below a dispatcher calls up into it. What the
    /// script carries for the other modes, service elevation and logon's signed-out message,
    /// is not App mode's, and App mode's own branch is three lines that end in launching this
    /// exe.
    ///
    /// It is symmetric with [`Self::force_stop`], which ends the same task directly.
    ///
    /// It returns `Ok(None)` on a clean start. A non-zero exit comes back as `Ok(Some(...))`
    /// carrying what the command said rather than as a failure, because "an instance of this
    /// task is already running" arrives that way and is not an error. The caller polls the
    /// port either way and reports the complaint only if nothing answers.
    #[cfg(windows)]
    pub fn start_app(&self) -> std::io::Result<Option<String>> {
        let mut command = Command::new("schtasks.exe");
        command.args(["/Run", "/TN", TASK_NAME]);
        no_console(&mut command);

        let outcome = command.output()?;
        if outcome.status.success() {
            return Ok(None);
        }

        Ok(Some(schtasks_said(&outcome)))
    }

    /// Start the launchd agent, registering it first when this app carries a Server it does
    /// not run yet. No password is asked, because the agent is the user's own.
    #[cfg(target_os = "macos")]
    pub fn start_app(&self) -> std::io::Result<Option<String>> {
        crate::launch_agent::start()
    }

    /// Linux has no Desktop shape, so nothing reaches this.
    #[cfg(target_os = "linux")]
    pub fn start_app(&self) -> std::io::Result<Option<String>> {
        Ok(Some("Starting the Server is managed by the system service on this platform.".into()))
    }

    /// Start whatever runs the Server on this machine.
    ///
    /// The shape decides, and getting it wrong is a dead end rather than a crash.
    /// `schtasks /Run` on a service install finds no such task and complains about a missing
    /// scheduled task, which is true of a machine that never had one and reads as a broken
    /// installation, while the Server sits stopped one UAC prompt away.
    ///
    /// Neither branch goes through `start-app.ps1`. That script is a dispatcher sitting above
    /// this process, and its Desktop-shape answer is to open TabularrShell.exe, so calling
    /// it from here is a cycle that once meant the app never started. See
    /// [`Self::start_app`]. The service branch would not cycle, and having one branch call up
    /// and the other not is how the rule stops being obeyed.
    ///
    /// With neither registered there is nothing to run, and `schtasks /Run` would answer
    /// "The system cannot find the file specified", which names no cause and no next step.
    /// The complaint says what is missing instead, see [`not_set_up`].
    ///
    /// `approval` is this start's one prompt. The caller asks again every few seconds while the
    /// port stays silent, and a start that has prompted never prompts again.
    pub fn start(&self, shape: crate::shape::InstallShape, approval: &mut Approval) -> std::io::Result<StartAnswer> {
        match shape {
            crate::shape::InstallShape::Service => self.start_service(approval),
            crate::shape::InstallShape::Desktop => self.start_app().map(StartAnswer::from),
            crate::shape::InstallShape::None => Ok(StartAnswer::Complained(nothing_to_start(
                self.port_overridden,
                self.port(),
                self.startup_issue().as_deref(),
                self.of_another_account().then(|| self.other_server()),
            ))),
        }
    }

    /// Ask Windows to start the service, from this process when it may.
    ///
    /// The service's state is read first, because a running service needs no start, and asking
    /// for one raises a UAC prompt for an account that holds no grant. An account that may not
    /// read the state gets the reason as an error, and no prompt, because the service it cannot
    /// see may be running.
    ///
    /// Setup grants the user who installs Tabularr the right to start, stop and query the
    /// service, so for that user the start goes straight to the service manager and Windows
    /// shows no prompt. docs/DESKTOP.md "Service control" says who holds the grant. Any other
    /// account is refused, and for that account this falls back to [`Self::start_service_elevated`].
    #[cfg(windows)]
    fn start_service(&self, approval: &mut Approval) -> std::io::Result<StartAnswer> {
        use windows_sys::Win32::Foundation::{
            GetLastError, ERROR_ACCESS_DENIED, ERROR_SERVICE_ALREADY_RUNNING,
        };
        use windows_sys::Win32::System::Services::{
            CloseServiceHandle, OpenSCManagerW, OpenServiceW, StartServiceW, SC_MANAGER_CONNECT,
            SERVICE_START,
        };

        let state = crate::shape::service_status(crate::shape::SERVICE_NAME).map(|status| status.dwCurrentState);
        match service_start(state) {
            ServiceStart::NotNeeded => return Ok(StartAnswer::Asked),
            ServiceStart::Unreadable => {
                let said = if self.port_is_hidden() { PORT_IS_HIDDEN.into() } else { service_unreadable(&self.url()) };

                return Err(std::io::Error::new(std::io::ErrorKind::PermissionDenied, said));
            }
            ServiceStart::Ask => {}
        }

        let name = wide(crate::shape::SERVICE_NAME);
        // The Win32 error of the unelevated start, or 0 when the service manager has it.
        let error = unsafe {
            let manager = OpenSCManagerW(std::ptr::null(), std::ptr::null(), SC_MANAGER_CONNECT);
            if manager.is_null() {
                GetLastError()
            } else {
                let service = OpenServiceW(manager, name.as_ptr(), SERVICE_START);
                let error = if service.is_null() {
                    GetLastError()
                } else {
                    let started = StartServiceW(service, 0, std::ptr::null());
                    let error = if started == 0 { GetLastError() } else { 0 };
                    CloseServiceHandle(service);
                    error
                };
                CloseServiceHandle(manager);
                error
            }
        };

        match error {
            0 | ERROR_SERVICE_ALREADY_RUNNING => Ok(StartAnswer::Asked),
            ERROR_ACCESS_DENIED if approval.take() => {
                let answer = self.start_service_elevated()?;
                approval.answered(&answer);

                Ok(answer)
            }
            // An approved prompt's elevated start may still be on its way, and a failed one keeps
            // its reason.
            ERROR_ACCESS_DENIED => Ok(approval.answer()),
            _ => Ok(StartAnswer::Complained(format!(
                "Windows could not start Tabularr Server (error {error})."
            ))),
        }
    }

    /// Start the service elevated, for an account that holds no grant on it.
    ///
    /// This window runs unelevated, because the task uses `LeastPrivilege` so that it can see
    /// the user's mapped drives. This is a `runas` ShellExecute, so Windows shows the UAC
    /// prompt, and a user who declines has answered rather than failed. The complaint says so
    /// in those words, because "access denied" reads as a defect in the app.
    ///
    /// It is not `sc.exe start` in a child process, because a plain `CreateProcess` cannot
    /// raise a UAC prompt.
    #[cfg(windows)]
    fn start_service_elevated(&self) -> std::io::Result<StartAnswer> {
        use windows_sys::Win32::UI::Shell::ShellExecuteW;
        use windows_sys::Win32::UI::WindowsAndMessaging::SW_HIDE;

        let verb = wide("runas");
        let file = wide("powershell.exe");
        let arguments = wide(&format!(
            "-NoProfile -NonInteractive -ExecutionPolicy Bypass -Command \
             \"Start-Service -Name '{}'\"",
            crate::shape::SERVICE_NAME
        ));

        // The return value is an HINSTANCE for source compatibility with 16-bit Windows and
        // is not a handle. Anything at or below 32 is an error code, and nothing here needs
        // closing.
        let outcome = unsafe {
            ShellExecuteW(
                std::ptr::null_mut(),
                verb.as_ptr(),
                file.as_ptr(),
                arguments.as_ptr(),
                std::ptr::null(),
                SW_HIDE as i32,
            )
        } as isize;

        if outcome > 32 {
            return Ok(StartAnswer::Asked);
        }

        // SE_ERR_ACCESSDENIED. The user clicked No, which is a decision rather than a fault.
        if outcome == 5 {
            return Ok(StartAnswer::Declined(
                "Starting Tabularr Server needs administrator approval, and it was not \
                 given."
                    .into(),
            ));
        }

        Ok(StartAnswer::Complained(format!("Windows could not start Tabularr Server (error {outcome}).")))
    }

    #[cfg(any(target_os = "linux", target_os = "macos"))]
    fn start_service(&self, _approval: &mut Approval) -> std::io::Result<StartAnswer> {
        Ok(StartAnswer::Complained(
            "Starting the Server is managed by the system service on this platform.".into(),
        ))
    }

    /// Ask the supervisor to stop the app. This is the hard stop, used where the polite one
    /// is impossible.
    ///
    /// It is not the normal quit path. That one is a POST the page makes, which reaches the
    /// same intent file from inside the app. Every caller of this one is a place where the
    /// page could not be asked: no session, no answer, or a wedged webview.
    ///
    /// `schtasks /End` stops nothing here. Measured, the task returns to `Ready` while
    /// run-app.ps1 is a detached powershell.exe the task no longer owns, so it survives, along
    /// with `frankenphp.exe` and its worker child, still holding the port. It is worse than
    /// inert: force-killing frankenphp afterwards was logged by that surviving supervisor as
    /// `server exited on its own (status 1)` and it restarted the server five seconds later.
    /// The one path that existed to prevent a windowless server guaranteed one.
    ///
    /// Asking the supervisor is what works. run-app.ps1 polls
    /// `<data root>\runtime\power-intent` twice a second while the server runs, drains
    /// FrankenPHP through Caddy's admin endpoint, sweeps the detached workers and exits, and
    /// the task returns to `Ready` on its own, because TabularrRun.exe is waiting on the
    /// supervisor. The mechanism was already there and only this writer was missing. The two
    /// quit paths are one contract that differs in who writes the intent: the server when the
    /// page asks, and this process when the page cannot be asked. main.rs's rule that this
    /// process never kills frankenphp stays true, with nothing racing.
    ///
    /// It is written to a temporary file and renamed, because the supervisor polls at 500 ms
    /// and must never read a half-written file. `App\Core\Lifecycle\PowerIntentFile`
    /// documents the same rule on the PHP side.
    ///
    /// One case is left open. If the supervisor is dead while an orphan server still holds the
    /// port, nobody reads this and the port keeps answering. The window waits out its drain
    /// and closes having said so, and the next `schtasks /Run` heals it, because run-app.ps1
    /// sweeps orphans before relaunching.
    pub fn request_shutdown(&self) -> Result<(), String> {
        // This never runs from a developer's window. `--port=N` points this process at a
        // checkout's dev server while `data_dir` still resolves to ProgramData\Tabularr,
        // so without the guard, closing a dev shell writes a shutdown intent that stops the
        // installed app. The older `/End` had the same flaw.
        if self.port_overridden {
            return Err("Not stopping the installed copy of Tabularr from a --port= window.".into());
        }

        let runtime = self.data_dir.join("runtime");
        std::fs::create_dir_all(&runtime).map_err(|error| error.to_string())?;

        let contents = format!("{POWER_INTENT_SHUTDOWN}\n{}\n", now_iso8601());
        let final_path = runtime.join(POWER_INTENT_FILE);
        let temporary = runtime.join(format!("{POWER_INTENT_FILE}.{}.tmp", std::process::id()));

        std::fs::write(&temporary, contents).map_err(|error| error.to_string())?;
        if let Err(error) = std::fs::rename(&temporary, &final_path) {
            let _ = std::fs::remove_file(&temporary);

            return Err(error.to_string());
        }

        Ok(())
    }

    /// Where the supervisor writes what it said, for a start that never answered.
    ///
    /// It is worth pointing a user at only when the task ran. A start that failed before the
    /// supervisor launched leaves this file untouched, so pointing at it sends them to
    /// yesterday's entries and reads as the app having started, which is how the cycle above
    /// stayed hidden. Prefer whatever `start_app` returned.
    pub fn start_log(&self) -> PathBuf {
        self.data_dir.join("logs").join("tabularr.out.log")
    }

    /// Adds a `[shell]` line to the start-up timeline in [`Self::start_log`].
    ///
    /// Only the Desktop shape's supervisor log takes these. A service's log is WinSW's open
    /// file, and a `--port=N` window points at a developer's server, which has no such log.
    pub fn note_start(&self, shape: crate::shape::InstallShape, message: &str) {
        if self.port_overridden || shape != crate::shape::InstallShape::Desktop {
            return;
        }

        crate::timeline::append(&self.start_log(), message);
    }
}

/// A request with no body to the app on loopback: the claim page, whose session and form token a
/// claim carries, or the health answer.
fn loopback_request(method_and_path: &str, port: u16) -> String {
    format!("{}\r\n", loopback_head(method_and_path, port))
}

/// The request line and the headers every request to the app on loopback carries, each line
/// ended. The Host names the port as a browser writes it, because the Server counts a Host with
/// no port as this computer only when it serves port 80 or 443, and as a relay on any other port.
fn loopback_head(method_and_path: &str, port: u16) -> String {
    format!("{method_and_path} HTTP/1.0\r\nHost: localhost:{port}\r\nConnection: close\r\n")
}

/// Why a claim was not taken. It never holds the code.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum ClaimRefusal {
    /// The Server's status, which is 302 once the install was claimed.
    Answered(u16),
    Unreachable(String),
}

impl From<String> for ClaimRefusal {
    fn from(reason: String) -> Self {
        Self::Unreachable(reason)
    }
}

/// How one ask for a start went.
#[derive(Debug, Clone, PartialEq, Eq)]
pub enum StartAnswer {
    /// The supervisor has it, or had it already.
    Asked,
    /// What the command said, which the caller shows only when nothing answers the port.
    Complained(String),
    /// The person declined the prompt for approval, which ends this start.
    #[cfg_attr(not(windows), allow(dead_code))]
    Declined(String),
}

impl From<Option<String>> for StartAnswer {
    fn from(complaint: Option<String>) -> Self {
        complaint.map_or(Self::Asked, Self::Complained)
    }
}

/// Whether this start may still ask a person for approval, which it does once.
///
/// The service reads as stopped for a while after the prompt: for good once it is declined, and
/// until the elevated process has loaded once it is approved. An ask in that time would put the
/// prompt straight back on screen.
#[derive(Debug, Default)]
pub struct Approval {
    asked: bool,
    complaint: Option<String>,
}

impl Approval {
    /// True the first time, and no prompt is left after it.
    #[cfg_attr(not(any(windows, test)), allow(dead_code))]
    fn take(&mut self) -> bool {
        !std::mem::replace(&mut self.asked, true)
    }

    /// Keep what the prompt's own start complained of.
    #[cfg_attr(not(any(windows, test)), allow(dead_code))]
    fn answered(&mut self, answer: &StartAnswer) {
        if let StartAnswer::Complained(said) = answer {
            self.complaint = Some(said.clone());
        }
    }

    /// What every later ask of this start gets, in place of another prompt.
    #[cfg_attr(not(any(windows, test)), allow(dead_code))]
    fn answer(&self) -> StartAnswer {
        self.complaint.clone().into()
    }
}

/// What a start of the service needs, from its state or the Win32 error that refused the read.
#[cfg(windows)]
#[derive(Debug, PartialEq, Eq)]
enum ServiceStart {
    /// It runs, or is on its way up or down, so there is nothing to ask. One on its way down
    /// refuses a start, and the caller asks again.
    NotNeeded,
    Ask,
    /// This account may not read whether it runs.
    Unreadable,
}

#[cfg(windows)]
fn service_start(state: Result<u32, u32>) -> ServiceStart {
    use windows_sys::Win32::Foundation::ERROR_ACCESS_DENIED;
    use windows_sys::Win32::System::Services::{
        SERVICE_CONTINUE_PENDING, SERVICE_RUNNING, SERVICE_START_PENDING, SERVICE_STOP_PENDING,
    };

    match state {
        Ok(SERVICE_RUNNING | SERVICE_START_PENDING | SERVICE_CONTINUE_PENDING | SERVICE_STOP_PENDING) => {
            ServiceStart::NotNeeded
        }
        Err(ERROR_ACCESS_DENIED) => ServiceStart::Unreadable,
        // Any other error is the start's own to report, as one from a service that is gone.
        Ok(_) | Err(_) => ServiceStart::Ask,
    }
}

/// The words for a service this account may not read.
///
/// The window also cannot show such a Server, because it trusts only the program the service
/// manager names, so it points at the browser.
#[cfg(windows)]
fn service_unreadable(url: &str) -> String {
    format!(
        "Windows does not let this account see whether Tabularr Server is running, so this \
         window cannot start it or show it.\n\nOpen {url} in a browser. If nothing answers \
         there, ask an administrator of this computer to start the Tabularr Server service."
    )
}

/// A NUL-terminated UTF-16 copy of a string, for the Win32 calls above.
#[cfg(windows)]
fn wide(value: &str) -> Vec<u16> {
    use std::os::windows::ffi::OsStrExt;

    std::ffi::OsStr::new(value)
        .encode_wide()
        .chain(std::iter::once(0))
        .collect()
}

/// The launch id in a raw `/api/health` response, or None when it is not Tabularr's answer.
///
/// The response is Tabularr's when it is a 200, or a 503 while the app waits for a person, and
/// its body names the service. The window opens on either, because the page it shows then says
/// what to do.
pub fn launch_in(response: &str) -> Option<String> {
    let (status, body) = response.split_once("\r\n\r\n")?;
    let code = status.split(' ').nth(1).unwrap_or("");
    if !status.starts_with("HTTP/1.") || (code != "200" && code != "503") {
        return None;
    }
    let health = serde_json::from_str::<serde_json::Value>(body).ok()?;
    if health["service"] != "tabularr" {
        return None;
    }

    Some(health["launch"].as_str().unwrap_or_default().to_string())
}

/// The status code of a raw HTTP answer.
fn status_of(answer: &str) -> Option<u16> {
    let line = answer.lines().next()?;
    if !line.starts_with("HTTP/1.") {
        return None;
    }

    line.split(' ').nth(1)?.parse().ok()
}

/// Every cookie a raw HTTP answer sets, as one `Cookie` header value.
fn session_cookie_in(answer: &str) -> Option<String> {
    let head = answer.split("\r\n\r\n").next()?;
    let cookies: Vec<&str> = head
        .lines()
        .filter_map(|line| {
            let (name, value) = line.split_once(':')?;
            if !name.trim().eq_ignore_ascii_case("set-cookie") {
                return None;
            }
            value.split(';').next().map(str::trim).filter(|pair| pair.contains('='))
        })
        .collect();

    if cookies.is_empty() { None } else { Some(cookies.join("; ")) }
}

/// The page on the Server a raw HTTP answer redirects to, or the app's first page.
///
/// Two slashes, or a slash and a backslash, name another host to a browser.
fn landing_in(answer: &str) -> String {
    answer
        .split("\r\n\r\n")
        .next()
        .unwrap_or_default()
        .lines()
        .filter_map(|line| line.split_once(':'))
        .find(|(name, _)| name.trim().eq_ignore_ascii_case("location"))
        .map(|(_, value)| value.trim())
        .filter(|path| path.starts_with('/') && !path.starts_with("//") && !path.contains('\\'))
        .unwrap_or("/")
        .to_string()
}

/// The CSRF token the claim form posts, from its hidden `_csrf` field.
fn form_token_in(page: &str) -> Option<String> {
    let marker = "name=\"_csrf\" value=\"";
    let start = page.find(marker)? + marker.len();
    let token = &page[start..start + page[start..].find('"')?];

    if token.is_empty() { None } else { Some(token.to_string()) }
}

/// A form value with everything but unreserved characters percent-encoded.
fn form_encode(value: &str) -> String {
    value
        .bytes()
        .map(|byte| match byte {
            b'A'..=b'Z' | b'a'..=b'z' | b'0'..=b'9' | b'-' | b'_' | b'.' | b'~' => (byte as char).to_string(),
            _ => format!("%{byte:02X}"),
        })
        .collect()
}

/// The public reason's text, when it is a plain file written after `since`.
///
/// Another account writes the folder, so a link is not followed and a pipe is not waited on.
#[cfg(target_os = "linux")]
fn read_public_issue(path: &Path, since: SystemTime) -> Option<String> {
    use std::os::unix::fs::OpenOptionsExt;

    let file = std::fs::OpenOptions::new()
        .read(true)
        .custom_flags(libc::O_NOFOLLOW | libc::O_NONBLOCK)
        .open(path)
        .ok()?;
    let metadata = file.metadata().ok()?;
    if !metadata.is_file() || metadata.modified().ok()? <= since {
        return None;
    }

    let mut contents = Vec::new();
    file.take(PUBLIC_ISSUE_LIMIT).read_to_end(&mut contents).ok()?;
    let issue = String::from_utf8_lossy(&contents).trim().to_string();

    if issue.is_empty() { None } else { Some(issue) }
}

/// The trimmed contents of a startup diagnosis file, or `None` when it is absent or empty.
fn read_issue(path: &Path) -> Option<String> {
    let contents = std::fs::read_to_string(path).ok()?;
    let issue = contents.trim_start_matches('\u{feff}').trim();

    if issue.is_empty() { None } else { Some(issue.to_string()) }
}

/// What an account reads that cannot tell whether the Server runs. `start-app.ps1` and the tray say
/// the same.
const PORT_IS_HIDDEN: &str = "This Windows account cannot see which port Tabularr uses. Ask the person who installed it.";

/// What one account can tell about a Server that another account of the computer runs.
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
pub enum OtherServer {
    /// It answers on the port.
    Answers,
    /// Nothing of Tabularr's answers on the port it uses.
    Silent,
    /// Nothing answers, and which port it uses is a guess.
    PortUnknown,
}

/// How long another account's Server has to answer. It is asked once, so a busy one gets the time.
const OTHER_SERVER_PROBE: Duration = Duration::from_secs(2);

/// The splash text where this account has nothing to start the Server with, which another account of
/// the computer may have. `start-app.ps1` and the tray say the same.
pub fn nothing_to_start(port_overridden: bool, port: u16, issue: Option<&str>, other: Option<OtherServer>) -> String {
    match other {
        Some(OtherServer::Answers) => format!(
            "Tabularr runs in another Windows account on this computer. Open http://127.0.0.1:{port}/ in a browser."
        ),
        Some(OtherServer::Silent) => {
            "Tabularr runs in another Windows account on this computer, so that account has to start it.".into()
        }
        Some(OtherServer::PortUnknown) => PORT_IS_HIDDEN.into(),
        None => not_set_up(port_overridden, port, issue),
    }
}

/// The splash text for a machine where nothing is registered to run the Server.
///
/// On an installed copy that is an install that stopped partway, because the installer
/// removes the old supervisor before it registers the new one. The installer's own reason is
/// shown when it left one. A `--port=N` window points at a developer's server, which nothing
/// here starts.
pub fn not_set_up(port_overridden: bool, port: u16, issue: Option<&str>) -> String {
    if port_overridden {
        return format!(
            "Nothing answers on port {port}, and this window does not start a developer's server. \
             Start it, then open this window again."
        );
    }

    let mut text = String::from("Tabularr Server is not set up on this computer, so nothing can start it.");
    text.push_str(if cfg!(target_os = "macos") {
        "\n\nDrag Tabularr from its disk image to Applications again, then open it. Your library and settings are kept."
    } else {
        "\n\nRun the Tabularr setup again to finish the install. Your library and settings are kept."
    });
    // Last, because it can be long and the window shows the first lines.
    if let Some(issue) = issue {
        text.push_str("\n\nThe last install stopped before it finished:\n");
        text.push_str(issue);
    }

    text
}

/// What `schtasks.exe` complained about, as one line fit for a splash screen.
///
/// Both streams are read and the first non-empty one wins, because which one carries the
/// "ERROR:" line has not been measured for every failure `/Run` can have and getting it wrong
/// costs the whole message. An exit code alone says nothing, and the point is to replace a
/// wrong log-file pointer with the sentence, so the last resort still names the command.
#[cfg(windows)]
fn schtasks_said(outcome: &std::process::Output) -> String {
    let stderr = String::from_utf8_lossy(&outcome.stderr).trim().to_string();
    if !stderr.is_empty() {
        return stderr;
    }

    let stdout = String::from_utf8_lossy(&outcome.stdout).trim().to_string();
    if !stdout.is_empty() {
        return stdout;
    }

    format!("schtasks /Run /TN \"{TASK_NAME}\" failed ({})", outcome.status)
}

/// Line 2 of the intent file: when it was written, for a person reading it afterwards.
///
/// Consumers ignore it, including the supervisor's freshness check, which reads the file's own
/// modification time instead. mtime is the same question with the same answer whoever wrote
/// the file, so PHP, PowerShell and this stay interchangeable without a shared parser. The
/// line is here because the format says so and because it is readable by a person.
fn now_iso8601() -> String {
    time::OffsetDateTime::now_utc()
        .format(&time::format_description::well_known::Rfc3339)
        // A clock that cannot be formatted is not a reason to refuse to stop the app, and
        // the line nobody parses is the right thing to give up on.
        .unwrap_or_else(|_| String::from("unknown"))
}

/// The installed app's data root: `%ProgramData%\Tabularr` on Windows.
#[cfg(windows)]
fn data_root() -> PathBuf {
    std::env::var_os("ProgramData")
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from("C:\\ProgramData"))
        .join("Tabularr")
}

/// The installed app's data root on Linux: `TABULARR_DATA_DIR` when set, else the packages' own.
///
/// The window reads only config.json's port and the startup issue file from it. Both are
/// unreadable to a desktop user on a default install, which the port cascade allows for.
#[cfg(target_os = "linux")]
fn data_root() -> PathBuf {
    data_root_from(std::env::var_os("TABULARR_DATA_DIR"))
}

#[cfg(target_os = "linux")]
fn data_root_from(data_dir: Option<std::ffi::OsString>) -> PathBuf {
    data_dir
        .filter(|value| !value.is_empty())
        .map(PathBuf::from)
        .unwrap_or_else(|| PathBuf::from(LINUX_DATA_ROOT))
}

/// The data root the `.deb` and the `.rpm` create and the systemd unit serves from.
#[cfg(target_os = "linux")]
pub const LINUX_DATA_ROOT: &str = "/var/lib/tabularr";

/// The installed app's data root on macOS: `TABULARR_DATA_DIR` when set, else the folder the agent
/// serves from, `~/Library/Application Support/Tabularr`.
#[cfg(target_os = "macos")]
pub fn data_root() -> PathBuf {
    std::env::var_os("TABULARR_DATA_DIR")
        .filter(|value| !value.is_empty())
        .map(PathBuf::from)
        .unwrap_or_else(|| mac_data_root_under(std::env::var_os("HOME")))
}

/// `Library/Application Support/Tabularr` under the home folder, or under the temporary
/// directory when no home is set, which only a stripped environment reaches.
#[cfg(target_os = "macos")]
pub fn mac_data_root_under(home: Option<std::ffi::OsString>) -> PathBuf {
    home.map(PathBuf::from)
        .unwrap_or_else(std::env::temp_dir)
        .join("Library")
        .join("Application Support")
        .join("Tabularr")
}

/// `TABULARR_PORT` off Windows, the launcher's first step. Windows reads config.json only.
#[cfg(windows)]
fn environment_port() -> Option<u16> {
    None
}

#[cfg(any(target_os = "linux", target_os = "macos"))]
fn environment_port() -> Option<u16> {
    port_from(std::env::var("TABULARR_PORT").ok().as_deref())
}

/// A value that is not a port reads as unset, so the cascade goes on to config.json.
#[cfg(any(target_os = "linux", target_os = "macos"))]
fn port_from(value: Option<&str>) -> Option<u16> {
    value?.trim().parse::<u16>().ok().filter(|port| *port > 0)
}

/// Keep `powershell.exe` and `schtasks.exe` from painting a console window.
#[cfg(windows)]
pub fn no_console(command: &mut Command) {
    use std::os::windows::process::CommandExt;
    const CREATE_NO_WINDOW: u32 = 0x0800_0000;
    command.creation_flags(CREATE_NO_WINDOW);
}

/// `global_config."server.port"` out of config.json, 7676 where the file sets none, or None where
/// this account cannot read it or it is not JSON.
///
/// config.json is often unreadable by design. post-install.ps1 restricts the data root to
/// SYSTEM and Administrators, because it holds the Mercure signing keys and the login
/// credential. [`Endpoint::search`] covers it then, so no failure here is worth a complaint. In
/// App and logon mode the owning account has Modify, so the configured value is usually read. The
/// Linux packages make it `0640 tabularr:tabularr`, so a desktop user reads it only through group
/// membership.
///
/// The value is accepted as a number or as a string, because config.json has carried both.
fn read_port(config_path: &Path) -> Option<u16> {
    let text = std::fs::read_to_string(config_path).ok()?;
    let document = serde_json::from_str::<serde_json::Value>(&text).ok()?;

    let configured = document
        .get("global_config")
        .and_then(|section| section.get("server.port"));

    let port = match configured {
        Some(serde_json::Value::Number(number)) => number.as_u64(),
        Some(serde_json::Value::String(text)) => text.trim().parse::<u64>().ok(),
        _ => None,
    };

    match port {
        Some(value) if value > 0 && value <= u16::MAX as u64 => Some(value as u16),
        _ => Some(DEFAULT_PORT),
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    /// A start asks for approval when the service is stopped and never while it runs.
    #[cfg(windows)]
    #[test]
    fn a_running_service_needs_no_start_and_an_unreadable_one_gets_none() {
        use windows_sys::Win32::Foundation::{ERROR_ACCESS_DENIED, ERROR_SERVICE_DOES_NOT_EXIST};
        use windows_sys::Win32::System::Services::{
            SERVICE_PAUSED, SERVICE_RUNNING, SERVICE_START_PENDING, SERVICE_STOPPED, SERVICE_STOP_PENDING,
        };

        for state in [SERVICE_RUNNING, SERVICE_START_PENDING, SERVICE_STOP_PENDING] {
            assert_eq!(service_start(Ok(state)), ServiceStart::NotNeeded, "state {state}");
        }
        for state in [SERVICE_STOPPED, SERVICE_PAUSED] {
            assert_eq!(service_start(Ok(state)), ServiceStart::Ask, "state {state}");
        }
        assert_eq!(service_start(Err(ERROR_ACCESS_DENIED)), ServiceStart::Unreadable);
        assert_eq!(service_start(Err(ERROR_SERVICE_DOES_NOT_EXIST)), ServiceStart::Ask);
        assert!(service_unreadable("http://127.0.0.1:7676/").contains("Open http://127.0.0.1:7676/ in a browser."));
    }

    #[test]
    fn a_different_server_on_the_port_is_not_tabularr() {
        fn probe(status: &'static str, body: &'static str) -> bool {
            let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
            let port = listener.local_addr().unwrap().port();
            let server = std::thread::spawn(move || {
                let (mut stream, _) = listener.accept().unwrap();
                let mut request = [0; 256];
                let _ = stream.read(&mut request);
                let reply = format!(
                    "HTTP/1.0 {}\r\nContent-Type: application/json\r\nContent-Length: {}\r\n\r\n{}",
                    status, body.len(), body
                );
                stream.write_all(reply.as_bytes()).unwrap();
            });
            let endpoint = developer_at(port, Path::new(""));
            let answer = endpoint.is_answering(Duration::from_secs(2));
            server.join().unwrap();
            answer
        }

        assert!(!probe("200 OK", r#"{"service":"another-app","ok":true}"#));
        assert!(probe("200 OK", r#"{"service":"tabularr","ok":true}"#));
        // The app waiting for a person at its gate, whose page the window then shows.
        assert!(probe("503 Service Unavailable", r#"{"service":"tabularr","ok":false}"#));
        assert!(!probe("503 Service Unavailable", r#"{"service":"another-app","ok":false}"#));
        assert!(!probe("502 Bad Gateway", r#"{"service":"tabularr","ok":false}"#));
    }

    /// The window enters the claim code itself, carrying the session and the form token the
    /// claim page handed it, and does nothing on an install that is not waiting for one.
    #[test]
    fn the_window_claims_a_fresh_install_with_the_page_session() {
        let directory = scratch("claim");
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        let server = std::thread::spawn(move || {
            let mut requests = Vec::new();
            for reply in [
                "HTTP/1.0 200 OK\r\nSet-Cookie: tabularr_session=abc; path=/; HttpOnly\r\n\r\n<input type=\"hidden\" name=\"_csrf\" value=\"tok123\">",
                "HTTP/1.0 303 See Other\r\nLocation: /settings/security\r\n\r\n",
            ] {
                let (mut stream, _) = listener.accept().unwrap();
                let mut request = [0; 2048];
                let read = stream.read(&mut request).unwrap();
                requests.push(String::from_utf8_lossy(&request[..read]).into_owned());
                stream.write_all(reply.as_bytes()).unwrap();
            }
            requests
        });
        let endpoint = developer_at(port, &directory);

        assert!(endpoint.claim_if_pending(Duration::from_secs(2)).is_none());
        std::fs::write(directory.join(CLAIM_CODE_FILE), "ABCD-EFGH-JKLM-NPQR\n").unwrap();
        assert_eq!(endpoint.claim_if_pending(Duration::from_secs(2)), Some(Ok(())));

        let requests = server.join().unwrap();
        assert!(requests[0].starts_with("GET /claim "));
        assert!(requests[1].starts_with("POST /claim "));
        assert!(requests[1].contains("\r\nCookie: tabularr_session=abc\r\n"));
        assert!(requests[1].ends_with("_csrf=tok123&code=ABCD-EFGH-JKLM-NPQR"));
    }

    /// A move is told once, and a later move is told again.
    #[test]
    fn a_move_to_this_computer_is_told_once_per_move() {
        let directory = scratch("listen-move");
        let endpoint = endpoint_in(&directory, false);
        assert_eq!(endpoint.untold_listen_move(), None);

        std::fs::create_dir_all(directory.join("runtime")).unwrap();
        std::fs::write(directory.join("runtime").join(LISTEN_MOVE_FILE), "2026-11-20T03:00:00+00:00\n").unwrap();
        assert_eq!(endpoint.untold_listen_move().as_deref(), Some("2026-11-20T03:00:00+00:00"));

        endpoint.mark_listen_move_told("2026-11-20T03:00:00+00:00").unwrap();
        assert_eq!(endpoint.untold_listen_move(), None);

        std::fs::write(directory.join("runtime").join(LISTEN_MOVE_FILE), "2026-12-01T09:00:00+00:00\n").unwrap();
        assert_eq!(endpoint.untold_listen_move().as_deref(), Some("2026-12-01T09:00:00+00:00"));
    }

    #[test]
    fn a_claim_that_is_not_redirected_reports_its_status() {
        assert_eq!(status_of("HTTP/1.1 401 Unauthorized\r\n\r\n"), Some(401));
        assert_eq!(status_of("garbage"), None);
        assert_eq!(session_cookie_in("HTTP/1.0 302 Found\r\nLocation: /\r\n\r\n"), None);
        assert_eq!(form_token_in("<form></form>"), None);
        assert_eq!(form_encode("a b&c=d"), "a%20b%26c%3Dd");
    }

    /// The window follows the Server's own redirect after a claim, and no other host's.
    #[test]
    fn a_claim_lands_on_the_servers_own_page() {
        let at = |location: &str| landing_in(&format!("HTTP/1.0 303 See Other\r\nLocation: {location}\r\n\r\n"));

        assert_eq!(at("/setup/welcome?first=1"), "/setup/welcome?first=1");
        for elsewhere in ["//example.com/", "/\\example.com/", "http://example.com/", ""] {
            assert_eq!(at(elsewhere), "/", "{elsewhere}");
        }
        assert_eq!(landing_in("HTTP/1.0 303 See Other\r\n\r\nLocation: /body"), "/");
    }

    /// A port that is known is never searched for, one the Server still holds is kept, and a
    /// listener that is not Tabularr is passed over.
    #[test]
    fn only_a_guessed_port_moves_and_only_to_tabularr() {
        let serve = |body: &'static str, times: usize| {
            let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
            let port = listener.local_addr().unwrap().port();
            let server = std::thread::spawn(move || {
                for _ in 0..times {
                    let (mut stream, _) = listener.accept().unwrap();
                    let mut request = [0; 256];
                    let _ = stream.read(&mut request);
                    let _ = stream.write_all(format!("HTTP/1.0 200 OK\r\n\r\n{body}").as_bytes());
                }
            });
            (port, server)
        };
        let second = Duration::from_secs(2);
        let free = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
        let (other, other_server) = serve(r#"{"service":"another-app"}"#, 1);
        let (ours, our_server) = serve(r#"{"service":"tabularr","launch":"abc"}"#, 1);

        let known = endpoint_at(free, Path::new(""));
        assert_eq!(known.search_among(&[ours], second), None);
        assert_eq!(known.port(), free);

        let guessed = Endpoint { port_is_a_guess: true, ..developer_at(free, Path::new("")) };
        assert_eq!(guessed.search_among(&[free, ours], second), None, "a held port is kept");
        assert_eq!(guessed.search_among(&[other, ours], second).as_deref(), Some("abc"));
        assert_eq!(guessed.port(), ours);
        assert_eq!(guessed.url(), format!("http://127.0.0.1:{ours}/"));
        other_server.join().unwrap();
        our_server.join().unwrap();
    }

    /// The launch id is what tells a restart, an upgrade's included, from a Server that never
    /// went away.
    #[test]
    fn the_health_answer_carries_the_launch() {
        let ok = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n\r\n";

        assert_eq!(
            launch_in(&format!("{ok}{}", r#"{"service":"tabularr","launch":"abc123"}"#)),
            Some("abc123".into()),
        );
        assert_eq!(
            launch_in(&format!("{ok}{}", r#"{"service":"tabularr"}"#)),
            Some(String::new()),
            "an unsupervised Server answers with no launch",
        );
        assert_eq!(launch_in(&format!("{ok}{}", r#"{"service":"other","launch":"x"}"#)), None);
        assert_eq!(launch_in("HTTP/1.1 502 Bad Gateway\r\n\r\n{}"), None);
    }

    /// The window opens the address its port check judges, never a name that may resolve to
    /// another family.
    #[test]
    fn the_window_opens_the_server_on_127_0_0_1() {
        assert_eq!(endpoint_in(Path::new("."), false).url(), format!("http://127.0.0.1:{DEFAULT_PORT}/"));
    }

    /// The steady check judges who holds the port, so a port nobody holds and a port this
    /// process holds read differently, and a closed listener reads as the Server gone. This test
    /// is a program of the window's own account that is not the installed Server, which only a
    /// developer's window trusts.
    #[test]
    fn the_steady_check_asks_who_holds_the_port() {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let port = listener.local_addr().unwrap().port();
        // Each connection is accepted and held while the check runs, as the Server does, because on
        // a Mac the server side of a connection belongs to no process until it is accepted.
        let acceptor = listener.try_clone().unwrap();
        let accepting = std::thread::spawn(move || {
            let held: Vec<_> = acceptor.incoming().take(2).filter_map(Result::ok).collect();
            std::thread::sleep(Duration::from_secs(3));
            drop(held);
        });
        let developers = developer_at(port, Path::new(""));
        let installed = endpoint_at(port, Path::new(""));

        assert!(developers.is_held_by_the_server(LOOPBACK_CONNECT));
        assert!(!installed.is_held_by_the_server(LOOPBACK_CONNECT), "the installed window trusted another program of its account");
        accepting.join().unwrap();

        drop(listener);
        assert!(!developers.is_held_by_the_server(LOOPBACK_CONNECT));
    }

    #[test]
    fn a_port_nobody_holds_costs_a_probe_no_more_than_the_connect_cap() {
        // A port that was just free. Windows refuses a connect to it only after two seconds
        // of retries, which every probe of a stopped Server used to wait out in part.
        let port = std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
        let endpoint = endpoint_at(port, Path::new(""));

        let started = std::time::Instant::now();
        assert!(!endpoint.is_answering(Duration::from_secs(2)));

        assert!(started.elapsed() < LOOPBACK_CONNECT * 5, "{:?}", started.elapsed());
    }

    fn endpoint_in(dir: &Path, port_overridden: bool) -> Endpoint {
        Endpoint { port_overridden, ..endpoint_at(DEFAULT_PORT, dir) }
    }

    /// A developer's window, opened with `--port=N`, which trusts every program of its account.
    fn developer_at(port: u16, dir: &Path) -> Endpoint {
        Endpoint { port_overridden: true, ..endpoint_at(port, dir) }
    }

    fn endpoint_at(port: u16, dir: &Path) -> Endpoint {
        Endpoint {
            port: AtomicU16::new(port),
            port_is_a_guess: false,
            data_dir: dir.to_path_buf(),
            port_overridden: false,
            follows_config: false,
        }
    }

    /// A person who reads that the port is held sets server.port to a free one while this
    /// window is open, and the Server starts there. The window asks that port as it waits and
    /// moves to it once the Server answers there, and only then, because a setting saved before
    /// a restart names a port nothing serves yet. A port `--port=N` chose never moves.
    #[test]
    fn a_port_set_while_the_window_waits_is_followed_once_the_server_answers_there() {
        // The test's own listener stands in for the Server, so whoever holds the connection is trusted.
        fn anyone(_: &TcpStream) -> bool {
            true
        }
        let second = Duration::from_secs(2);
        let free = || std::net::TcpListener::bind("127.0.0.1:0").unwrap().local_addr().unwrap().port();
        let set_port = |dir: &Path, port: u16| {
            std::fs::write(dir.join("config.json"), format!(r#"{{"global_config":{{"server.port":{port}}}}}"#)).unwrap();
        };
        let dir = scratch("port-setting");
        let old = free();

        let silent = free();
        set_port(&dir, silent);
        let waiting = Endpoint { follows_config: true, ..endpoint_at(old, &dir) };
        assert_eq!(waiting.launch_trusting(second, anyone), None);
        assert_eq!(waiting.port(), old, "a port nothing serves yet is not moved to");

        let listener = std::net::TcpListener::bind("127.0.0.1:0").unwrap();
        let new = listener.local_addr().unwrap().port();
        let server = std::thread::spawn(move || {
            let (mut stream, _) = listener.accept().unwrap();
            let mut request = [0; 256];
            let _ = stream.read(&mut request);
            let _ = stream.write_all(format!("HTTP/1.0 200 OK\r\n\r\n{}", r#"{"service":"tabularr","launch":"new"}"#).as_bytes());
        });
        set_port(&dir, new);
        assert_eq!(waiting.launch_trusting(second, anyone).as_deref(), Some("new"));
        assert_eq!(waiting.port(), new);
        assert_eq!(waiting.url(), format!("http://127.0.0.1:{new}/"));
        server.join().unwrap();

        let chosen = Endpoint { port_overridden: true, ..endpoint_at(old, &dir) };
        assert_eq!(chosen.launch_trusting(second, anyone), None);
        assert_eq!(chosen.port(), old, "a port --port=N chose is kept");
        std::fs::remove_dir_all(&dir).ok();
    }

    fn scratch(name: &str) -> PathBuf {
        let dir = std::env::temp_dir().join(format!("tabularr-shell-{name}-{}", std::process::id()));
        std::fs::remove_dir_all(&dir).ok();
        std::fs::create_dir_all(&dir).unwrap();

        dir
    }

    #[test]
    fn only_an_issue_written_after_the_start_request_is_current() {
        let dir = scratch("startup-issue-time");
        let folder = dir.join("runtime").join(STARTUP_ISSUE_DIR);
        std::fs::create_dir_all(&folder).unwrap();
        let issue = folder.join(STARTUP_ISSUE_FILE);
        std::fs::write(&issue, "\u{feff}A previous launch failed.\n").unwrap();

        let requested_at = SystemTime::now();
        filetime_set(&issue, requested_at - Duration::from_secs(1));
        assert_eq!(endpoint_in(&dir, false).startup_issue_after(requested_at), None);

        filetime_set(&issue, requested_at + Duration::from_secs(1));
        assert_eq!(
            endpoint_in(&dir, false).startup_issue_after(requested_at).as_deref(),
            Some("A previous launch failed."),
        );
        assert_eq!(endpoint_in(&dir, true).startup_issue_after(requested_at), None);

        std::fs::remove_dir_all(&dir).ok();
    }

    /// One prompt per start, however often the port stays silent.
    #[test]
    fn a_start_may_prompt_once() {
        let mut approval = Approval::default();

        assert!(approval.take());
        assert!(!approval.take());
        assert!(!approval.take());
    }

    /// A prompt whose start failed keeps its reason through the asks after it.
    #[test]
    fn a_failed_elevated_start_keeps_its_reason() {
        let mut approval = Approval::default();
        approval.answered(&StartAnswer::Asked);
        assert_eq!(approval.answer(), StartAnswer::Asked, "approved, and still on its way");

        approval.answered(&StartAnswer::Complained("error 2".into()));
        assert_eq!(approval.answer(), StartAnswer::Complained("error 2".into()));
    }

    /// A start that said nothing has it, and one that complained keeps its words.
    #[test]
    fn an_answer_is_a_complaint_only_when_something_was_said() {
        assert_eq!(StartAnswer::from(None), StartAnswer::Asked);
        assert_eq!(StartAnswer::from(Some("busy".into())), StartAnswer::Complained("busy".into()));
    }

    /// The public reason is read when it is a plain file newer than the caller asks for.
    #[cfg(target_os = "linux")]
    #[test]
    fn only_a_plain_public_reason_of_now_is_read() {
        let dir = scratch("public-issue");
        std::fs::create_dir_all(&dir).unwrap();
        let file = dir.join(STARTUP_ISSUE_FILE);
        let before = SystemTime::now() - Duration::from_secs(5);

        assert_eq!(read_public_issue(&file, before), None, "no file");
        std::fs::write(&file, "\n").unwrap();
        assert_eq!(read_public_issue(&file, before), None, "an empty one");
        std::fs::write(&file, "Port 7676 is already in use.\n").unwrap();
        assert_eq!(read_public_issue(&file, before).as_deref(), Some("Port 7676 is already in use."));
        assert_eq!(read_public_issue(&file, SystemTime::now() + Duration::from_secs(5)), None, "an older one");

        let link = dir.join("link");
        std::os::unix::fs::symlink(&file, &link).unwrap();
        assert_eq!(read_public_issue(&link, before), None, "a link leads to a file of the planter's choice");
        let pipe = dir.join("pipe");
        let name = std::ffi::CString::new(pipe.to_str().unwrap()).unwrap();
        // SAFETY: a valid C string.
        assert_eq!(unsafe { libc::mkfifo(name.as_ptr(), 0o644) }, 0);
        assert_eq!(read_public_issue(&pipe, before), None, "a pipe nobody writes would hold the window");

        let _ = std::fs::remove_dir_all(&dir);
    }

    /// A report older than the supervisor's served marker is one the Server has outgrown, which
    /// another account may hold open so that the supervisor cannot remove it. A newer report is
    /// a new problem.
    #[test]
    fn a_report_older_than_the_served_marker_is_no_issue() {
        let dir = scratch("startup-issue-served");
        let folder = dir.join("runtime").join(STARTUP_ISSUE_DIR);
        std::fs::create_dir_all(&folder).unwrap();
        let issue = folder.join(STARTUP_ISSUE_FILE);
        let served = folder.join(STARTUP_SERVED_FILE);
        std::fs::write(&issue, "Port 7676 is already in use.
").unwrap();
        std::fs::write(&served, "").unwrap();

        let requested_at = SystemTime::now();
        filetime_set(&issue, requested_at + Duration::from_secs(1));
        filetime_set(&served, requested_at + Duration::from_secs(2));
        assert_eq!(endpoint_in(&dir, false).startup_issue_after(requested_at), None);
        assert_eq!(endpoint_in(&dir, false).startup_issue(), None);

        filetime_set(&issue, requested_at + Duration::from_secs(3));
        assert_eq!(
            endpoint_in(&dir, false).startup_issue_after(requested_at).as_deref(),
            Some("Port 7676 is already in use."),
        );
        assert_eq!(endpoint_in(&dir, false).startup_issue().as_deref(), Some("Port 7676 is already in use."));

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A machine with nothing registered never runs `schtasks`, whose only answer there is
    /// "The system cannot find the file specified". It names what is missing, carries the
    /// installer's reason, and says how to finish.
    #[test]
    fn nothing_registered_explains_the_unfinished_install() {
        let dir = scratch("not-set-up");
        let folder = dir.join("runtime").join(STARTUP_ISSUE_DIR);
        std::fs::create_dir_all(&folder).unwrap();
        std::fs::write(folder.join(STARTUP_ISSUE_FILE),"Port 7676 is already in use.\n").unwrap();

        let StartAnswer::Complained(said) =
            endpoint_in(&dir, false).start(crate::shape::InstallShape::None, &mut Approval::default()).unwrap()
        else {
            panic!("an unregistered machine always has something to say");
        };
        assert!(said.contains("not set up on this computer"), "{said}");
        assert!(said.contains("Port 7676 is already in use."), "{said}");
        let finish = if cfg!(target_os = "macos") { "to Applications again" } else { "Run the Tabularr setup again" };
        assert!(said.contains(finish), "{said}");

        let bare = not_set_up(false, DEFAULT_PORT, None);
        assert!(!bare.contains("stopped before it finished"), "{bare}");

        let StartAnswer::Complained(developer) =
            endpoint_in(&dir, true).start(crate::shape::InstallShape::None, &mut Approval::default()).unwrap()
        else {
            panic!("a developer's window says how its server starts");
        };
        assert!(developer.contains("Nothing answers on port 7676"), "{developer}");
        assert!(!developer.contains("Port 7676 is already in use."), "{developer}");

        std::fs::remove_dir_all(&dir).ok();
    }

    /// An install of another account is set up, and running its setup again would not start it.
    #[test]
    fn an_install_of_another_account_is_not_unfinished() {
        let said = nothing_to_start(false, DEFAULT_PORT, Some("Port 7676 is already in use."), Some(OtherServer::Silent));
        assert!(said.contains("runs in another Windows account"), "{said}");
        assert!(said.contains("that account has to start it"), "{said}");
        assert!(!said.contains("setup"), "{said}");

        assert_eq!(nothing_to_start(false, DEFAULT_PORT, None, None), not_set_up(false, DEFAULT_PORT, None));
        assert_eq!(nothing_to_start(true, 8080, None, None), not_set_up(true, 8080, None));
    }

    /// A Server another account runs is named with its address, and is not called one to start.
    #[test]
    fn a_running_server_of_another_account_is_named_with_its_address() {
        let said = nothing_to_start(false, 8080, None, Some(OtherServer::Answers));
        assert!(said.contains("runs in another Windows account"), "{said}");
        assert!(said.contains("Open http://127.0.0.1:8080/ in a browser."), "{said}");
        assert!(!said.contains("has to start it"), "{said}");

        // It answers, however its port was found, and no account it runs as is asked for.
        fn answering(body: &'static str) -> u16 {
            let listener = std::net::TcpListener::bind((Ipv4Addr::LOCALHOST, 0)).unwrap();
            let port = listener.local_addr().unwrap().port();
            std::thread::spawn(move || {
                while let Ok((mut stream, _)) = listener.accept() {
                    let mut request = [0; 256];
                    let _ = stream.read(&mut request);
                    let _ = write!(stream, "HTTP/1.0 200 OK\r\n\r\n{body}");
                }
            });

            port
        }
        let guess = |port| Endpoint { port_is_a_guess: true, ..endpoint_at(port, Path::new(".")) };
        let tabularr = answering(r#"{"service":"tabularr","launch":"one"}"#);
        assert_eq!(endpoint_at(tabularr, Path::new(".")).other_server(), OtherServer::Answers);
        assert_eq!(guess(tabularr).other_server(), OtherServer::Answers);

        // Another program on the port says nothing about the Server.
        let another = answering("hello");
        assert_eq!(endpoint_at(another, Path::new(".")).other_server(), OtherServer::Silent);
        assert_eq!(guess(another).other_server(), OtherServer::PortUnknown);
    }

    /// A guessed port nobody listens on says nothing about a Server another account runs elsewhere.
    #[test]
    fn a_hidden_port_is_not_called_a_stopped_server() {
        let said = nothing_to_start(false, DEFAULT_PORT, None, Some(OtherServer::PortUnknown));
        assert_eq!(said, PORT_IS_HIDDEN);

        let listener = std::net::TcpListener::bind((Ipv4Addr::LOCALHOST, 0)).unwrap();
        let held = listener.local_addr().unwrap().port();
        let guess = |port| Endpoint { port_is_a_guess: true, ..endpoint_at(port, Path::new(".")) };
        assert!(!guess(held).port_is_hidden(), "something listens there");
        drop(listener);
        assert!(guess(held).port_is_hidden());
        assert!(!endpoint_at(held, Path::new(".")).port_is_hidden(), "a port this account read is known");
    }

    /// The supervisor reads line 1 and nothing else, so line 1 is the contract.
    #[test]
    fn the_hard_stop_writes_the_intent_the_supervisor_watches_for() {
        let dir = scratch("intent");
        let endpoint = endpoint_in(&dir, false);

        endpoint.request_shutdown().expect("the intent is written");

        let written = std::fs::read_to_string(dir.join("runtime").join("power-intent"))
            .expect("the file is where run-app.ps1 looks");
        let mut lines = written.lines();

        assert_eq!(
            lines.next(),
            Some("shutdown"),
            "Line 1 is the whole contract; anything else reads to the supervisor as an \
             unrecognized intent and it stays down without stopping the server.",
        );
        assert!(
            lines.next().is_some_and(|stamp| stamp.contains('T')),
            "Line 2 should carry a timestamp a person can read.",
        );

        // Nothing is left behind. A stray `.tmp` in the runtime directory is harmless, and
        // it is how a half-written file looks when the rename is dropped.
        let strays: Vec<_> = std::fs::read_dir(dir.join("runtime"))
            .unwrap()
            .filter_map(|entry| entry.ok())
            .filter(|entry| entry.file_name().to_string_lossy().ends_with(".tmp"))
            .collect();
        assert!(strays.is_empty(), "the temporary file was not renamed away");

        std::fs::remove_dir_all(&dir).ok();
    }

    /// The runtime directory does not exist on a machine that has never started the app, and
    /// "the app would not start" is exactly when someone reaches for the hard stop.
    #[test]
    fn the_runtime_directory_is_created_when_it_is_missing() {
        let dir = scratch("intent-fresh");
        let endpoint = endpoint_in(&dir.join("never-booted"), false);

        endpoint.request_shutdown().expect("a missing runtime directory is made, not fatal");

        assert!(dir.join("never-booted").join("runtime").join("power-intent").exists());

        std::fs::remove_dir_all(&dir).ok();
    }

    /// A developer's window does not stop the installed app.
    ///
    /// `--port=N` points the window at a checkout's dev server while `data_dir` still resolves
    /// to ProgramData\Tabularr, so an unguarded write reaches from the thing being
    /// developed to the thing the user uses. The older `schtasks /End` had the same flaw.
    #[test]
    fn a_port_override_refuses_to_stop_anything() {
        let dir = scratch("intent-dev");
        let endpoint = endpoint_in(&dir, true);

        assert!(endpoint.request_shutdown().is_err(), "a --port= window must refuse");
        assert!(
            !dir.join("runtime").join("power-intent").exists(),
            "and it must not have written the file before refusing",
        );

        std::fs::remove_dir_all(&dir).ok();
    }

    /// The shell asks this so a launch that lands mid-shutdown says what is happening
    /// instead of counting silently and then blaming the app for not starting.
    #[test]
    fn a_fresh_shutdown_intent_reads_as_a_shutdown_in_progress() {
        let dir = scratch("stopping");
        let endpoint = endpoint_in(&dir, false);

        assert!(
            !endpoint.shutdown_is_in_progress(),
            "A machine that was never asked to stop is not stopping.",
        );

        endpoint.request_shutdown().expect("the intent is written");

        assert!(endpoint.shutdown_is_in_progress());

        std::fs::remove_dir_all(&dir).ok();
    }

    /// The supervisor deletes the file once it has acted, and a stop from last week must
    /// not make the next launch wait for something that finished long ago.
    #[test]
    fn a_stale_intent_is_not_a_shutdown_in_progress() {
        let dir = scratch("stopping-stale");
        let endpoint = endpoint_in(&dir, false);
        let runtime = dir.join("runtime");
        std::fs::create_dir_all(&runtime).unwrap();

        let intent = runtime.join(POWER_INTENT_FILE);
        std::fs::write(&intent, "shutdown\n2026-09-16T00:00:00Z\n").unwrap();
        let long_ago = std::time::SystemTime::now()
            - Duration::from_secs(FRESH_INTENT_SECONDS + 60);
        filetime_set(&intent, long_ago);

        assert!(!endpoint.shutdown_is_in_progress());

        std::fs::remove_dir_all(&dir).ok();
    }

    /// Line 1 is the whole contract, so a restart must not read as a shutdown: the app is
    /// coming back on its own and the window has nothing to wait out.
    #[test]
    fn a_restart_intent_is_not_a_shutdown() {
        let dir = scratch("stopping-restart");
        let endpoint = endpoint_in(&dir, false);
        let runtime = dir.join("runtime");
        std::fs::create_dir_all(&runtime).unwrap();
        std::fs::write(runtime.join(POWER_INTENT_FILE), "restart\n2026-09-16T00:00:00Z\n").unwrap();

        assert!(!endpoint.shutdown_is_in_progress());

        std::fs::remove_dir_all(&dir).ok();
    }

    /// Backdate a file, because a sweeper checked inside its own freshness window proves
    /// nothing about what happens outside it.
    fn filetime_set(path: &Path, when: std::time::SystemTime) {
        let file = std::fs::OpenOptions::new().write(true).open(path).unwrap();
        file.set_modified(when).unwrap();
    }

    #[cfg(target_os = "linux")]
    #[test]
    fn the_data_root_is_data_dir_when_set_and_the_packages_otherwise() {
        assert_eq!(data_root_from(None), PathBuf::from(LINUX_DATA_ROOT));
        assert_eq!(data_root_from(Some("".into())), PathBuf::from(LINUX_DATA_ROOT));
        assert_eq!(data_root_from(Some("/srv/tabularr".into())), PathBuf::from("/srv/tabularr"));
        assert_eq!(LINUX_DATA_ROOT, "/var/lib/tabularr", "the packages create this path");
    }

    /// The agent serves from Application Support, which holds a space every path has to survive.
    #[cfg(target_os = "macos")]
    #[test]
    fn the_mac_data_root_is_in_application_support() {
        assert_eq!(
            mac_data_root_under(Some("/Users/someone".into())),
            PathBuf::from("/Users/someone/Library/Application Support/Tabularr"),
        );
    }

    /// `TABULARR_PORT` is the launcher's first step, and a value that is not a port
    /// falls through to config.json rather than opening a window onto nothing.
    #[cfg(any(target_os = "linux", target_os = "macos"))]
    #[test]
    fn tabularr_port_counts_only_when_it_is_a_port() {
        assert_eq!(port_from(Some("9191")), Some(9191));
        assert_eq!(port_from(Some(" 9191\n")), Some(9191));
        for bad in ["", "0", "70000", "http://localhost:9191/"] {
            assert_eq!(port_from(Some(bad)), None, "{bad:?} is not a port");
        }
        assert_eq!(port_from(None), None);
    }

    #[test]
    fn a_config_this_account_cannot_read_names_no_port() {
        assert_eq!(read_port(Path::new("Z:\\nothing\\here.json")), None);
    }

    #[test]
    fn a_loopback_request_names_the_port_in_its_host() {
        assert_eq!(
            loopback_request("GET /claim", 7676),
            "GET /claim HTTP/1.0\r\nHost: localhost:7676\r\nConnection: close\r\n\r\n"
        );
        assert_eq!(
            loopback_head("POST /claim", 8811),
            "POST /claim HTTP/1.0\r\nHost: localhost:8811\r\nConnection: close\r\n"
        );
    }

    #[test]
    fn port_is_read_as_a_number_or_a_string() {
        let dir = std::env::temp_dir().join(format!("tabularr-shell-port-{}", std::process::id()));
        std::fs::create_dir_all(&dir).unwrap();

        let numeric = dir.join("numeric.json");
        std::fs::write(&numeric, r#"{"global_config":{"server.port":9123}}"#).unwrap();
        assert_eq!(read_port(&numeric), Some(9123));

        let stringly = dir.join("stringly.json");
        std::fs::write(&stringly, r#"{"global_config":{"server.port":"9124"}}"#).unwrap();
        assert_eq!(read_port(&stringly), Some(9124));

        // A file that cannot be understood names no port, as one that cannot be read does not.
        let broken = dir.join("broken.json");
        std::fs::write(&broken, "{not json").unwrap();
        assert_eq!(read_port(&broken), None);

        // Out of range and absent have the same correct answer.
        let huge = dir.join("huge.json");
        std::fs::write(&huge, r#"{"global_config":{"server.port":70000}}"#).unwrap();
        assert_eq!(read_port(&huge), Some(DEFAULT_PORT));

        let empty = dir.join("empty.json");
        std::fs::write(&empty, "{}").unwrap();
        assert_eq!(read_port(&empty), Some(DEFAULT_PORT));

        std::fs::remove_dir_all(&dir).ok();
    }
}
