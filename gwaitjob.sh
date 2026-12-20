#!/bin/bash
# waitjob.sh <job id>: ends when that run has ended, or after 40 minutes
for i in $(seq 1 480); do s=$(sudo python3 ~/q.py "select status from jobs where id=$1" | head -1); case "$s" in *completed*|*failed*|*cancel*) break;; esac; sleep 5; done
echo "job $1 $s"; sudo grep "job=$1 " /var/lib/tabularr/logs/split-multi-episode-files.log | grep -i "ERROR\|WARN" | cut -c1-300 | head
