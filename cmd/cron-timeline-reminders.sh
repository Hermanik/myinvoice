#!/usr/bin/env bash
# =============================================================================
#  cron-timeline-reminders.sh — e-mail reminders of the obligations timeline
#  Frequency: daily at 07:00
#
#  Sends each subscribed user at most one digest a day per supplier. Preview
#  without sending: --dry-run [--date=YYYY-MM-DD] (see manual chapter
#  "Harmonogram").
#
#  crontab:
#    0 7 * * *  /var/www/myinvoice.cz/cmd/cron-timeline-reminders.sh
# =============================================================================
set -euo pipefail
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "$SCRIPT_DIR/.." && pwd)"
LOG_DIR="${MYINVOICE_DATA_DIR:-$PROJECT_ROOT}/log/cron"
mkdir -p "$LOG_DIR"
exec php "$PROJECT_ROOT/api/bin/cron-timeline-reminders.php" "$@" \
    >> "$LOG_DIR/timeline-reminders-$(date +%Y-%m-%d).log" 2>&1
