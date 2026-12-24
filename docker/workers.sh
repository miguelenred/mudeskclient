#!/bin/sh
# MuDeskClient - https://miguelenred.es/mudeskclient - Apache License 2.0
# How many Apache processes at once (docker/apache.conf), for the image's entrypoint and deploy/lxc/install.sh: the number given
# in MUDESK_WORKERS, a whole one from 10 to 20000; without it, those the memory is enough for: the container's limit, or the
# computer's memory (an LXC container's own shows there) when it has none or a larger one, by the count of docs/HOSTING.md
# (Capacity): a fifth of it kept free, 300 MB for the system and the web server, and 7 processes for each 50 MB, a session's.
# Never under 256, the number there was before it was counted.
#   sh workers.sh [ROOT]     (ROOT: a folder with other proc and sys, for the tests)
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
[ ! -r "${1:-}/proc/meminfo" ] || while read -r NAME KB _; do
    if [ "$NAME" = MemTotal: ]; then take "$KB" 1024; break; fi
done < "${1:-}/proc/meminfo"
N=$(((${MB:-0} * 4 / 5 - 300) * 7 / 50))
[ "$N" -ge 256 ] || N=256
[ "$N" -le 20000 ] || N=20000
[ -z "${MUDESK_WORKERS:-}" ] || echo "MuDeskClient: MUDESK_WORKERS must be from 10 to 20000; $N taken" >&2
echo "$N"
