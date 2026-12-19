#!/bin/sh
# Usage: NAMES="meals trmnl" IP=192.168.1.139 announce.sh
# Publishes <name>.local -> IP for each name. If avahi restarts, the publishers exit
# and the container exits too, so Docker's restart policy brings it back.
set -eu
: "${IP:?set IP}"
: "${NAMES:=meals trmnl}"
pids=""
for n in $NAMES; do
  echo "Announcing $n.local -> $IP"
  avahi-publish -a -R "$n.local" "$IP" &
  pids="$pids $!"
done
trap 'kill $pids 2>/dev/null; exit 0' TERM INT
# Exit as soon as any publisher dies.
while :; do
  for p in $pids; do kill -0 "$p" 2>/dev/null || { echo "publisher $p stopped"; kill $pids 2>/dev/null; exit 1; }; done
  sleep 10
done
