// Copyright 2019-2023 Tauri Programme within The Commons Conservancy
// SPDX-License-Identifier: Apache-2.0
// SPDX-License-Identifier: MIT

#[cfg(feature = "semver")]
use crate::semver_compat::semver_compat_string;

use std::sync::Mutex;

use crate::{SingleInstanceCallback, manage_instance_lock};
use tauri::{
    AppHandle, Manager, Resource, Runtime,
    plugin::{self, TauriPlugin},
};
use zbus::{blocking::Connection, interface, names::WellKnownName};

/// The D-Bus error a running process of an older build answers for a method it does not have.
const UNKNOWN_METHOD: &str = "org.freedesktop.DBus.Error.UnknownMethod";

/// The activation token a later launch carried, kept until the app asks for it.
///
/// The running process raises its window with it, because KWin and other window managers that
/// prevent focus stealing refuse to raise a window for a request that carries no fresh user time,
/// and only the launch that the person started has one. See [`crate::activation_token`].
#[derive(Default)]
pub(crate) struct LaterLaunchActivation(Mutex<Option<String>>);

/// The activation token this process was started with, read from its environment.
///
/// `XDG_ACTIVATION_TOKEN` is the Wayland token a launcher hands the program it starts, and
/// `DESKTOP_STARTUP_ID` is the X11 startup notification ID, which carries the time of the click
/// after `_TIME`. GTK takes both out of the environment when it opens its display, before the
/// plugin's setup runs, so [`init`] reads them as the app is built.
pub fn launch_activation_token(read: impl Fn(&str) -> Option<String>) -> Option<String> {
    ["XDG_ACTIVATION_TOKEN", "DESKTOP_STARTUP_ID"]
        .into_iter()
        .filter_map(read)
        .find(|token| !token.trim().is_empty())
}

/// Keeps the token a later launch carried for [`crate::activation_token`], replacing any earlier
/// one, or forgets the earlier one when this launch carried none.
fn keep_activation_token<R: Runtime>(app: &AppHandle<R>, token: String) {
    if let Some(kept) = app.try_state::<LaterLaunchActivation>() {
        if let Ok(mut kept) = kept.0.lock() {
            *kept = Some(token).filter(|token| !token.is_empty());
        }
    }
}

pub(crate) fn take_activation_token<R: Runtime, M: Manager<R>>(manager: &M) -> Option<String> {
    manager
        .try_state::<LaterLaunchActivation>()
        .and_then(|kept| kept.0.lock().ok().and_then(|mut kept| kept.take()))
}

/// Owns the D-Bus name, released when the app exits (see [`crate::destroy`]).
struct InstanceLock {
    connection: Connection,
    name: String,
}

impl Resource for InstanceLock {}

impl Drop for InstanceLock {
    fn drop(&mut self) {
        if let Ok(name) = WellKnownName::try_from(self.name.as_str()) {
            let _ = self.connection.release_name(name);
        }
    }
}

struct SingleInstanceDBus<R: Runtime> {
    callback: Box<SingleInstanceCallback<R>>,
    app_handle: AppHandle<R>,
}

#[interface(name = "org.SingleInstance.DBus")]
impl<R: Runtime> SingleInstanceDBus<R> {
    fn execute_callback(&mut self, argv: Vec<String>, cwd: String) {
        keep_activation_token(&self.app_handle, String::new());
        (self.callback)(&self.app_handle, argv, cwd);
    }

    /// The same as `ExecuteCallback`, with the activation token the later launch carried, or an
    /// empty one. A launch of an older build calls `ExecuteCallback`, and a launch of this build
    /// that finds an older build running falls back to it.
    fn execute_callback_with_activation(&mut self, argv: Vec<String>, cwd: String, token: String) {
        keep_activation_token(&self.app_handle, token);
        (self.callback)(&self.app_handle, argv, cwd);
    }
}

pub fn init<R: Runtime>(
    callback: Box<SingleInstanceCallback<R>>,
    dbus_id: Option<String>,
) -> TauriPlugin<R> {
    let token = launch_activation_token(|name| std::env::var(name).ok()).unwrap_or_default();

    plugin::Builder::new("single-instance")
        .setup(move |app, _api| {
            app.manage(LaterLaunchActivation::default());
            let mut dbus_name = dbus_id.unwrap_or_else(|| app.config().identifier.clone());
            dbus_name.push_str(".SingleInstance");

            #[cfg(feature = "semver")]
            {
                dbus_name.push('_');
                dbus_name.push_str(semver_compat_string(&app.package_info().version).as_str());
            }

            let mut dbus_path = dbus_name.replace('.', "/").replace('-', "_");
            if !dbus_path.starts_with('/') {
                dbus_path = format!("/{dbus_path}");
            }

            let single_instance_dbus = SingleInstanceDBus {
                callback,
                app_handle: app.clone(),
            };

            let builder = match zbus::blocking::connection::Builder::session() {
                Ok(builder) => builder,
                Err(error) => {
                    tracing::warn!(
                        "single-instance: invalid D-Bus session address, launching normally: {error}"
                    );
                    return Ok(());
                }
            };

            match builder
                .name(dbus_name.as_str())?
                .replace_existing_names(false)
                .allow_name_replacements(false)
                .serve_at(dbus_path.as_str(), single_instance_dbus)?
                .build()
            {
                Ok(connection) => {
                    manage_instance_lock(
                        app,
                        InstanceLock {
                            connection,
                            name: dbus_name,
                        },
                    );
                }
                Err(zbus::Error::NameTaken) => {
                    let connection = Connection::session()?;
                    let argv = std::env::args_os()
                        .map(|arg| arg.to_string_lossy().into_owned())
                        .collect::<Vec<String>>();
                    let cwd = std::env::current_dir()
                        .unwrap_or_default()
                        .to_string_lossy()
                        .into_owned();
                    let call = |method: &str, body: &(Vec<String>, String, String)| {
                        if method == "ExecuteCallback" {
                            connection.call_method(
                                Some(dbus_name.as_str()),
                                dbus_path.as_str(),
                                Some("org.SingleInstance.DBus"),
                                method,
                                &(&body.0, &body.1),
                            )
                        } else {
                            connection.call_method(
                                Some(dbus_name.as_str()),
                                dbus_path.as_str(),
                                Some("org.SingleInstance.DBus"),
                                method,
                                body,
                            )
                        }
                    };
                    let body = (argv, cwd, token.clone());
                    let answer = match call("ExecuteCallbackWithActivation", &body) {
                        Err(zbus::Error::MethodError(name, _, _))
                            if name.as_str() == UNKNOWN_METHOD =>
                        {
                            call("ExecuteCallback", &body)
                        }
                        answer => answer,
                    };
                    answer.map_err(|error| {
                        format!("failed to forward arguments to the running instance: {error}")
                    })?;
                    // Exit successfully only after the primary accepted the arguments.
                    app.cleanup_before_exit();
                    std::process::exit(0);
                }
                Err(error) => {
                    // Without a session bus there is no way to find other instances.
                    tracing::warn!(
                        "single-instance: D-Bus session bus unavailable, launching normally: {error}"
                    );
                    return Ok(());
                }
            }

            Ok(())
        })
        .build()
}

#[cfg(test)]
mod tests {
    use super::launch_activation_token;

    fn env<'a>(vars: &'a [(&'a str, &'a str)]) -> impl Fn(&str) -> Option<String> + 'a {
        move |name| vars.iter().find(|(key, _)| *key == name).map(|(_, value)| value.to_string())
    }

    #[test]
    fn the_wayland_token_comes_before_the_x11_startup_id() {
        let vars = [("DESKTOP_STARTUP_ID", "host;1;0;7_TIME5"), ("XDG_ACTIVATION_TOKEN", "token-1")];

        assert_eq!(launch_activation_token(env(&vars)).as_deref(), Some("token-1"));
    }

    #[test]
    fn an_empty_variable_carries_no_token() {
        let vars = [("XDG_ACTIVATION_TOKEN", " "), ("DESKTOP_STARTUP_ID", "host;1;0;7_TIME5")];

        assert_eq!(launch_activation_token(env(&vars)).as_deref(), Some("host;1;0;7_TIME5"));
        assert_eq!(launch_activation_token(env(&[("DESKTOP_STARTUP_ID", "")])), None);
        assert_eq!(launch_activation_token(env(&[])), None);
    }
}
