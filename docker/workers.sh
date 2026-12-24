#!/bin/sh
# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
# How many Apache processes at once (docker/apache.conf), for the image's entrypoint and deploy/lxc/install.sh: the number given
# in MUDESK_WORKERS, a whole one from 10 to 20000; without it, those the memory is enough for: the container's limit, or the
# computer's memory (an LXC container's own shows there) when it has none or a larger one, by the count of docs/HOSTING.md
# (Capacity): a fifth of it kept free, 300 MB for the system and the web server, and 7 processes for each 50 MB, a session's.
# Never under 256, the number there was before it was counted; nor over 1024 in a container without a limit, whose memory is
# the computer's, shared with whatever else it runs.
#   sh workers.sh [--machine] [ROOT]     (--machine: it may be no container, but a machine whose memory is its own, as where
#                                        install.sh is run; ROOT: a folder with other proc, sys and run, for the tests)
MACHINE=''
[ "${1:-}" != --machine ] || { MACHINE=1; shift; }
case "${MUDESK_WORKERS:-}" in
    ''|*[!0-9]*) ;;
    *) if [ "${#MUDESK_WORKERS}" -le 5 ] && [ "$MUDESK_WORKERS" -ge 10 ] && [ "$MUDESK_WORKERS" -le 20000 ]; then
           echo "$MUDESK_WORKERS"
           exit 0
       fi ;;
esac
MB=''
take() {                                                # $1: a number of bytes, $2: how many make a MB (none: not a number, or none said)
    case "$1" in ''|0*|*[!0-9]*) return ;; esac         # ("max": no limit)
    [ "${#1}" -le 18 ] || return 0                      # (cgroup v1's way of saying none: a number of 19 digits)
    if [ -z "$MB" ] || [ "$(($1 / $2))" -lt "$MB" ]; then MB=$(($1 / $2)); fi
}
for f in /sys/fs/cgroup/memory.max /sys/fs/cgroup/memory/memory.limit_in_bytes; do
    LIMIT=''
    [ ! -r "${1:-}$f" ] || read -r LIMIT < "${1:-}$f" || :
    take "$LIMIT" 1048576
done
LIMIT="$MB"
[ ! -r "${1:-}/proc/meminfo" ] || while read -r NAME KB _; do
    if [ "$NAME" = MemTotal: ]; then take "$KB" 1024; break; fi
done < "${1:-}/proc/meminfo"
N=$(((${MB:-0} * 4 / 5 - 300) * 7 / 50))
# (whose memory that is: the container's when its limit is the lower one, or when /proc says less than the computer's own
# count of it, in /sys, as in an LXC container with a limit)
limited() {
    [ "$LIMIT" != "$MB" ] || return 0
    ALL=0
    for f in "$1"/sys/devices/system/node/node*/meminfo; do
        [ ! -r "$f" ] || while read -r _ _ NAME KB _; do
            case "$NAME$KB" in MemTotal:*[!0-9]*) break ;; MemTotal:?*) [ "${#KB}" -gt 15 ] || ALL=$((ALL + KB)); break ;; esac
        done < "$f"
    done
    [ "$((ALL / 1024))" -gt "$MB" ]
}
contained() {
    [ -z "$MACHINE" ] || [ -e "$1/run/systemd/container" ] || [ -e "$1/.dockerenv" ] || [ -e "$1/run/.containerenv" ] \
        || tr '\0' '\n' 2> /dev/null < "$1/proc/1/environ" | grep -q '^container='
}
[ "$N" -le 1024 ] || ! contained "${1:-}" || limited "${1:-}" || N=1024
[ "$N" -ge 256 ] || N=256
[ "$N" -le 20000 ] || N=20000
[ -z "${MUDESK_WORKERS:-}" ] || echo "MuDeskClient: MUDESK_WORKERS must be from 10 to 20000; $N taken" >&2
echo "$N"
