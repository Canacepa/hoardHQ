#!/bin/bash
# Copies the database and the uploaded covers to cloud storage once a day: compose.yaml, service "backup".
set -uo pipefail

# tells the monitoring service, if one is set up; "/fail" raises the alarm
report() {
    [[ -n ${BACKUP_PING_URL:-} ]] || return 0
    curl -fsS -m 10 --retry 3 -o /dev/null -X POST "${BACKUP_PING_URL%/}$1" || echo "could not reach the monitoring service"
}

if [[ -z ${BACKUP_TARGET:-} ]]; then
    echo "No BACKUP_TARGET in .env: NOTHING IS BEING BACKED UP."
    report /fail
    exec sleep infinity
fi
target=${BACKUP_TARGET%/}
keep=${BACKUP_KEEP_DAYS:-30}

backup() {
    local now cutoff dir
    now=$(date -u +%F_%H%M%S)
    # dumped to a file first, so that a dump that stops halfway is never uploaded
    MYSQL_PWD="$MYSQL_PASSWORD" mysqldump -h database -u hoardhq --single-transaction --no-tablespaces HoardHQ | gzip > /tmp/db.sql.gz || return
    rclone copyto /tmp/db.sql.gz "$target/db/$now.sql.gz" || return
    # a cover that was deleted or replaced is moved aside for a while, not lost at once
    rclone sync /uploads "$target/uploads" --backup-dir "$target/removed/$now" || return

    rclone delete "$target/db" --min-age "${keep}d" || return
    cutoff=$(date -u -d "$keep days ago" +%F)
    for dir in $(rclone lsf --dirs-only "$target/removed" 2>/dev/null); do
        if [[ $dir < $cutoff ]]; then
            rclone purge "$target/removed/$dir" || return
        fi
    done
}

while true; do
    if backup; then
        touch /tmp/ok
        report ""
        echo "$(date -u '+%F %R') backup done"
        sleep 86400
    else
        echo "$(date -u '+%F %R') BACKUP FAILED, trying again in an hour"
        report /fail
        sleep 3600
    fi
done
