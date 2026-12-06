//! Whether a program of this account on a Mac is Tabularr's Server, told by its code signature.
//!
//! Every folder a Mac Server runs from is one the signed-in account can write: Homebrew's
//! `/opt/homebrew/Cellar`, which Homebrew makes the account's own, and the data root and the
//! servers folder in the home folder. So the folder a program runs from tells nothing, and any
//! program of the account could put a stand-in there while the Server is stopped. What the account
//! cannot make is a signature that Apple's Developer ID certificate authority issued to Tabularr's
//! team, so the window trusts a program only when the system says its running code carries that
//! signature, through the Security framework's code-signing calls for its process.
//!
//! The Team ID is the one this window's own signature carries, which the release's Mac app shares
//! with its Server, because the build signs both with the one certificate. It is never written in
//! the source. A development build carries no Developer ID signature, so it trusts no Server unless
//! it was built with the Team ID in `TABULARR_DEV_TEAM_ID`, and then only a Server signed by that
//! team. A developer's `--port=N` window trusts every program of the account instead, as on every
//! system, so a checkout's server needs no signature.

/// The variable a development build reads the Team ID from when it is compiled. Only the
/// compiler reads it, so nothing a program does while the window runs changes whom it trusts.
#[cfg(target_os = "macos")]
const DEVELOPMENT_TEAM: Option<&str> = option_env!("TABULARR_DEV_TEAM_ID");

/// Whether `text` is a Team ID, ten capital letters and digits, as Apple issues them.
#[cfg(any(target_os = "macos", test))]
fn is_team_id(text: &str) -> bool {
    text.len() == 10 && text.bytes().all(|byte| byte.is_ascii_uppercase() || byte.is_ascii_digit())
}

/// The code requirement a Developer ID signature of `team` meets, or None when `team` is not a
/// Team ID, so nothing else can reach the requirement's text.
///
/// It is Apple's own requirement for a Developer ID program: the chain ends at Apple's root, the
/// certificate above the signer's is the Developer ID certificate authority, the signer's
/// certificate is a Developer ID Application one, and its organizational unit is the team.
#[cfg(any(target_os = "macos", test))]
fn requirement_for(team: &str) -> Option<String> {
    is_team_id(team).then(|| {
        format!(
            "anchor apple generic and certificate 1[field.1.2.840.113635.100.6.2.6] exists \
             and certificate leaf[field.1.2.840.113635.100.6.1.13] exists \
             and certificate leaf[subject.OU] = \"{team}\""
        )
    })
}

/// The team this window trusts a Server by: the one its own Developer ID signature carries, or
/// for a development build without one, the team it was built with, or None, which trusts no
/// Server.
#[cfg(any(target_os = "macos", test))]
fn trusted_team(own: Option<String>, built_with: Option<&str>) -> Option<String> {
    own.filter(|team| is_team_id(team)).or_else(|| built_with.filter(|team| is_team_id(team)).map(String::from))
}

/// The team this window trusts a Server by, read once for the life of the process.
#[cfg(target_os = "macos")]
pub fn trusted() -> Option<&'static str> {
    static TEAM: std::sync::OnceLock<Option<String>> = std::sync::OnceLock::new();

    TEAM.get_or_init(|| trusted_team(mac::own_team(), DEVELOPMENT_TEAM)).as_deref()
}

/// Whether the running code of process `pid` carries a Developer ID signature of `team`.
#[cfg(target_os = "macos")]
pub fn is_signed_by(pid: i32, team: &str) -> bool {
    requirement_for(team).is_some_and(|requirement| mac::satisfies(Some(pid), &requirement))
}

#[cfg(target_os = "macos")]
mod mac {
    use std::ffi::{c_char, c_void};

    type CFTypeRef = *const c_void;
    type OSStatus = i32;

    /// `kCFStringEncodingUTF8`.
    const UTF8: u32 = 0x0800_0100;
    /// `kCFNumberSInt32Type`.
    const SINT32: isize = 3;
    /// `kSecCSSigningInformation`, which adds the certificates and the Team ID to what
    /// `SecCodeCopySigningInformation` returns.
    const SIGNING_INFORMATION: u32 = 1 << 1;
    /// `kSecCSStrictValidate`, which refuses a program file that holds anything its signature does
    /// not cover, such as bytes after the signature, as `codesign --verify` does. Without it the
    /// check passes such a file, because its signed code is unchanged.
    const STRICT_VALIDATE: u32 = 1 << 4;

    /// `CFDictionaryKeyCallBacks` and `CFDictionaryValueCallBacks`, whose address alone is used.
    #[repr(C)]
    struct CallBacks {
        _opaque: [u8; 0],
    }

    #[link(name = "CoreFoundation", kind = "framework")]
    extern "C" {
        static kCFTypeDictionaryKeyCallBacks: CallBacks;
        static kCFTypeDictionaryValueCallBacks: CallBacks;
        fn CFStringCreateWithBytes(allocator: CFTypeRef, bytes: *const u8, length: isize, encoding: u32, external: u8) -> CFTypeRef;
        fn CFNumberCreate(allocator: CFTypeRef, kind: isize, value: *const c_void) -> CFTypeRef;
        fn CFDictionaryCreate(
            allocator: CFTypeRef,
            keys: *const CFTypeRef,
            values: *const CFTypeRef,
            count: isize,
            key_callbacks: *const CallBacks,
            value_callbacks: *const CallBacks,
        ) -> CFTypeRef;
        fn CFDictionaryGetValue(dictionary: CFTypeRef, key: CFTypeRef) -> CFTypeRef;
        fn CFGetTypeID(object: CFTypeRef) -> usize;
        fn CFStringGetTypeID() -> usize;
        fn CFStringGetCString(string: CFTypeRef, buffer: *mut c_char, size: isize, encoding: u32) -> u8;
        fn CFRelease(object: CFTypeRef);
    }

    #[link(name = "Security", kind = "framework")]
    extern "C" {
        static kSecGuestAttributePid: CFTypeRef;
        static kSecCodeInfoTeamIdentifier: CFTypeRef;
        fn SecCodeCopySelf(flags: u32, code: *mut CFTypeRef) -> OSStatus;
        fn SecCodeCopyGuestWithAttributes(host: CFTypeRef, attributes: CFTypeRef, flags: u32, guest: *mut CFTypeRef) -> OSStatus;
        fn SecCodeCopyStaticCode(code: CFTypeRef, flags: u32, static_code: *mut CFTypeRef) -> OSStatus;
        fn SecCodeCopySigningInformation(code: CFTypeRef, flags: u32, information: *mut CFTypeRef) -> OSStatus;
        fn SecRequirementCreateWithString(text: CFTypeRef, flags: u32, requirement: *mut CFTypeRef) -> OSStatus;
        fn SecCodeCheckValidity(code: CFTypeRef, flags: u32, requirement: CFTypeRef) -> OSStatus;
    }

    /// A Core Foundation object this module made or copied, released when it is dropped.
    struct Owned(CFTypeRef);

    impl Owned {
        /// The object a call returned with a +1 count, or None for a null one.
        fn new(object: CFTypeRef) -> Option<Self> {
            (!object.is_null()).then_some(Self(object))
        }
    }

    impl Drop for Owned {
        fn drop(&mut self) {
            // SAFETY: the object was made or copied here, and this is its one release.
            unsafe { CFRelease(self.0) }
        }
    }

    fn string(text: &str) -> Option<Owned> {
        let length = isize::try_from(text.len()).ok()?;
        // SAFETY: the bytes are valid UTF-8 for `length` bytes, which the call copies.
        Owned::new(unsafe { CFStringCreateWithBytes(std::ptr::null(), text.as_ptr(), length, UTF8, 0) })
    }

    /// The running code of process `pid`, or of this process for None.
    fn code(pid: Option<i32>) -> Option<Owned> {
        let mut code: CFTypeRef = std::ptr::null();
        let Some(pid) = pid else {
            // SAFETY: the call writes one object into `code` when it succeeds.
            return (unsafe { SecCodeCopySelf(0, &mut code) } == 0).then(|| Owned::new(code)).flatten();
        };
        // SAFETY: `pid` is read for the length of the call, which copies it.
        let number = Owned::new(unsafe { CFNumberCreate(std::ptr::null(), SINT32, std::ptr::from_ref(&pid).cast()) })?;
        // SAFETY: one key and one value, both live Core Foundation objects, which the dictionary
        // retains with the standard callbacks.
        let attributes = Owned::new(unsafe {
            CFDictionaryCreate(
                std::ptr::null(),
                &kSecGuestAttributePid,
                &number.0,
                1,
                &kCFTypeDictionaryKeyCallBacks,
                &kCFTypeDictionaryValueCallBacks,
            )
        })?;
        // SAFETY: a null host asks the system for the process the attributes name.
        let found = unsafe { SecCodeCopyGuestWithAttributes(std::ptr::null(), attributes.0, 0, &mut code) };

        (found == 0).then(|| Owned::new(code)).flatten()
    }

    /// Whether the running code of `pid`, or of this process for None, is valid now and meets
    /// `requirement`. Any failure to ask is a no.
    pub fn satisfies(pid: Option<i32>, requirement: &str) -> bool {
        let (Some(code), Some(text)) = (code(pid), string(requirement)) else { return false };
        let mut compiled: CFTypeRef = std::ptr::null();
        // SAFETY: `text` is a live string, and the call writes one object into `compiled`.
        if unsafe { SecRequirementCreateWithString(text.0, 0, &mut compiled) } != 0 {
            return false;
        }
        let Some(compiled) = Owned::new(compiled) else { return false };

        // SAFETY: both are live objects. The check asks the kernel whether the process's code is
        // still valid as it runs, validates its file strictly, and checks the signature against
        // the requirement.
        unsafe { SecCodeCheckValidity(code.0, STRICT_VALIDATE, compiled.0) == 0 }
    }

    /// The Team ID of this process's own Developer ID signature, or None for a program signed ad
    /// hoc or not at all, whose signature names no team, or for one whose signature does not hold.
    pub fn own_team() -> Option<String> {
        let code = code(None)?;
        let mut static_code: CFTypeRef = std::ptr::null();
        // SAFETY: `code` is live, and the call writes one object into `static_code`.
        if unsafe { SecCodeCopyStaticCode(code.0, 0, &mut static_code) } != 0 {
            return None;
        }
        let static_code = Owned::new(static_code)?;
        let mut information: CFTypeRef = std::ptr::null();
        // SAFETY: as above.
        if unsafe { SecCodeCopySigningInformation(static_code.0, SIGNING_INFORMATION, &mut information) } != 0 {
            return None;
        }
        let information = Owned::new(information)?;
        // SAFETY: the dictionary is live, and the value it returns is not ours to release.
        let team = unsafe { CFDictionaryGetValue(information.0, kSecCodeInfoTeamIdentifier) };
        // SAFETY: `team` is checked to be a string before it is read as one.
        if team.is_null() || unsafe { CFGetTypeID(team) != CFStringGetTypeID() } {
            return None;
        }
        let mut buffer = [0 as c_char; 32];
        // SAFETY: the buffer holds 32 bytes, and the call writes no more, its NUL included.
        if unsafe { CFStringGetCString(team, buffer.as_mut_ptr(), buffer.len() as isize, UTF8) } == 0 {
            return None;
        }
        // SAFETY: the call wrote a NUL-terminated string into the buffer.
        let team = unsafe { std::ffi::CStr::from_ptr(buffer.as_ptr()) }.to_str().ok()?.to_string();

        // A Team ID in the signing information is taken only once the signature that carries it
        // holds, because a certificate made by anyone may name any team.
        super::requirement_for(&team).filter(|requirement| satisfies(None, requirement)).map(|_| team)
    }
}

#[cfg(test)]
mod tests {
    use super::*;

    #[test]
    fn a_team_id_is_ten_capital_letters_and_digits() {
        assert!(is_team_id("AB12CD34EF"));
        for not_one in ["", "AB12CD34E", "AB12CD34EFG", "ab12cd34ef", "AB12CD34E\"", "AB12 CD34E", "ÄB12CD34EF"] {
            assert!(!is_team_id(not_one), "{not_one}");
        }
    }

    /// The requirement is Apple's for a Developer ID Application signature of the team, and a
    /// text that is not a Team ID never reaches it, so it cannot widen what is trusted.
    #[test]
    fn the_server_must_carry_a_developer_id_signature_of_the_team() {
        assert_eq!(
            requirement_for("AB12CD34EF").as_deref(),
            Some(
                "anchor apple generic and certificate 1[field.1.2.840.113635.100.6.2.6] exists \
                 and certificate leaf[field.1.2.840.113635.100.6.1.13] exists \
                 and certificate leaf[subject.OU] = \"AB12CD34EF\""
            )
        );
        assert_eq!(requirement_for("AB12CD34EF\" or anchor apple generic and \"x\" = \"x"), None);
        assert_eq!(requirement_for(""), None);
    }

    /// The window's own team decides, a development build falls back to the team it was built
    /// with, and a window with neither trusts no Server.
    #[test]
    fn the_trusted_team_is_the_windows_own_or_the_one_a_development_build_was_built_with() {
        assert_eq!(trusted_team(Some("AB12CD34EF".into()), Some("ZZ99ZZ99ZZ")).as_deref(), Some("AB12CD34EF"));
        assert_eq!(trusted_team(None, Some("ZZ99ZZ99ZZ")).as_deref(), Some("ZZ99ZZ99ZZ"));
        assert_eq!(trusted_team(None, None), None);
        assert_eq!(trusted_team(None, Some("not a team")), None);
        assert_eq!(trusted_team(Some("not a team".into()), None), None);
    }

    /// The test's own program, which the linker signs ad hoc, names no team, and the system says
    /// it carries no Developer ID signature of any team, also of one a development build names.
    #[cfg(target_os = "macos")]
    #[test]
    fn a_program_signed_ad_hoc_carries_no_team() {
        let me = i32::try_from(std::process::id()).expect("a process id");

        assert_eq!(mac::own_team(), None);
        assert!(!is_signed_by(me, "AB12CD34EF"));
        assert!(!is_signed_by(me, "not a team"));
    }

    /// Keeps a copy of this test program running while another test checks its signature.
    #[cfg(target_os = "macos")]
    #[test]
    #[ignore = "a copy of the test program runs it so another test can check that copy's signature"]
    fn waits_for_a_signature_check() {
        std::thread::sleep(std::time::Duration::from_secs(30));
    }

    /// A running program whose file carries bytes after its signature is not valid, as
    /// `codesign --verify` refuses its file, while an unchanged copy of the same program is. The
    /// test program, which the linker signs ad hoc, stands in for a signed Server, and the
    /// requirement `always` leaves the validity of its signature as the only thing checked.
    #[cfg(target_os = "macos")]
    #[test]
    fn a_program_with_bytes_after_its_signature_is_refused() {
        use std::os::unix::fs::PermissionsExt;

        let folder = std::env::temp_dir().join(format!("signature-test-{}", std::process::id()));
        std::fs::create_dir_all(&folder).expect("a test folder");
        let program = std::fs::read(std::env::current_exe().expect("the test program")).expect("its bytes");
        let unchanged = folder.join("unchanged");
        let grown = folder.join("grown");
        std::fs::write(&unchanged, &program).expect("the unchanged copy");
        std::fs::write(&grown, [program.as_slice(), b"bytes after the signature"].concat()).expect("the grown copy");
        for file in [&unchanged, &grown] {
            std::fs::set_permissions(file, std::fs::Permissions::from_mode(0o755)).expect("an executable copy");
        }
        let valid = |file: &std::path::Path| {
            let mut child = std::process::Command::new(file)
                .args(["--ignored", "--exact", "signature::tests::waits_for_a_signature_check"])
                .stdout(std::process::Stdio::null())
                .spawn()
                .expect("the copy runs");
            std::thread::sleep(std::time::Duration::from_millis(500));
            let pid = i32::try_from(child.id()).expect("a process id");
            let running = child.try_wait().expect("the copy's state").is_none();
            let valid = mac::satisfies(Some(pid), "always");
            let _ = child.kill();
            let _ = child.wait();
            (running, valid)
        };

        let (unchanged_valid, grown_valid) = (valid(&unchanged), valid(&grown));
        let _ = std::fs::remove_dir_all(&folder);

        assert_eq!(unchanged_valid, (true, true), "an unchanged copy runs and is valid");
        assert_eq!(grown_valid, (true, false), "a copy with bytes after its signature runs and is not valid");
    }
}
