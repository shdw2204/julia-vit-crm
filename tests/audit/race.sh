#!/usr/bin/env bash
# Release both initialized workers together and check both exit statuses independently.
set -euo pipefail
php=$1
worker=$2
participant=$3
state=$4
[[ "$participant" =~ ^[0-9]+$ ]]
mkdir -m 700 "$state"
"$php" "$worker" "$participant" "$state" first > "$state/first.id" & first=$!
"$php" "$worker" "$participant" "$state" second > "$state/second.id" & second=$!
for trial in {1..100}; do
    if [[ -f "$state/first.ready" && -f "$state/second.ready" ]]; then break; fi
    sleep .05
done
if [[ ! -f "$state/first.ready" || ! -f "$state/second.ready" ]]; then
    kill "$first" "$second" 2>/dev/null || true
    wait "$first" "$second" 2>/dev/null || true
    echo 'Both finance workers must reach the start barrier.' >&2
    exit 1
fi
touch "$state/go"
first_status=0
second_status=0
wait "$first" || first_status=$?
wait "$second" || second_status=$?
[[ "$first_status" == 0 && "$second_status" == 0 ]] ||
    { echo "Finance worker exit statuses: $first_status, $second_status" >&2; exit 1; }
cmp "$state/first.id" "$state/second.id"
[[ "$(cat "$state/first.id")" =~ ^[0-9]+$ ]]
