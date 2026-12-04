/*
 * The Mac app's server agent starts here, as deploy/macos/Tabularr.
 *
 * macOS shows a launch agent in Login Items and in its background notice under the app named
 * by the agent's AssociatedBundleIdentifiers, with the app's icon, only when the agent's first
 * program carries the same Team ID as that app. A shell script carries none, so build-app.sh
 * compiles this file over the payload's deploy/macos/Tabularr script, and sign-app.sh signs it
 * with the app's Developer ID. Homebrew keeps the script.
 *
 * It runs deploy/run-app.sh as a child, under the path it was started by, with the arguments it
 * was given. A path holding /macos/ resolves from the folder before its last /macos/, any other
 * path from its own folder's parent, and a bare name from the parent of the current folder.
 *
 * The child disclaims this program's responsibility. macOS asks for a protected folder on
 * behalf of a process's responsible program, and a program that runs run-app.sh in its own
 * process stays responsible for the server, so every Files and Folders answer would go to this
 * file's path, which changes with every build. Disclaimed, the server's bundle is responsible,
 * as it was under the script, measured on macOS 27. The child leads a process group of its
 * own, because run-app.sh stops its other processes only while it leads theirs. Every stop
 * signal goes on to the child, and this program ends as the child ended.
 */

#include <errno.h>
#include <signal.h>
#include <spawn.h>
#include <stdio.h>
#include <string.h>
#include <sys/types.h>
#include <sys/wait.h>
#include <unistd.h>

#ifdef __APPLE__
/* libSystem exports it without a public header. Chromium and terminal apps call it the same way. */
extern int responsibility_spawnattrs_setdisclaim(posix_spawnattr_t *attrs, int disclaim) __attribute__((weak_import));
#endif

extern char **environ;

static const int forwarded[] = {SIGTERM, SIGINT, SIGHUP, SIGQUIT, SIGUSR1, SIGUSR2};

static volatile sig_atomic_t child = 0;
static volatile sig_atomic_t pending = 0;

static void forward(int signal_number)
{
    if (child > 0) {
        kill(child, signal_number);
    } else {
        pending = signal_number;
    }
}

int main(int argc, char **argv)
{
    const char *self = argc > 0 ? argv[0] : "";
    const char *cut = NULL;
    char script[4096];
    int written;

    for (const char *at = strstr(self, "/macos/"); at != NULL; at = strstr(at + 1, "/macos/")) {
        cut = at;
    }
    if (cut != NULL) {
        written = snprintf(script, sizeof script, "%.*s/run-app.sh", (int) (cut - self), self);
    } else if ((cut = strrchr(self, '/')) != NULL) {
        written = snprintf(script, sizeof script, "%.*s/../run-app.sh", (int) (cut - self), self);
    } else {
        written = snprintf(script, sizeof script, "../run-app.sh");
    }
    if (written < 0 || (size_t) written >= sizeof script) {
        fprintf(stderr, "Tabularr: the path it was started by is too long\n");
        return 126;
    }

    struct sigaction action;
    memset(&action, 0, sizeof action);
    action.sa_handler = forward;
    sigemptyset(&action.sa_mask);
    action.sa_flags = SA_RESTART;
    for (size_t i = 0; i < sizeof forwarded / sizeof forwarded[0]; i++) {
        sigaction(forwarded[i], &action, NULL);
    }

    posix_spawnattr_t attributes;
    posix_spawnattr_init(&attributes);
    sigset_t defaults;
    sigemptyset(&defaults);
    for (size_t i = 0; i < sizeof forwarded / sizeof forwarded[0]; i++) {
        sigaddset(&defaults, forwarded[i]);
    }
    posix_spawnattr_setsigdefault(&attributes, &defaults);
    posix_spawnattr_setpgroup(&attributes, 0);
    posix_spawnattr_setflags(&attributes, POSIX_SPAWN_SETPGROUP | POSIX_SPAWN_SETSIGDEF);
#ifdef __APPLE__
    if (responsibility_spawnattrs_setdisclaim != NULL) {
        responsibility_spawnattrs_setdisclaim(&attributes, 1);
    }
#endif

    char *fallback[] = {script, NULL};
    char **arguments = argc > 0 ? argv : fallback;
    arguments[0] = script;
    pid_t pid;
    int failed = posix_spawn(&pid, script, NULL, &attributes, arguments, environ);
    posix_spawnattr_destroy(&attributes);
    if (failed != 0) {
        fprintf(stderr, "Tabularr: could not run %s: %s\n", script, strerror(failed));
        return 126;
    }
    child = pid;
    if (pending != 0) {
        kill(pid, pending);
    }

    int status;
    while (waitpid(pid, &status, 0) < 0) {
        if (errno != EINTR) {
            fprintf(stderr, "Tabularr: lost %s: %s\n", script, strerror(errno));
            return 126;
        }
    }
    if (WIFSIGNALED(status)) {
        int signal_number = WTERMSIG(status);
        signal(signal_number, SIG_DFL);
        raise(signal_number);
        return 128 + signal_number;
    }

    return WIFEXITED(status) ? WEXITSTATUS(status) : 126;
}
