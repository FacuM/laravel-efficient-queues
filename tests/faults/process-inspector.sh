#!/usr/bin/env bash
set -euo pipefail

if [ "$#" -ne 2 ]; then
    echo "Usage: process-inspector.sh MODE PARENT_PID" >&2
    exit 64
fi

mode=$1
parent_pid=$2

if ! [[ "$parent_pid" =~ ^[0-9]+$ ]] || [ "$parent_pid" -le 1 ]; then
    echo "A valid parent PID greater than one is required." >&2
    exit 64
fi

children_of() {
    local pid=$1
    local path="/proc/$pid/task/$pid/children"
    if [ -r "$path" ]; then
        tr ' ' '\n' < "$path" | awk 'NF'
        return
    fi
    local status
    for status in /proc/[0-9]*/status; do
        awk -v parent="$pid" '$1 == "PPid:" && $2 == parent { split(FILENAME, parts, "/"); print parts[3] }' "$status" 2>/dev/null || true
    done
}

process_title() {
    local pid=$1
    if [ -r "/proc/$pid/cmdline" ]; then
        tr '\0' ' ' < "/proc/$pid/cmdline"
    fi
}

process_state() {
    local pid=$1
    if [ -r "/proc/$pid/status" ]; then
        awk '/^State:/ { print $2; exit }' "/proc/$pid/status"
    fi
}

worker_pids=()
observer_pids=()
other_pids=()
zombie_pids=()

while IFS= read -r child_pid; do
    [ -n "$child_pid" ] || continue
    title=$(process_title "$child_pid")
    state=$(process_state "$child_pid")
    if [ "$state" = "Z" ]; then
        zombie_pids+=("$child_pid")
    fi
    if [[ "$title" == *"efficient-queue: slot "* || "$title" =~ efficient-queue:\ .+\ slot\ [0-9]+ ]]; then
        worker_pids+=("$child_pid")
    elif [[ "$title" == *"efficient-queue: observer"* ]]; then
        observer_pids+=("$child_pid")
    else
        other_pids+=("$child_pid")
    fi
done < <(children_of "$parent_pid")

print_array() {
    local values=("$@")
    if [ "${#values[@]}" -gt 0 ]; then
        printf '%s\n' "${values[*]}"
    fi
}

case "$mode" in
    children)
        print_array "${worker_pids[@]}" "${observer_pids[@]}" "${other_pids[@]}"
        ;;
    layout)
        printf 'parent=%s alive=%s workers=%s observers=%s other=%s zombies=%s\n' \
            "$parent_pid" \
            "$([ -r "/proc/$parent_pid/status" ] && printf yes || printf no)" \
            "${worker_pids[*]:-}" \
            "${observer_pids[*]:-}" \
            "${other_pids[*]:-}" \
            "${zombie_pids[*]:-}"
        ;;
    observer-pids)
        print_array "${observer_pids[@]}"
        ;;
    other-pids)
        print_array "${other_pids[@]}"
        ;;
    worker-pids)
        print_array "${worker_pids[@]}"
        ;;
    zombie-pids)
        print_array "${zombie_pids[@]}"
        ;;
    *)
        echo "Unsupported inspection mode: $mode" >&2
        exit 64
        ;;
esac
