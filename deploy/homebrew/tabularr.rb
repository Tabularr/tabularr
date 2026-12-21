# The Homebrew formula for Tabularr's server on a Mac with Apple silicon, used in a browser.
#
# The tap publishes this file with url, version and sha256 set to a released tarball, which
# deploy/macos/stage-payload.sh builds and whose SHA-256 it prints. The service block carries
# the keys of deploy/macos/com.tabularr.tabularr.server.plist under the same label, so
# `brew services` and the app's own agent script control the one agent.
# Tests\Unit\Deployment\MacosPayloadTest holds the two together.
#
# The supervisor's own output goes to Homebrew's var/log rather than the data root's logs/,
# because launchd opens that file before anything runs and creates no folder for it, and a
# formula cannot create one under ~/Library at install.
#
# The tarball's frankenphp and its server bundle, deploy/macos/server-bundle/Tabularr.app, carry
# Tabularr's Developer ID signature, which deploy/macos/sign-app.sh --server makes on the build rig.
# The Mac window opens only a Server that carries it, and deploy/run-app.sh runs the bundle as it
# is. Homebrew keeps that signature byte for byte, and the test below asks codesign about both.
class Tabularr < Formula
  desc "Library manager for movies, series, and music, used in a browser"
  homepage "https://tabularr.com"
  url "https://github.com/tabularr/tabularr/releases/download/v0.1.0.10237-beta/tabularr-0.1.0.10237-beta-macos-arm64.tar.gz"
  # The formula names its version because Homebrew misreads it from the tarball's name,
  # Tabularr.<version>.macos-arm64-server.tar.gz: it reads a beta's version with a dot after it and
  # a release's version without its build number. brew audit accepts the line for that name.
  version "0.1.0.10237-beta"
  sha256 "8e31a3d597926e53683b8a7b98c7e23328bf6c627005fa7d9a4f665be834ffe2"
  license "AGPL-3.0-or-later"

  depends_on arch: :arm64
  depends_on "ffmpeg"
  depends_on "fswatch"
  # The oldest macOS the server starts on, the MINIMUM_MACOS of deploy/macos/build-app.sh. brew
  # audit wants every depends_on in the order of its name, this one included.
  depends_on macos: :sequoia
  depends_on "media-info"
  depends_on "mkvtoolnix"

  def install
    libexec.install Dir["*"]
  end

  def caveats
    <<~EOS
      Start Tabularr now and at every sign-in:
        brew services start tabularr

      Then open http://localhost:7676 in your browser right away, because the
      first person who opens it sets up its sign-in in Setup.

      Tabularr keeps its databases, settings, logs, backups, and the tools it
      downloaded in
        ~/Library/Application Support/Tabularr
      Uninstalling leaves that folder in place. To delete only what Tabularr made
      there, run this before you uninstall, because it goes with Tabularr:
        bash #{opt_libexec}/deploy/delete-data-root.sh
    EOS
  end

  service do
    name macos: "com.tabularr.tabularr.server"
    run [
      opt_libexec/"deploy/macos/Tabularr",
      opt_libexec/"runtime/frankenphp/frankenphp",
      "run",
      "--config",
      "#{Dir.home}/Library/Application Support/Tabularr/runtime/Caddyfile",
    ]
    working_dir opt_libexec
    environment_variables(
      TABULARR_DATA_DIR:            "#{Dir.home}/Library/Application Support/Tabularr",
      XDG_CONFIG_HOME:              "#{Dir.home}/Library/Application Support/Tabularr/.config",
      XDG_DATA_HOME:                "#{Dir.home}/Library/Application Support/Tabularr/.local/share",
      PATH:                         "#{HOMEBREW_PREFIX}/bin:#{HOMEBREW_PREFIX}/sbin:" \
                                    "/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin",
      APP_LIFECYCLE_STAY_DOWN_EXIT: "0",
      APP_MACOS_DESKTOP:            "0",
      GOMEMLIMIT:                   "64MiB",
      NO_PROXY:                     "127.0.0.1,localhost,::1",
      no_proxy:                     "127.0.0.1,localhost,::1",
    )
    run_at_load true
    keep_alive successful_exit: false
    stop_timeout 45
    process_type :interactive
    log_path var/"log/tabularr.out.log"
    error_log_path var/"log/tabularr.out.log"
  end

  test do
    assert_match "FrankenPHP", shell_output("#{libexec}/runtime/frankenphp/frankenphp version")
    system "codesign", "--verify", "--strict", libexec/"runtime/frankenphp/frankenphp"
    system "codesign", "--verify", "--strict", libexec/"deploy/macos/server-bundle/Tabularr.app"
  end
end
