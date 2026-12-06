//! Whether the program at the other end of a connection to the app's port is this machine's Server.
//!
//! Any program can answer the health request with `"service": "tabularr"`. While the Server is
//! down, another account on the machine may listen on its port, and this window would then
//! show that account's page and send it the claim code. So before either, the window asks the
//! system who owns the connection it just made and who listens on the port, and trusts them
//! only when every one is the Server. The listeners alone are not enough, because a program
//! can accept the connection and close its listener before the Server binds.
//!
//! A program of this window's own account is trusted only when it is the installed Server's own
//! program, because any program of the account can answer on the port while the Server is
//! stopped, such as a Python server or Docker Desktop's port publisher on a Mac, and the window
//! would show its page as Tabularr's. A developer's window, opened with `--port=N`, trusts every
//! program of its account instead, because a checkout serves with `php -S` or a FrankenPHP of
//! its own, through [`serves_this_account`].
//!
//! On Linux the Server runs as the `tabularr` user under systemd. A socket owned by root, such as
//! Docker's proxy for a published port, is trusted too, because root can replace the Server
//! anyway. The package's window and Server are installed together, so no program of the window's
//! own account is the installed Server.
//!
//! On Windows a standard account may not open the service's process, so a process is the
//! Server when it descends from the `tabularr` service's own process, which the service
//! manager names, or when it runs as this window's own user from the install's own
//! `runtime\frankenphp\frankenphp.exe`, as the Desktop shape's Server does.
//!
//! On macOS the Server is this user's launchd agent, and the kernel describes the sockets of this
//! account's own processes, because macOS shows an account no other account's processes. The
//! Server's listener and its side of the connection must both be among them, held by a program
//! whose running code carries the Developer ID signature of Tabularr's team, which
//! `signature.rs` checks. Every folder a Mac Server runs from is one the account can write, so the
//! folder decides nothing there.

use std::net::TcpStream;

/// The account the Linux package's unit runs the Server as. See `deploy/linux/tabularr.service`.
#[cfg(any(target_os = "linux", test))]
const LINUX_SERVER_USER: &str = "tabularr";

/// The TCP state Linux writes for a listening socket in `/proc/net/tcp`.
#[cfg(any(target_os = "linux", test))]
const LINUX_TCP_LISTEN: &str = "0A";

/// The TCP state Linux writes for an established connection in `/proc/net/tcp`.
#[cfg(any(target_os = "linux", test))]
const LINUX_TCP_ESTABLISHED: &str = "01";

/// How long the Server has to accept a connection before another account is said to hold it.
#[cfg(target_os = "linux")]
const ACCEPTED_WITHIN: std::time::Duration = std::time::Duration::from_secs(2);

/// The kernel's socket tables, which any account may read.
#[cfg(target_os = "linux")]
const LINUX_TABLES: [&str; 2] = ["/proc/net/tcp", "/proc/net/tcp6"];

/// 127.0.0.1 as `/proc/net/tcp` writes it, and as `/proc/net/tcp6` writes it mapped into IPv6.
#[cfg(any(target_os = "linux", test))]
const LINUX_LOOPBACK: [&str; 2] = ["0100007F", "0000000000000000FFFF00000100007F"];

/// True when the program that holds the server side of `stream`, and every listener on its
/// port, is this machine's Server. `stream` is a connection to 127.0.0.1 that has sent nothing.
#[cfg(target_os = "linux")]
pub fn serves(stream: &TcpStream) -> bool {
    held_by(stream, &[Some(0), uid_of(LINUX_SERVER_USER)])
}

/// [`serves`] for a developer's window, which also trusts every program of its own account.
#[cfg(target_os = "linux")]
pub fn serves_this_account(stream: &TcpStream) -> bool {
    held_by(stream, &[Some(0), Some(unsafe { libc::getuid() }), uid_of(LINUX_SERVER_USER)])
}

/// True when the program that holds the server side of `stream`, and every listener on its port,
/// is the package's Server, run as the account its unit names. It trusts neither this window's
/// own account nor root, as [`serves`] does, because what is sent here is the claim code.
///
/// The kernel lists a connection nobody has accepted yet as root's, so this waits a moment for
/// the Server to accept it.
#[cfg(target_os = "linux")]
pub fn serves_as_the_package(stream: &TcpStream) -> bool {
    let trusted = [uid_of(LINUX_SERVER_USER)];
    let asked_at = std::time::Instant::now();
    while !held_by(stream, &trusted) {
        if asked_at.elapsed() >= ACCEPTED_WITHIN {
            return false;
        }
        std::thread::sleep(std::time::Duration::from_millis(20));
    }

    true
}

#[cfg(target_os = "linux")]
fn held_by(stream: &TcpStream, trusted: &[Option<u32>]) -> bool {
    let (Ok(client), Ok(server)) = (stream.local_addr(), stream.peer_addr()) else { return false };
    let Some(tables) = linux_tables(&LINUX_TABLES) else { return false };
    let mut owners = Vec::new();
    let mut ends = Vec::new();
    for text in tables {
        owners.extend(listening_uids(&text, server.port()));
        ends.extend(server_end_uids(&text, server.port(), client.port()));
    }

    !owners.is_empty() && !ends.is_empty() && owners.iter().chain(&ends).all(|uid| trusted.contains(&Some(*uid)))
}

/// The ports this machine's installed Server listens on: those of the package's account on Linux,
/// and those under the service's own process on Windows. Any account may ask. It is empty where
/// the Server runs as the window's own account, which can read its port from config.json.
pub fn server_ports() -> Vec<u16> {
    #[cfg(target_os = "linux")]
    {
        let Some(account) = uid_of(LINUX_SERVER_USER) else { return Vec::new() };
        let tables = linux_tables(&LINUX_TABLES).unwrap_or_default();
        let mut ports: Vec<u16> = tables.iter().flat_map(|table| ports_of(table, account)).collect();
        ports.sort_unstable();
        ports.dedup();

        ports
    }

    #[cfg(windows)]
    {
        win::service_ports()
    }

    #[cfg(target_os = "macos")]
    {
        Vec::new()
    }
}

/// The programs of this window's own account that listen on `port`, each named as `python3 (pid
/// 2829)` and marked when it is a Tabularr runtime's FrankenPHP, found the way `ss -p` finds them: the inode of each listening socket of this account
/// comes from the socket tables, and the process that holds that socket is the one of this
/// account's processes with a descriptor on it.
///
/// Only this account's processes are read, because `/proc/<pid>/fd` of another account's process
/// is closed to it, and the Server, which runs as the package's own account, is never among them.
/// Reading a descriptor's link names the socket from the kernel's memory and opens no file, so a
/// share that stopped answering cannot hold the walk.
#[cfg(target_os = "linux")]
pub fn own_listeners(port: u16) -> Vec<PortHolder> {
    use std::os::unix::fs::MetadataExt;

    let uid = unsafe { libc::getuid() };
    let inodes: Vec<u64> =
        linux_tables(&LINUX_TABLES).unwrap_or_default().iter().flat_map(|table| listening_inodes(table, port, uid)).collect();
    if inodes.is_empty() {
        return Vec::new();
    }
    let Ok(processes) = std::fs::read_dir("/proc") else { return Vec::new() };
    let package = file_identity(std::path::Path::new(LINUX_RUNTIME_FRANKENPHP));

    let mut named = Vec::new();
    for process in processes.flatten() {
        let Some(pid) = process.file_name().to_str().and_then(|name| name.parse::<u32>().ok()) else { continue };
        if process.metadata().ok().map(|metadata| metadata.uid()) != Some(uid) {
            continue;
        }
        let Ok(descriptors) = std::fs::read_dir(process.path().join("fd")) else { continue };
        let holds = descriptors.flatten().any(|descriptor| {
            std::fs::read_link(descriptor.path())
                .ok()
                .and_then(|link| socket_inode(&link.to_string_lossy()))
                .is_some_and(|inode| inodes.contains(&inode))
        });
        if holds {
            let name = std::fs::read_to_string(process.path().join("comm")).unwrap_or_default();
            let exe = std::fs::read_link(process.path().join("exe")).map(|link| link.to_string_lossy().into_owned()).unwrap_or_default();
            let tabularr = is_tabularr_runtime(&exe, file_identity(&process.path().join("exe")), package);
            named.push(PortHolder { named: program_name(name.trim(), pid), tabularr });
        }
    }

    named
}

/// A program of the window's own account that listens on the Server's port, as the Linux start
/// screen names it.
#[cfg(any(target_os = "linux", test))]
#[derive(Clone, Debug, PartialEq, Eq)]
pub struct PortHolder {
    /// The program's name and process id, such as `python3 (pid 2829)`.
    pub named: String,
    /// True when the program is a Tabularr runtime's FrankenPHP, so the start screen calls it a
    /// copy of Tabularr's server program rather than another program.
    pub tabularr: bool,
}

/// The FrankenPHP of the Tabularr runtime that the Debian, RPM, and Arch packages all install.
#[cfg(any(target_os = "linux", test))]
const LINUX_RUNTIME_FRANKENPHP: &str = "/opt/tabularr/runtime/frankenphp/frankenphp";

/// True when a program is the FrankenPHP of a Tabularr runtime: `exe` is the link
/// `/proc/<pid>/exe` holds, `running` the file it runs, and `package` the package's file.
///
/// The program's name does not decide, because the account can run any FrankenPHP, or any program
/// it names frankenphp, from a folder of its own. The link's path does not decide alone either,
/// because the account can make a mount namespace of its own in which a file of its own lies at the
/// package's path, and the link then names that path. So the file that runs must be the package's
/// file, which is root's, started by hand or by an older unit. An upgrade that replaced the file
/// leaves the running one marked as deleted, and it is still that copy when it is root's, because
/// only root removes a file from the package's folder.
#[cfg(any(target_os = "linux", test))]
fn is_tabularr_runtime(exe: &str, running: Option<FileIdentity>, package: Option<FileIdentity>) -> bool {
    let Some(running) = running else { return false };

    match exe.strip_suffix(" (deleted)") {
        Some(path) => path == LINUX_RUNTIME_FRANKENPHP && running.owner == 0,
        None => exe == LINUX_RUNTIME_FRANKENPHP && package == Some(running),
    }
}

/// A file as the system knows it: the device it lies on, its inode, and the account that owns it.
#[cfg(any(target_os = "linux", test))]
#[derive(Clone, Copy, Debug, PartialEq, Eq)]
struct FileIdentity {
    device: u64,
    inode: u64,
    owner: u32,
}

/// The identity of the file at `path`, following links, as `/proc/<pid>/exe` leads to the file a
/// program runs, also one in another mount namespace or one that was removed.
#[cfg(target_os = "linux")]
fn file_identity(path: &std::path::Path) -> Option<FileIdentity> {
    use std::os::unix::fs::MetadataExt;

    std::fs::metadata(path).ok().map(|metadata| FileIdentity { device: metadata.dev(), inode: metadata.ino(), owner: metadata.uid() })
}

/// The inode of each socket of account `uid` that listens on `port` in one `/proc/net/tcp` or
/// `tcp6` table.
#[cfg(any(target_os = "linux", test))]
fn listening_inodes(table: &str, port: u16, uid: u32) -> Vec<u64> {
    table_rows(table)
        .filter(|row| row.local.1 == Some(port) && row.state == LINUX_TCP_LISTEN && row.uid == uid)
        .filter_map(|row| row.inode)
        .filter(|inode| *inode != 0)
        .collect()
}

/// The inode a descriptor's link names when the descriptor is a socket, which Linux writes as
/// `socket:[41201]`.
#[cfg(any(target_os = "linux", test))]
fn socket_inode(link: &str) -> Option<u64> {
    link.strip_prefix("socket:[")?.strip_suffix(']')?.parse().ok()
}

/// A program as the start screen names it, by its name and its process id, as the Server's own
/// port check names one on Windows and macOS.
#[cfg(any(target_os = "linux", target_os = "macos", test))]
fn program_name(name: &str, pid: u32) -> String {
    let name = if name.is_empty() { "a program the system does not name" } else { name };

    format!("{name} (pid {pid})")
}

/// True when the program that holds the server side of `stream`, and every listener on its
/// port, is this machine's Server. `stream` is a connection to 127.0.0.1 that has sent nothing.
#[cfg(windows)]
pub fn serves(stream: &TcpStream) -> bool {
    let (Ok(client), Ok(server)) = (stream.local_addr(), stream.peer_addr()) else { return false };

    win::serves(server.port(), client.port(), false)
}

/// [`serves`] for a developer's window, which also trusts every program of its own account.
#[cfg(windows)]
pub fn serves_this_account(stream: &TcpStream) -> bool {
    let (Ok(client), Ok(server)) = (stream.local_addr(), stream.peer_addr()) else { return false };

    win::serves(server.port(), client.port(), true)
}

/// How long the Server has to accept a connection on macOS. Until it does, the server side is in
/// no process's file table, so it is looked for again every 20 ms. Caddy accepts within a
/// millisecond on an idle Mac.
#[cfg(target_os = "macos")]
const MACOS_ACCEPTED_WITHIN: std::time::Duration = std::time::Duration::from_secs(2);

/// True when the Server's own program holds every listener this account has on the port of
/// `stream` and the server side of `stream`. `stream` is a connection to 127.0.0.1 that has sent
/// nothing.
///
/// macOS lists only this account's own processes to it, so a connection another account accepted
/// has no server side among them and is refused. The Server is this user's launchd agent.
///
/// The kernel is asked about each socket of this account's processes and about nothing else. It is
/// not asked through `lsof`, which asks about every open file, because a file on a share whose
/// server has gone silent holds that question in the kernel until macOS unmounts the share, up to
/// ten minutes later, and no signal ends it.
#[cfg(target_os = "macos")]
pub fn serves(stream: &TcpStream) -> bool {
    let Some(team) = crate::signature::trusted() else { return false };

    mac_serves(stream, &|pid| crate::signature::is_signed_by(pid, team))
}

/// A program of this account that listens on `port` and that [`serves`] would refuse, because its
/// running code does not carry the Developer ID signature of Tabularr's team, named as `frankenphp
/// (pid 89327)` with the file it runs and whether it is a Server Homebrew installed, or None when
/// every listener of this account carries it or none listens.
///
/// A Homebrew Server runs from a copy in the data root, so it is told by its working folder, which
/// Homebrew's service sets to the keg's libexec folder, or by a program inside the keg.
#[cfg(target_os = "macos")]
pub fn unsigned_listener(port: u16) -> Option<(String, std::path::PathBuf, bool)> {
    use socket_fdinfo::TSI_S_LISTEN;

    let team = crate::signature::trusted();
    own_tcp_sockets()
        .into_iter()
        .filter(|(_, socket)| socket.state == TSI_S_LISTEN && socket.local.port() == port)
        .map(|(pid, _)| pid)
        .find(|pid| !team.is_some_and(|team| crate::signature::is_signed_by(*pid, team)))
        .map(|pid| {
            let path = pid_path(pid).unwrap_or_default();
            let name = path.file_name().map(|name| name.to_string_lossy().into_owned()).unwrap_or_default();
            let homebrew = is_homebrew_keg(&path) || pid_cwd(pid).is_some_and(|folder| is_homebrew_keg(&folder));

            (program_name(&name, pid.unsigned_abs()), path, homebrew)
        })
}

/// Whether `path` lies in a Homebrew keg of Tabularr, a folder below `Cellar/tabularr` in any
/// Homebrew prefix.
#[cfg(any(target_os = "macos", test))]
fn is_homebrew_keg(path: &std::path::Path) -> bool {
    let parts: Vec<&std::ffi::OsStr> = path.components().map(|part| part.as_os_str()).collect();

    parts.windows(3).any(|three| three[0] == "Cellar" && three[1] == "tabularr")
}

/// The working folder of a process of this account, as the kernel names it.
#[cfg(target_os = "macos")]
fn pid_cwd(pid: i32) -> Option<std::path::PathBuf> {
    use std::os::unix::ffi::OsStrExt;

    let size = std::mem::size_of::<libc::proc_vnodepathinfo>();
    // SAFETY: the struct is plain data, for which all zeros is a valid value.
    let mut info: libc::proc_vnodepathinfo = unsafe { std::mem::zeroed() };
    // SAFETY: the kernel writes at most `size` bytes into `info`, which is that large.
    let written = unsafe { libc::proc_pidinfo(pid, libc::PROC_PIDVNODEPATHINFO, 0, std::ptr::addr_of_mut!(info).cast::<std::ffi::c_void>(), i32::try_from(size).ok()?) };
    if usize::try_from(written).ok() != Some(size) {
        return None;
    }
    // SAFETY: `vip_path` is MAXPATHLEN bytes in 32 rows of 32, laid out as one array.
    let bytes = unsafe { std::slice::from_raw_parts(info.pvi_cdir.vip_path.as_ptr().cast::<u8>(), 32 * 32) };
    let end = bytes.iter().position(|byte| *byte == 0)?;

    (end > 0).then(|| std::path::PathBuf::from(std::ffi::OsStr::from_bytes(&bytes[..end])))
}

/// [`serves`] for a developer's window, which also trusts every program of its own account.
#[cfg(target_os = "macos")]
pub fn serves_this_account(stream: &TcpStream) -> bool {
    mac_serves(stream, &|_| true)
}

#[cfg(target_os = "macos")]
fn mac_serves(stream: &TcpStream, trusted: &dyn Fn(i32) -> bool) -> bool {
    let (Ok(client), Ok(server)) = (stream.local_addr(), stream.peer_addr()) else { return false };
    let asked_at = std::time::Instant::now();
    while !sockets_serve(&own_tcp_sockets(), server.port(), client.port(), trusted) {
        if asked_at.elapsed() >= MACOS_ACCEPTED_WITHIN {
            return false;
        }
        std::thread::sleep(std::time::Duration::from_millis(20));
    }

    true
}

/// The real path of a process's program, as the kernel names it.
#[cfg(target_os = "macos")]
fn pid_path(pid: i32) -> Option<std::path::PathBuf> {
    use std::os::unix::ffi::OsStrExt;

    /// `PROC_PIDPATHINFO_MAXSIZE` of `<libproc.h>`.
    const PATH_SIZE: usize = 4 * 1024;
    let mut buffer = vec![0u8; PATH_SIZE];
    // SAFETY: the buffer holds PATH_SIZE bytes, and the kernel writes no more.
    let written = unsafe { libc::proc_pidpath(pid, buffer.as_mut_ptr().cast::<std::ffi::c_void>(), PATH_SIZE as u32) };
    let written = usize::try_from(written).ok().filter(|written| *written > 0)?;

    Some(std::path::PathBuf::from(std::ffi::OsStr::from_bytes(&buffer[..written])))
}

/// One TCP socket, as the kernel describes it in `struct socket_fdinfo`.
#[cfg(any(target_os = "macos", test))]
#[derive(Debug, Clone, Copy, PartialEq, Eq)]
struct MacTcpSocket {
    /// The state, `TSI_S_LISTEN` or `TSI_S_ESTABLISHED` among others.
    state: i32,
    local: std::net::SocketAddr,
    remote: std::net::SocketAddr,
}

/// `struct socket_fdinfo` of `<sys/proc_info.h>`, which `proc_pidfdinfo` fills: its size and the
/// offset of each field read here, measured with `offsetof` on macOS 27 for arm64. The layout is
/// the kernel's interface to `lsof` and `netstat`.
#[cfg(any(target_os = "macos", test))]
mod socket_fdinfo {
    pub const SIZE: usize = 792;
    /// `psi.soi_kind`, which is `SOCKINFO_TCP` for a TCP socket.
    pub const KIND: usize = 256;
    /// `psi.soi_proto.pri_tcp.tcpsi_ini.insi_fport`, the remote port in network byte order.
    pub const REMOTE_PORT: usize = 264;
    /// `insi_lport`, the local port in network byte order.
    pub const LOCAL_PORT: usize = 268;
    /// `insi_vflag`, `INI_IPV4` or `INI_IPV6`.
    pub const FAMILY: usize = 288;
    /// `insi_faddr`, 16 bytes, which hold an IPv4 address in their last 4.
    pub const REMOTE_ADDRESS: usize = 296;
    /// `insi_laddr`, laid out as `insi_faddr` is.
    pub const LOCAL_ADDRESS: usize = 312;
    /// `psi.soi_proto.pri_tcp.tcpsi_state`.
    pub const STATE: usize = 344;
    pub const SOCKINFO_TCP: i32 = 2;
    pub const INI_IPV4: u8 = 1;
    pub const INI_IPV6: u8 = 2;
    pub const TSI_S_LISTEN: i32 = 1;
    pub const TSI_S_ESTABLISHED: i32 = 4;
}

/// The TCP socket a `struct socket_fdinfo` describes, or None for another kind of socket, a short
/// answer, or one with neither family, which a closed socket has.
#[cfg(any(target_os = "macos", test))]
fn mac_tcp_socket(info: &[u8]) -> Option<MacTcpSocket> {
    use socket_fdinfo as at;
    use std::net::{IpAddr, Ipv4Addr, Ipv6Addr, SocketAddr};

    let int = |offset: usize| -> i32 { i32::from_ne_bytes(info[offset..offset + 4].try_into().expect("four bytes")) };
    let port = |offset: usize| u16::from_be_bytes([info[offset], info[offset + 1]]);
    if info.len() < at::SIZE || int(at::KIND) != at::SOCKINFO_TCP {
        return None;
    }
    let family = info[at::FAMILY];
    let address = |offset: usize| -> Option<IpAddr> {
        let bytes: [u8; 16] = info[offset..offset + 16].try_into().ok()?;
        if family & at::INI_IPV4 != 0 {
            Some(IpAddr::V4(Ipv4Addr::new(bytes[12], bytes[13], bytes[14], bytes[15])))
        } else if family & at::INI_IPV6 != 0 {
            Some(IpAddr::V6(Ipv6Addr::from(bytes)))
        } else {
            None
        }
    };

    Some(MacTcpSocket {
        state: int(at::STATE),
        local: SocketAddr::new(address(at::LOCAL_ADDRESS)?, port(at::LOCAL_PORT)),
        remote: SocketAddr::new(address(at::REMOTE_ADDRESS)?, port(at::REMOTE_PORT)),
    })
}

/// Every TCP socket the processes of this account hold, with the process that holds it. A process
/// that ends while it is read is passed over, and a list the kernel will not give is empty, which
/// trusts nothing.
#[cfg(target_os = "macos")]
fn own_tcp_sockets() -> Vec<(i32, MacTcpSocket)> {
    use std::ffi::c_void;

    /// `PROC_UID_ONLY` of `<libproc.h>`, the processes of one effective uid.
    const PROC_UID_ONLY: u32 = 4;
    /// `PROC_PIDFDSOCKETINFO` of `<sys/proc_info.h>`.
    const PROC_PIDFDSOCKETINFO: libc::c_int = 3;

    let uid = unsafe { libc::getuid() };
    // SAFETY: a null buffer asks only for the size the list needs, in bytes.
    let needed = unsafe { libc::proc_listpids(PROC_UID_ONLY, uid, std::ptr::null_mut(), 0) };
    let Ok(needed) = usize::try_from(needed) else { return Vec::new() };
    let mut pids = vec![0 as libc::c_int; needed / size_of::<libc::c_int>() + 64];
    let size = libc::c_int::try_from(pids.len() * size_of::<libc::c_int>()).unwrap_or(libc::c_int::MAX);
    // SAFETY: the buffer holds `size` bytes, and the kernel writes no more.
    let written = unsafe { libc::proc_listpids(PROC_UID_ONLY, uid, pids.as_mut_ptr().cast::<c_void>(), size) };
    pids.truncate(usize::try_from(written).unwrap_or(0) / size_of::<libc::c_int>());

    let mut sockets = Vec::new();
    let mut info = vec![0u8; socket_fdinfo::SIZE];
    for pid in pids.into_iter().filter(|pid| *pid > 0) {
        // SAFETY: as above, a null buffer asks for the size alone.
        let needed = unsafe { libc::proc_pidinfo(pid, libc::PROC_PIDLISTFDS, 0, std::ptr::null_mut(), 0) };
        let Ok(needed) = usize::try_from(needed) else { continue };
        let mut fds = vec![libc::proc_fdinfo { proc_fd: 0, proc_fdtype: 0 }; needed / size_of::<libc::proc_fdinfo>() + 32];
        let size = libc::c_int::try_from(fds.len() * size_of::<libc::proc_fdinfo>()).unwrap_or(libc::c_int::MAX);
        // SAFETY: the buffer holds `size` bytes of `proc_fdinfo`, which is what the kernel writes.
        let written = unsafe { libc::proc_pidinfo(pid, libc::PROC_PIDLISTFDS, 0, fds.as_mut_ptr().cast::<c_void>(), size) };
        fds.truncate(usize::try_from(written).unwrap_or(0) / size_of::<libc::proc_fdinfo>());
        for fd in fds.iter().filter(|fd| fd.proc_fdtype == libc::PROX_FDTYPE_SOCKET as u32) {
            // SAFETY: `info` holds the whole `struct socket_fdinfo`, and the kernel writes no more.
            let written = unsafe {
                libc::proc_pidfdinfo(pid, fd.proc_fd, PROC_PIDFDSOCKETINFO, info.as_mut_ptr().cast::<c_void>(), socket_fdinfo::SIZE as libc::c_int)
            };
            if usize::try_from(written).is_ok_and(|written| written == socket_fdinfo::SIZE) {
                sockets.extend(mac_tcp_socket(&info).map(|socket| (pid, socket)));
            }
        }
    }

    sockets
}

/// Whether the sockets hold a listener on `port` and the server side of the loopback connection
/// from `client_port`, and a process `trusted` accepts holds every one of them.
#[cfg(any(target_os = "macos", test))]
fn sockets_serve(sockets: &[(i32, MacTcpSocket)], port: u16, client_port: u16, trusted: &dyn Fn(i32) -> bool) -> bool {
    use socket_fdinfo::{TSI_S_ESTABLISHED, TSI_S_LISTEN};

    let listeners: Vec<i32> =
        sockets.iter().filter(|(_, socket)| socket.state == TSI_S_LISTEN && socket.local.port() == port).map(|(pid, _)| *pid).collect();
    let ends: Vec<i32> = sockets
        .iter()
        .filter(|(_, socket)| {
            socket.state == TSI_S_ESTABLISHED
                && socket.local.port() == port
                && socket.remote.port() == client_port
                && is_loopback(socket.local.ip())
                && is_loopback(socket.remote.ip())
        })
        .map(|(pid, _)| *pid)
        .collect();

    !listeners.is_empty() && !ends.is_empty() && listeners.iter().chain(&ends).all(|pid| trusted(*pid))
}

/// Whether an address is a loopback address of either family.
#[cfg(any(target_os = "macos", test))]
fn is_loopback(ip: std::net::IpAddr) -> bool {
    match ip {
        std::net::IpAddr::V6(v6) => v6.is_loopback() || v6.to_ipv4_mapped().is_some_and(|v4| v4.is_loopback()),
        ip => ip.is_loopback(),
    }
}

/// The text of each socket table, or None when one exists and could not be read.
///
/// A table that is absent is skipped, because a kernel without IPv6 has no `tcp6` and no
/// socket on it. One that exists but cannot be read would hide its listeners, so the port
/// then reads as another program's.
#[cfg(any(target_os = "linux", test))]
fn linux_tables(paths: &[&str]) -> Option<Vec<String>> {
    let mut tables = Vec::new();
    for path in paths {
        match std::fs::read_to_string(path) {
            Ok(text) => tables.push(text),
            Err(error) if error.kind() == std::io::ErrorKind::NotFound => {}
            Err(_) => return None,
        }
    }

    Some(tables)
}

/// The uid of each listening socket on `port` in one `/proc/net/tcp` or `tcp6` table.
///
/// A row is `sl local_address rem_address st queues timer retransmits uid ...`, with the port
/// as four hex digits after the colon of the local address.
#[cfg(any(target_os = "linux", test))]
fn listening_uids(table: &str, port: u16) -> Vec<u32> {
    table_rows(table)
        .filter(|row| row.local.1 == Some(port) && row.state == LINUX_TCP_LISTEN)
        .map(|row| row.uid)
        .collect()
}

/// The ports one account listens on in one `/proc/net/tcp` or `tcp6` table.
#[cfg(any(target_os = "linux", test))]
fn ports_of(table: &str, uid: u32) -> Vec<u16> {
    table_rows(table)
        .filter(|row| row.state == LINUX_TCP_LISTEN && row.uid == uid)
        .filter_map(|row| row.local.1)
        .collect()
}

/// The uid of the server side of the connection from 127.0.0.1:`client_port` to `port`.
///
/// A connection the server has not accepted yet has this row too, with uid 0. Measured on Linux
/// 6.8.
#[cfg(any(target_os = "linux", test))]
fn server_end_uids(table: &str, port: u16, client_port: u16) -> Vec<u32> {
    table_rows(table)
        .filter(|row| {
            row.state == LINUX_TCP_ESTABLISHED
                && row.local.1 == Some(port)
                && row.remote.1 == Some(client_port)
                && LINUX_LOOPBACK.contains(&row.local.0)
                && LINUX_LOOPBACK.contains(&row.remote.0)
        })
        .map(|row| row.uid)
        .collect()
}

/// One `/proc/net/tcp` row: each address as its hex text and its port, the state, the uid, and
/// the socket's inode, which names it among a process's descriptors.
#[cfg(any(target_os = "linux", test))]
struct TableRow<'a> {
    local: (&'a str, Option<u16>),
    remote: (&'a str, Option<u16>),
    state: &'a str,
    uid: u32,
    inode: Option<u64>,
}

/// An address field as its hex host and its port, which follows the last colon.
#[cfg(any(target_os = "linux", test))]
fn address(text: &str) -> (&str, Option<u16>) {
    let (host, port) = text.rsplit_once(':').unwrap_or((text, ""));

    (host, u16::from_str_radix(port, 16).ok())
}

#[cfg(any(target_os = "linux", test))]
fn table_rows(table: &str) -> impl Iterator<Item = TableRow<'_>> {
    table.lines().skip(1).filter_map(|line| {
        let fields: Vec<&str> = line.split_whitespace().collect();

        Some(TableRow {
            local: address(fields.get(1)?),
            remote: address(fields.get(2)?),
            state: fields.get(3)?,
            uid: fields.get(7)?.parse().ok()?,
            inode: fields.get(9).and_then(|inode| inode.parse().ok()),
        })
    })
}

/// The uid of a local account, or None when it does not exist.
#[cfg(target_os = "linux")]
fn uid_of(name: &str) -> Option<u32> {
    let name = std::ffi::CString::new(name).ok()?;
    let mut entry: libc::passwd = unsafe { std::mem::zeroed() };
    let mut buffer = vec![0 as libc::c_char; 16 * 1024];
    let mut found: *mut libc::passwd = std::ptr::null_mut();
    let status = unsafe {
        libc::getpwnam_r(name.as_ptr(), &mut entry, buffer.as_mut_ptr(), buffer.len(), &mut found)
    };

    (status == 0 && !found.is_null()).then_some(entry.pw_uid)
}

/// How many parents up the walk from a listener looks for the service's process. The
/// Server sits three below it: frankenphp, run-app's PowerShell, then WinSW.
#[cfg(any(windows, test))]
const ANCESTRY_LIMIT: usize = 16;

/// A running process's recorded parent id and its creation time, in 100 ns ticks.
#[cfg(any(windows, test))]
#[derive(Clone, Copy)]
struct Process {
    parent: u32,
    created: i64,
}

/// Whether `pid` is `ancestor` or one of its descendants.
///
/// A parent created after its child is a later process that Windows gave the dead parent's id,
/// so the walk stops there. Without that, another account's orphan whose dead parent's id is
/// the service's would read as the Server.
#[cfg(any(windows, test))]
fn descends_from(pid: u32, ancestor: u32, processes: &std::collections::HashMap<u32, Process>) -> bool {
    let mut current = pid;
    for _ in 0..ANCESTRY_LIMIT {
        if current == ancestor {
            return true;
        }
        let Some(child) = processes.get(&current) else { return false };
        if child.parent == 0 || child.parent == current {
            return false;
        }
        match processes.get(&child.parent) {
            Some(parent) if parent.created <= child.created => current = child.parent,
            _ => return false,
        }
    }

    false
}

/// The FrankenPHP an installed window's Server runs: `runtime\frankenphp\frankenphp.exe` in the
/// program folder, which holds the window at `deploy\windows\shell`. A window built in a
/// checkout has no such folder above it, and None trusts no program of its own account.
#[cfg(any(windows, test))]
fn installed_server_beside(window: &std::path::Path) -> Option<std::path::PathBuf> {
    let mut folders = window.ancestors().skip(1);
    for expected in ["shell", "windows", "deploy"] {
        let folder = folders.next()?;
        if !folder.file_name()?.to_string_lossy().eq_ignore_ascii_case(expected) {
            return None;
        }
    }

    Some(folders.next()?.join("runtime").join("frankenphp").join("frankenphp.exe"))
}

/// Whether two Windows paths name one file, as Windows compares them: in any case, with either
/// separator, and with or without the `\\?\` prefix of a long path.
#[cfg(any(windows, test))]
fn same_windows_path(a: &std::path::Path, b: &std::path::Path) -> bool {
    let plain = |path: &std::path::Path| {
        let text = path.to_string_lossy().replace('/', "\\").to_lowercase();
        text.strip_prefix("\\\\?\\").map(str::to_string).unwrap_or(text)
    };

    plain(a) == plain(b)
}

#[cfg(windows)]
mod win {
    use std::collections::HashMap;
    use std::ffi::c_void;

    use windows_sys::Wdk::System::SystemInformation::{NtQuerySystemInformation, SystemProcessInformation};
    use windows_sys::Win32::Foundation::{CloseHandle, ERROR_NOT_SUPPORTED, HANDLE, STATUS_INFO_LENGTH_MISMATCH};
    use windows_sys::Win32::NetworkManagement::IpHelper::{
        GetExtendedTcpTable, MIB_TCP6ROW_OWNER_PID, MIB_TCPROW_OWNER_PID, MIB_TCP_STATE_ESTAB, TCP_TABLE_CLASS,
        TCP_TABLE_OWNER_PID_CONNECTIONS, TCP_TABLE_OWNER_PID_LISTENER,
    };
    use windows_sys::Win32::Networking::WinSock::{AF_INET, AF_INET6};
    use windows_sys::Win32::Security::{EqualSid, GetTokenInformation, TokenUser, TOKEN_QUERY, TOKEN_USER};
    use windows_sys::Win32::System::Services::SERVICE_RUNNING;
    use windows_sys::Win32::System::Threading::{
        GetCurrentProcess, OpenProcess, OpenProcessToken, PROCESS_QUERY_LIMITED_INFORMATION,
    };

    use super::{descends_from, Process};

    /// 127.0.0.1 as the IPv4 table stores it, in network byte order.
    const LOOPBACK_V4: u32 = u32::from_ne_bytes([127, 0, 0, 1]);

    /// 127.0.0.1 mapped into IPv6, as the IPv6 table stores a connection a dual-stack socket took.
    const LOOPBACK_MAPPED: [u8; 16] = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0xFF, 0xFF, 127, 0, 0, 1];

    /// Whether every listener on `port` and the server side of the connection from `client_port`
    /// is the Server: a process under the service, or one of this window's own user that runs the
    /// install's own FrankenPHP. With `any_own_program` every process of this window's user is.
    pub fn serves(port: u16, client_port: u16, any_own_program: bool) -> bool {
        let Some(listeners) = owning_pids(port, None) else { return false };
        let Some(ends) = owning_pids(port, Some(client_port)) else { return false };
        if listeners.is_empty() || ends.is_empty() {
            return false;
        }

        let service = service_pid();
        let processes = processes();
        let own = user_sid_of(unsafe { GetCurrentProcess() });
        let installed = std::env::current_exe().ok().and_then(|window| super::installed_server_beside(&window));

        listeners.iter().chain(&ends).all(|&pid| {
            service.is_some_and(|service| descends_from(pid, service, &processes))
                || (own.as_ref().is_some_and(|own| process_runs_as(pid, own))
                    && (any_own_program
                        || installed.as_deref().is_some_and(|installed| {
                            program_of(pid).is_some_and(|program| super::same_windows_path(&program, installed))
                        })))
        })
    }

    /// The full path of a process's program, which any process of this account may read.
    fn program_of(pid: u32) -> Option<std::path::PathBuf> {
        use std::os::windows::ffi::OsStringExt;
        use windows_sys::Win32::System::Threading::{QueryFullProcessImageNameW, PROCESS_NAME_WIN32};

        unsafe {
            let process = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, 0, pid);
            if process.is_null() {
                return None;
            }
            let mut buffer = vec![0u16; 32 * 1024];
            let mut size = buffer.len() as u32;
            let read = QueryFullProcessImageNameW(process, PROCESS_NAME_WIN32, buffer.as_mut_ptr(), &mut size) != 0;
            CloseHandle(process);

            read.then(|| std::path::PathBuf::from(std::ffi::OsString::from_wide(&buffer[..size as usize])))
        }
    }

    /// The ports the service's processes listen on, whose rows any account may read.
    pub fn service_ports() -> Vec<u16> {
        let Some(service) = service_pid() else { return Vec::new() };
        let processes = processes();
        let mut ports: Vec<u16> = [AF_INET, AF_INET6]
            .into_iter()
            .flat_map(|family| listeners(u32::from(family), family == AF_INET))
            .filter(|&(_, pid)| descends_from(pid, service, &processes))
            .map(|(port, _)| port)
            .collect();
        ports.sort_unstable();
        ports.dedup();

        ports
    }

    /// The port and the owning process of every listener of one family.
    fn listeners(family: u32, v4: bool) -> Vec<(u16, u32)> {
        let Some(table) = tcp_table(family, TCP_TABLE_OWNER_PID_LISTENER) else { return Vec::new() };
        let count = u32::from_ne_bytes(table[0..4].try_into().unwrap_or_default()) as usize;
        let size = if v4 { std::mem::size_of::<MIB_TCPROW_OWNER_PID>() } else { std::mem::size_of::<MIB_TCP6ROW_OWNER_PID>() };

        table[4..]
            .chunks_exact(size)
            .take(count)
            .map(|bytes| unsafe {
                // SAFETY: each chunk is one row of the size the family has.
                if v4 {
                    let row: MIB_TCPROW_OWNER_PID = std::ptr::read_unaligned(bytes.as_ptr().cast());
                    (u16::from_be(row.dwLocalPort as u16), row.dwOwningPid)
                } else {
                    let row: MIB_TCP6ROW_OWNER_PID = std::ptr::read_unaligned(bytes.as_ptr().cast());
                    (u16::from_be(row.dwLocalPort as u16), row.dwOwningPid)
                }
            })
            .collect()
    }

    /// The owning process of every IPv4 and IPv6 listener on `port`, or with `client_port`, of
    /// the server side of the established connection from 127.0.0.1 on that port. None when a
    /// table could not be read, since a row in the unread table would go unseen.
    fn owning_pids(port: u16, client_port: Option<u16>) -> Option<Vec<u32>> {
        let class = if client_port.is_some() { TCP_TABLE_OWNER_PID_CONNECTIONS } else { TCP_TABLE_OWNER_PID_LISTENER };
        // The ports are in network byte order in the low 16 bits.
        let is = |field: u32, wanted: u16| u16::from_be(field as u16) == wanted;
        let mut pids = Vec::new();
        for family in [AF_INET, AF_INET6] {
            let table = tcp_table(u32::from(family), class)?;
            let count = u32::from_ne_bytes(table[0..4].try_into().unwrap_or_default()) as usize;
            let rows = &table[4..];
            for index in 0..count {
                let found = if family == AF_INET {
                    let size = std::mem::size_of::<MIB_TCPROW_OWNER_PID>();
                    let Some(bytes) = rows.get(index * size..(index + 1) * size) else { break };
                    let row: MIB_TCPROW_OWNER_PID = unsafe { std::ptr::read_unaligned(bytes.as_ptr().cast()) };
                    let end = client_port.map_or(true, |client| {
                        row.dwState == MIB_TCP_STATE_ESTAB as u32
                            && is(row.dwRemotePort, client)
                            && row.dwLocalAddr == LOOPBACK_V4
                            && row.dwRemoteAddr == LOOPBACK_V4
                    });
                    (is(row.dwLocalPort, port) && end).then_some(row.dwOwningPid)
                } else {
                    let size = std::mem::size_of::<MIB_TCP6ROW_OWNER_PID>();
                    let Some(bytes) = rows.get(index * size..(index + 1) * size) else { break };
                    let row: MIB_TCP6ROW_OWNER_PID = unsafe { std::ptr::read_unaligned(bytes.as_ptr().cast()) };
                    let end = client_port.map_or(true, |client| {
                        row.dwState == MIB_TCP_STATE_ESTAB as u32
                            && is(row.dwRemotePort, client)
                            && row.ucLocalAddr == LOOPBACK_MAPPED
                            && row.ucRemoteAddr == LOOPBACK_MAPPED
                    });
                    (is(row.dwLocalPort, port) && end).then_some(row.dwOwningPid)
                };
                pids.extend(found);
            }
        }

        Some(pids)
    }

    /// One TCP table, with the room the second call asks for after the first sizes it.
    /// A family the machine has no stack for answers an empty table, which lists no row.
    fn tcp_table(family: u32, class: TCP_TABLE_CLASS) -> Option<Vec<u8>> {
        let mut size = 0u32;
        unsafe { GetExtendedTcpTable(std::ptr::null_mut(), &mut size, 0, family, class, 0) };
        for _ in 0..3 {
            let mut buffer = vec![0u8; size as usize + 4096];
            size = buffer.len() as u32;
            let status = unsafe { GetExtendedTcpTable(buffer.as_mut_ptr().cast::<c_void>(), &mut size, 0, family, class, 0) };
            if status == 0 {
                return (buffer.len() >= 4).then_some(buffer);
            }
            if status == ERROR_NOT_SUPPORTED {
                return Some(vec![0u8; 4]);
            }
        }

        None
    }

    /// The process the service manager runs the `tabularr` service in, while it runs.
    fn service_pid() -> Option<u32> {
        let status = crate::shape::service_status(crate::shape::SERVICE_NAME).ok()?;

        (status.dwCurrentState == SERVICE_RUNNING && status.dwProcessId != 0).then_some(status.dwProcessId)
    }

    /// The head of each `SYSTEM_PROCESS_INFORMATION` entry, up to the parent's id.
    ///
    /// windows-sys hides the creation time and the parent in reserved fields, so this names
    /// them. The layout is ntdll's on both 32 and 64 bit, since each field has its C size.
    #[repr(C)]
    struct ProcessEntry {
        next_entry_offset: u32,
        number_of_threads: u32,
        working_set_private_size: i64,
        hard_fault_count: u32,
        number_of_threads_high_watermark: u32,
        cycle_time: u64,
        create_time: i64,
        user_time: i64,
        kernel_time: i64,
        image_name: [usize; 2],
        base_priority: i32,
        unique_process_id: usize,
        inherited_from_unique_process_id: usize,
    }

    /// Every running process with its parent and creation time, which any account may read.
    fn processes() -> HashMap<u32, Process> {
        let mut found = HashMap::new();
        let mut size = 1u32 << 20;
        for _ in 0..4 {
            // u64 elements keep the entries 8-byte aligned, as ntdll writes them.
            let mut buffer = vec![0u64; size as usize / 8 + 1];
            let length = (buffer.len() * 8) as u32;
            let mut needed = 0u32;
            let status = unsafe {
                NtQuerySystemInformation(SystemProcessInformation, buffer.as_mut_ptr().cast(), length, &mut needed)
            };
            if status == STATUS_INFO_LENGTH_MISMATCH {
                size = needed.saturating_add(64 * 1024);
                continue;
            }
            if status < 0 {
                return found;
            }

            let bytes = buffer.as_ptr().cast::<u8>();
            let entry_size = std::mem::size_of::<ProcessEntry>();
            let mut offset = 0usize;
            while offset + entry_size <= length as usize {
                let entry: ProcessEntry = unsafe { std::ptr::read_unaligned(bytes.add(offset).cast()) };
                found.insert(
                    entry.unique_process_id as u32,
                    Process { parent: entry.inherited_from_unique_process_id as u32, created: entry.create_time },
                );
                if entry.next_entry_offset == 0 {
                    break;
                }
                offset += entry.next_entry_offset as usize;
            }

            return found;
        }

        found
    }

    /// Whether the process runs as the account `own` names. A process this account may not
    /// open belongs to another account.
    fn process_runs_as(pid: u32, own: &[u8]) -> bool {
        unsafe {
            let process = OpenProcess(PROCESS_QUERY_LIMITED_INFORMATION, 0, pid);
            if process.is_null() {
                return false;
            }
            let theirs = user_sid_of(process);
            CloseHandle(process);

            theirs.is_some_and(|theirs| EqualSid(theirs.as_ptr().cast_mut().cast(), own.as_ptr().cast_mut().cast()) != 0)
        }
    }

    /// The token user of a process, as the bytes of its TOKEN_USER answer, whose SID they hold.
    fn user_sid_of(process: HANDLE) -> Option<Vec<u8>> {
        unsafe {
            let mut token: HANDLE = std::ptr::null_mut();
            if OpenProcessToken(process, TOKEN_QUERY, &mut token) == 0 {
                return None;
            }
            let mut needed = 0u32;
            GetTokenInformation(token, TokenUser, std::ptr::null_mut(), 0, &mut needed);
            let mut buffer = vec![0u8; needed as usize];
            let read = GetTokenInformation(token, TokenUser, buffer.as_mut_ptr().cast(), needed, &mut needed) != 0;
            CloseHandle(token);
            if !read {
                return None;
            }
            let user: TOKEN_USER = std::ptr::read_unaligned(buffer.as_ptr().cast());
            let length = windows_sys::Win32::Security::GetLengthSid(user.User.Sid) as usize;

            Some(std::slice::from_raw_parts(user.User.Sid.cast::<u8>(), length).to_vec())
        }
    }

    #[cfg(test)]
    mod tests {
        use super::*;

        /// The walk runs on the real process list, where this test's own parent was created first.
        #[test]
        fn this_process_descends_from_its_live_parent_in_the_real_process_list() {
            let processes = processes();
            let own = std::process::id();
            let parent = processes.get(&own).expect("this process is listed").parent;
            assert!(processes.contains_key(&parent), "the test runner's parent is alive");
            assert!(descends_from(own, parent, &processes));
            assert!(!descends_from(parent, own, &processes));
        }

        /// The real table lists a listener of this process with its port.
        #[test]
        fn a_listener_is_listed_with_its_port_and_process() {
            let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("a loopback port");
            let port = listener.local_addr().expect("its address").port();

            assert!(listeners(u32::from(AF_INET), true).contains(&(port, std::process::id())));
            drop(listener);
            assert!(!listeners(u32::from(AF_INET), true).contains(&(port, std::process::id())));
        }
    }
}

#[cfg(test)]
mod tests {
    use std::collections::HashMap;

    use super::*;

    const TABLE: &str = "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode
   0: 0100007F:1DFC 00000000:0000 0A 00000000:00000000 00:00000000 00000000   998        0 41201 1 0000000000000000 100 0 0 10 0
   1: 00000000:1DFC 00000000:0000 0A 00000000:00000000 00:00000000 00000000  1001        0 41202 1 0000000000000000 100 0 0 10 0
   2: 0100007F:1DFC 0100007F:A2B4 01 00000000:00000000 00:00000000 00000000  1000        0 41203 1 0000000000000000 20 4 30 10 -1
   3: 0100007F:0CEA 00000000:0000 0A 00000000:00000000 00:00000000 00000000     0        0 41204 1 0000000000000000 100 0 0 10 0
   4: 0100007F:A2B4 0100007F:1DFC 01 00000000:00000000 00:00000000 00000000  1002        0 41205 1 0000000000000000 20 4 30 10 -1
   5: 0100007F:1DFC 0100007F:A2B5 06 00000000:00000000 00:00000000 00000000  1003        0 0 3 0000000000000000
";

    #[test]
    fn each_listener_on_the_port_is_read_with_its_uid() {
        // 0x1DFC is 7676, and the established connection on row 2 is not a listener.
        assert_eq!(listening_uids(TABLE, 7676), vec![998, 1001]);
        assert_eq!(listening_uids(TABLE, 3306), vec![0]);
        assert!(listening_uids(TABLE, 8080).is_empty());
    }

    /// A program of this account on the port is found by the inode of its listening socket, and a
    /// connection, another account's listener, and a row with no inode are not.
    #[test]
    fn this_accounts_listener_on_the_port_is_found_by_its_inode() {
        assert_eq!(listening_inodes(TABLE, 7676, 1001), vec![41202]);
        assert_eq!(listening_inodes(TABLE, 7676, 998), vec![41201]);
        assert!(listening_inodes(TABLE, 7676, 1000).is_empty(), "an established connection is not a listener");
        assert!(listening_inodes(TABLE, 3306, 1001).is_empty(), "another account's listener was taken");
        assert!(listening_inodes("header
   0: 00000000:1DFC 00000000:0000 0A 0 0 0 1001", 7676, 1001).is_empty());
    }

    /// A Homebrew keg of Tabularr is a folder below `Cellar/tabularr`, in any Homebrew prefix, and
    /// a folder of a similar name or the data root is not one.
    #[test]
    fn a_homebrew_keg_of_tabularr_is_told_by_its_cellar_folder() {
        use std::path::Path;
        assert!(is_homebrew_keg(Path::new("/opt/homebrew/Cellar/tabularr/0.1.0.20490-beta/libexec")));
        assert!(is_homebrew_keg(Path::new("/Users/a/brew/Cellar/tabularr/0.2.0.21000-beta/libexec/runtime/frankenphp/frankenphp")));
        assert!(!is_homebrew_keg(Path::new("/opt/homebrew/Cellar/tabularr-tools/1.0/libexec")));
        assert!(!is_homebrew_keg(Path::new("/opt/homebrew/Cellar")));
        assert!(!is_homebrew_keg(Path::new("/Users/a/Library/Application Support/Tabularr/runtime/frankenphp/1-2.noindex/Tabularr.app/Contents/MacOS/frankenphp")));
    }

    #[test]
    fn a_descriptor_names_its_socket_by_inode_and_a_program_by_name_and_pid() {
        assert_eq!(socket_inode("socket:[41202]"), Some(41202));
        assert_eq!(socket_inode("pipe:[41202]"), None);
        assert_eq!(socket_inode("/home/lab/socket:[41202]"), None);
        assert_eq!(socket_inode("socket:[]"), None);
        assert_eq!(program_name("python3", 2829), "python3 (pid 2829)");
        assert_eq!(program_name("", 2829), "a program the system does not name (pid 2829)");
    }

    /// Only the package's FrankenPHP is a Tabularr runtime, also after an upgrade replaced its
    /// file, and a FrankenPHP the account copied to a folder of its own, even one shaped like the
    /// package's, is another program. So is a file of the account's own that its own mount
    /// namespace shows at the package's path, which `/proc/<pid>/exe` then names by that path,
    /// because the file that runs is not the package's.
    #[test]
    fn only_the_packages_frankenphp_is_a_tabularr_runtime() {
        let package = Some(FileIdentity { device: 2049, inode: 41, owner: 0 });
        let path = "/opt/tabularr/runtime/frankenphp/frankenphp";

        assert!(is_tabularr_runtime(path, package, package));
        assert!(is_tabularr_runtime("/opt/tabularr/runtime/frankenphp/frankenphp (deleted)", Some(FileIdentity { device: 2049, inode: 40, owner: 0 }), package));
        assert!(!is_tabularr_runtime(path, Some(FileIdentity { device: 2049, inode: 913, owner: 1000 }), package), "the account's file at the package's path");
        assert!(!is_tabularr_runtime(path, Some(FileIdentity { device: 2049, inode: 77, owner: 0 }), package), "another root file at the package's path");
        assert!(!is_tabularr_runtime("/opt/tabularr/runtime/frankenphp/frankenphp (deleted)", Some(FileIdentity { device: 2049, inode: 913, owner: 1000 }), package));
        assert!(!is_tabularr_runtime(path, None, package), "a program whose file cannot be read");
        assert!(!is_tabularr_runtime(path, package, None), "no package installed");
        for other in [
            "/home/lab/frankenphp",
            "/home/lab/opt/tabularr/runtime/frankenphp/frankenphp",
            "/usr/local/bin/frankenphp",
            "/opt/tabularr/runtime/frankenphp/frankenphp-old",
            "/usr/bin/python3.11",
            "",
        ] {
            assert!(!is_tabularr_runtime(other, package, package), "{other}");
        }
    }

    /// The real tables and this test's own process: a listener of this account is named by the
    /// program that holds it, and a port nobody holds names nobody.
    #[cfg(target_os = "linux")]
    #[test]
    fn this_accounts_program_on_the_port_is_named() {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("a loopback port");
        let port = listener.local_addr().expect("its address").port();
        let comm = std::fs::read_to_string("/proc/self/comm").expect("this test's name");

        assert_eq!(own_listeners(port), vec![PortHolder { named: program_name(comm.trim(), std::process::id()), tabularr: false }]);
        drop(listener);
        assert!(own_listeners(port).is_empty());
    }

    /// The Server is looked for only among the sockets of its own account.
    #[test]
    fn the_ports_of_one_account_are_its_listeners() {
        assert_eq!(ports_of(TABLE, 998), vec![7676]);
        assert_eq!(ports_of(TABLE, 0), vec![3306]);
        assert!(ports_of(TABLE, 1000).is_empty(), "an established connection is not a listener");
    }

    /// The claim code goes to the package's account alone, so a socket of this test's own account,
    /// which a developer's window shows as a page, is refused.
    #[cfg(target_os = "linux")]
    #[test]
    fn the_claim_code_is_not_sent_to_this_accounts_own_socket() {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("a loopback port");
        let port = listener.local_addr().expect("its address").port();
        let stream = TcpStream::connect(("127.0.0.1", port)).expect("a connection");

        assert!(serves_this_account(&stream));
        assert!(!serves(&stream), "the installed window trusted another program of its account");
        assert!(!serves_as_the_package(&stream));
    }

    #[test]
    fn an_ipv6_row_is_read_by_the_port_after_its_last_colon() {
        let table = "header\n   0: 00000000000000000000000000000000:1DFC 00000000000000000000000000000000:0000 0A 00000000:00000000 00:00000000 00000000   998 0 1 1\n";
        assert_eq!(listening_uids(table, 7676), vec![998]);
    }

    /// Row 2 is the server side of the connection from port 0xA2B4, row 4 is this window's own
    /// side of it, and row 5 is a closed connection on the next client port.
    #[test]
    fn the_server_side_of_this_connection_is_read_with_its_uid() {
        assert_eq!(server_end_uids(TABLE, 7676, 0xA2B4), vec![1000]);
        assert!(server_end_uids(TABLE, 7676, 0xA2B5).is_empty());
        assert!(server_end_uids(TABLE, 7676, 0xA2B6).is_empty());
    }

    /// A dual-stack listener's connection from 127.0.0.1 sits in `tcp6` with a mapped address.
    #[test]
    fn a_connection_a_dual_stack_socket_took_is_read_from_the_ipv6_table() {
        let table = "header\n   0: 0000000000000000FFFF00000100007F:1DFC 0000000000000000FFFF00000100007F:A2B4 01 00000000:00000000 00:00000000 00000000   998 0 1 1\n   1: 00000000000000000000000001000000:1DFC 00000000000000000000000001000000:A2B4 01 00000000:00000000 00:00000000 00000000   999 0 1 1\n";
        assert_eq!(server_end_uids(table, 7676, 0xA2B4), vec![998]);
    }

    /// An absent table is a kernel without that stack, and one that cannot be read refuses.
    #[test]
    fn an_absent_table_is_skipped_and_an_unreadable_one_refuses() {
        let folder = std::env::temp_dir().join(format!("tabularr-listener-tables-{}", std::process::id()));
        std::fs::create_dir_all(&folder).expect("a scratch folder");
        let table = folder.join("tcp");
        std::fs::write(&table, TABLE).expect("a table");
        let table = table.to_str().expect("a UTF-8 path").to_owned();
        let absent = folder.join("tcp6").to_str().expect("a UTF-8 path").to_owned();
        // A folder exists and cannot be read as a table.
        let unreadable = folder.to_str().expect("a UTF-8 path").to_owned();

        assert_eq!(linux_tables(&[&table, &absent]), Some(vec![TABLE.to_owned()]));
        assert_eq!(linux_tables(&[&table, &unreadable]), None);

        let _ = std::fs::remove_dir_all(&folder);
    }

    fn processes(list: &[(u32, u32, i64)]) -> HashMap<u32, Process> {
        list.iter().map(|&(pid, parent, created)| (pid, Process { parent, created })).collect()
    }

    #[test]
    fn a_listener_under_the_service_descends_from_it() {
        // WinSW 100, run-app's PowerShell 200, frankenphp 300, each started after its parent.
        let list = processes(&[(100, 4, 10), (200, 100, 20), (300, 200, 30)]);
        assert!(descends_from(300, 100, &list));
        assert!(descends_from(100, 100, &list));
        assert!(!descends_from(100, 300, &list));
    }

    /// Process 200 died and Windows gave its id to the service, created after the orphan 300.
    #[test]
    fn an_orphan_whose_dead_parents_id_was_reused_does_not_descend_from_the_new_holder() {
        let list = processes(&[(200, 4, 50), (300, 200, 30)]);
        assert!(!descends_from(300, 200, &list));
    }

    #[test]
    fn a_walk_stops_at_a_parent_that_is_gone() {
        let list = processes(&[(300, 200, 30)]);
        assert!(!descends_from(300, 100, &list));
        assert!(!descends_from(999, 100, &list));
    }

    /// The real tables: a connection to a port this account listens on is a developer's Server, and
    /// once the listener has gone the same connection is not.
    #[cfg(any(windows, target_os = "linux"))]
    #[test]
    fn a_connection_to_this_accounts_port_is_trusted_until_its_listener_closes() {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("a loopback port");
        let port = listener.local_addr().expect("its address").port();
        let stream = TcpStream::connect(("127.0.0.1", port)).expect("a connection");
        assert!(serves_this_account(&stream));

        let (accepted, _) = listener.accept().expect("the connection is accepted");
        assert!(serves_this_account(&stream));

        drop(listener);
        assert!(!serves_this_account(&stream), "a connection whose listener has closed is not the Server's");
        drop(accepted);
    }

    /// The real tables: another program of this account on the port, here this test, is not the
    /// installed Server, which an installed window alone trusts.
    #[cfg(any(windows, target_os = "linux"))]
    #[test]
    fn another_program_of_this_account_is_not_the_installed_server() {
        let listener = std::net::TcpListener::bind("127.0.0.1:0").expect("a loopback port");
        let port = listener.local_addr().expect("its address").port();
        let stream = TcpStream::connect(("127.0.0.1", port)).expect("a connection");
        let (accepted, _) = listener.accept().expect("the connection is accepted");

        assert!(!serves(&stream), "a program of this account that is not the Server was trusted");
        drop(accepted);
    }

    #[cfg(windows)]
    #[test]
    fn the_installed_server_is_the_frankenphp_of_the_windows_own_program_folder() {
        let window = std::path::Path::new(r"C:\Program Files\Tabularr\deploy\windows\shell\TabularrShell.exe");
        let server = installed_server_beside(window).expect("an installed window");
        assert!(same_windows_path(&server, std::path::Path::new(r"c:/program files/tabularr/runtime/frankenphp/frankenphp.exe")));
        assert!(same_windows_path(&server, std::path::Path::new(r"\\?\C:\Program Files\Tabularr\runtime\frankenphp\frankenphp.exe")));
        assert!(!same_windows_path(&server, std::path::Path::new(r"C:\Program Files\Tabularr\runtime\php\php.exe")));
        assert!(!same_windows_path(&server, std::path::Path::new(r"C:\Users\me\frankenphp.exe")));
        assert!(installed_server_beside(std::path::Path::new(r"C:\src\tabularr\desktop\target\debug\TabularrShell.exe")).is_none());
        assert!(installed_server_beside(std::path::Path::new(r"C:\x\deploy\linux\shell\TabularrShell.exe")).is_none());
    }

    #[test]
    fn the_linux_server_user_is_the_one_the_unit_names() {
        let unit = include_str!("../../deploy/linux/tabularr.service");
        assert!(unit.contains(&format!("User={LINUX_SERVER_USER}\n")));
    }

    /// `struct socket_fdinfo`, as `proc_pidfdinfo` filled it on macOS 27 for arm64 on 2026-12-03:
    /// the Server's listeners on 127.0.0.1:7676 and [::1]:7676, a connection from port 56143 to
    /// 127.0.0.1:7676, and the Server's side of it. Each record is a line naming it and a line of
    /// hex. `review-desktop-mac-2026-12-03/rig/dump.c` in the private notes wrote it.
    const MAC_SOCKETS: &str = include_str!("listener_macos_sockets.txt");

    fn mac_sockets() -> Vec<(String, Option<MacTcpSocket>)> {
        let lines: Vec<&str> = MAC_SOCKETS.lines().filter(|line| !line.starts_with('#')).collect();
        lines
            .chunks(2)
            .map(|pair| {
                let bytes: Vec<u8> = (0..pair[1].len()).step_by(2).map(|at| u8::from_str_radix(&pair[1][at..at + 2], 16).expect("hex")).collect();
                (pair[0].to_string(), mac_tcp_socket(&bytes))
            })
            .collect()
    }

    #[test]
    fn a_socket_is_read_from_the_kernels_description_of_it() {
        let read: Vec<Option<MacTcpSocket>> = mac_sockets().into_iter().map(|(_, socket)| socket).collect();
        let socket = |state: i32, local: &str, remote: &str| {
            Some(MacTcpSocket { state, local: local.parse().expect("an address"), remote: remote.parse().expect("an address") })
        };
        assert_eq!(
            read,
            vec![
                socket(1, "127.0.0.1:7676", "0.0.0.0:0"),
                socket(1, "[::1]:7676", "[::]:0"),
                socket(4, "127.0.0.1:56143", "127.0.0.1:7676"),
                socket(4, "127.0.0.1:7676", "127.0.0.1:56143"),
            ]
        );
    }

    /// The captured sockets, with the Server's own sockets held by process 100 and the client's by 200.
    fn mac_sockets_with_pids() -> Vec<(i32, MacTcpSocket)> {
        mac_sockets()
            .into_iter()
            .filter_map(|(_, socket)| socket)
            .map(|socket| (if socket.local.port() == 7676 { 100 } else { 200 }, socket))
            .collect()
    }

    #[test]
    fn this_accounts_listener_and_server_side_serve_each_connection() {
        let sockets = mac_sockets_with_pids();
        let any = |_: i32| true;
        assert!(sockets_serve(&sockets, 7676, 56143, &any));
        assert!(!sockets_serve(&sockets, 7676, 56144, &any));
        assert!(!sockets_serve(&sockets, 7677, 56143, &any));
    }

    #[test]
    fn a_listener_or_server_side_another_program_of_this_account_holds_is_refused() {
        let sockets = mac_sockets_with_pids();
        assert!(sockets_serve(&sockets, 7676, 56143, &|pid| pid == 100));
        assert!(!sockets_serve(&sockets, 7676, 56143, &|pid| pid != 100), "another program's sockets were trusted");

        let mut another_listener = sockets.clone();
        another_listener.push((300, MacTcpSocket { state: socket_fdinfo::TSI_S_LISTEN, local: "0.0.0.0:7676".parse().unwrap(), remote: "0.0.0.0:0".parse().unwrap() }));
        assert!(!sockets_serve(&another_listener, 7676, 56143, &|pid| pid == 100), "a listener beside the Server's was not seen");
    }

    #[test]
    fn a_connection_another_account_accepted_is_refused() {
        // macOS lists no other account's process, so only this side of the connection shows.
        let sockets = mac_sockets_with_pids();
        let any = |_: i32| true;
        let client_only: Vec<(i32, MacTcpSocket)> = sockets.iter().copied().filter(|(_, socket)| socket.local.port() != 7676).collect();
        assert!(!sockets_serve(&client_only, 7676, 56143, &any));
        let no_listener: Vec<(i32, MacTcpSocket)> =
            sockets.iter().copied().filter(|(_, socket)| socket.state != socket_fdinfo::TSI_S_LISTEN).collect();
        assert!(!sockets_serve(&no_listener, 7676, 56143, &any));
        assert!(!sockets_serve(&[], 7676, 56143, &any));
    }

    #[test]
    fn a_short_answer_or_another_kind_of_socket_is_no_tcp_socket() {
        let (_, bytes) = MAC_SOCKETS.lines().filter(|line| !line.starts_with('#')).nth(1).map(|hex| ((), hex)).expect("a record");
        let mut info: Vec<u8> = (0..bytes.len()).step_by(2).map(|at| u8::from_str_radix(&bytes[at..at + 2], 16).expect("hex")).collect();
        assert!(mac_tcp_socket(&info[..socket_fdinfo::SIZE - 1]).is_none());
        info[socket_fdinfo::KIND] = 1;
        assert!(mac_tcp_socket(&info).is_none());
    }
}
