#!/bin/sh
# Starts or stops Tabularr Server for the desktop window. pkexec runs it as root, under the
# polkit action com.tabularr.tabularr.manage-service, which names this file's installed path,
# /opt/tabularr/desktop/tabularr-service.
#
# It takes `start` or `stop` and nothing else, so the action cannot run any other systemctl
# command. systemctl's own exit status and words reach the window, which shows them.
#
# pkexec clears the environment and sets a safe PATH, so `systemctl` resolves to the system's.
set -eu

case "${1:-}" in
start | stop)
    exec systemctl "$1" tabularr.service
    ;;
*)
    echo "usage: tabularr-service start|stop" >&2
    exit 2
    ;;
esac
