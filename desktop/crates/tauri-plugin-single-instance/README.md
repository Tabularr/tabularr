# Tabularr's copy of tauri-plugin-single-instance 2.5.5

This folder is tauri-plugin-single-instance 2.5.5 from crates.io, the release made for Tauri 2.12,
which `desktop/Cargo.toml` uses in place of the published crate through `[patch.crates-io]`. Only
`src/platform_impl/windows.rs` differs, in two ways:

- A later launch sends its working folder and its arguments as fields, each its length in bytes
  followed by its UTF-8 text, under the message tag 1543, and the running process reads the message's
  own byte count. The published 2.5.5 sends them split by NUL under the same tag, which this copy does
  not read, because every launch it answers is a Tabularr build. It still reads the "|"-joined text of
  tag 1542 that 2.4.3 and older builds send, where an argument that holds "|", as a URL can, arrives
  split.
- A later launch that finds the plugin's mutex waits up to 10 seconds for the running process's hidden
  window before it hands its launch on. The published 2.5.5 waits 1 second and then ends with the
  launch lost. If the running process ends meanwhile, the launch takes the mutex and is the first, and
  if it keeps the mutex without the window, the launch ends.

The crate's own CHANGELOG.md is left out, because the repository keeps that title for Tabularr's own
changelog. The rest of this file is the crate's own README.

![tauri-plugin-single-instance](https://github.com/tauri-apps/plugins-workspace/raw/v2/plugins/single-instance/banner.png)

Ensure a single instance of your tauri app is running.

| Platform | Supported |
| -------- | --------- |
| Linux    | ✓         |
| Windows  | ✓         |
| macOS    | ✓         |
| Android  | x         |
| iOS      | x         |

## Install

_This plugin requires a Rust version of at least **1.90**_

There are three general methods of installation that we can recommend.

1. Use crates.io and npm (easiest, and requires you to trust that our publishing pipeline worked)
2. Pull sources directly from Github using git tags / revision hashes (most secure)
3. Git submodule install this repo in your tauri project and then use file protocol to ingest the source (most secure, but inconvenient to use)

Install the Core plugin by adding the following to your `Cargo.toml` file:

`src-tauri/Cargo.toml`

```toml
[dependencies]
tauri-plugin-single-instance = "2.0.0"
# alternatively with Git:
tauri-plugin-single-instance = { git = "https://github.com/tauri-apps/plugins-workspace", branch = "v2" }
```

## Usage

First you need to register the core plugin with Tauri:

`src-tauri/src/lib.rs`

```rust
use tauri::{Manager};

#[derive(Clone, serde::Serialize)]
struct Payload {
    args: Vec<String>,
    cwd: String,
}

fn main() {
    tauri::Builder::default()
        .plugin(tauri_plugin_single_instance::init(|app, argv, cwd| {
            println!("{}, {argv:?}, {cwd}", app.package_info().name);
            app.emit("single-instance", Payload { args: argv, cwd }).unwrap();
        }))
        .run(tauri::generate_context!())
        .expect("error while running tauri application");
}
```

Note that currently, plugins run in the order they were added in to the builder, so make sure that this plugin is registered first.

## Usage with Flatpak/Snap

If you use Flatpak/Snap to publish your package and your Tauri identifier doesn't match the package id, set the `DBUS_ID` variable using the builder for the plugin, look at example.

## Contributing

PRs accepted. Please make sure to read the Contributing Guide before making a pull request.

## Partners

<table>
  <tbody>
    <tr>
      <td align="center" valign="middle">
        <a href="https://crabnebula.dev" target="_blank">
          <img src="https://github.com/tauri-apps/plugins-workspace/raw/v2/.github/sponsors/crabnebula.svg" alt="CrabNebula" width="283">
        </a>
      </td>
    </tr>
  </tbody>
</table>

For the complete list of sponsors please visit our [website](https://tauri.app#sponsors) and [Open Collective](https://opencollective.com/tauri).

## License

Code: (c) 2015 - Present - The Tauri Programme within The Commons Conservancy.

MIT or MIT/Apache 2.0 where applicable.
