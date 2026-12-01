#!/bin/bash
# На кабинете (155.212.171.103), вызывается из artisan через sudo -n.
# ВАЖНО: не использовать имя GROUPS — в bash это readonly (gid пользователя).
set -uo pipefail

ACTION="${1:-}"
PROGRAMS=(
  cabinet-titlo-relevance
  cabinet-titlo-relevance-medium
  cabinet-titlo-cluster-child
  cabinet-titlo-cluster-main
  cabinet-titlo-cluster-wait
)

kill_workers() {
  /usr/bin/pkill -KILL -f 'queue=relevance_high_priority' 2>/dev/null || true
  /usr/bin/pkill -KILL -f 'queue=relevance_medium_priority,relevance_normal_priority,relevance_high_priority' 2>/dev/null || true
  /usr/bin/pkill -KILL -f 'queue=child_cluster' 2>/dev/null || true
  /usr/bin/pkill -KILL -f 'queue=main_cluster' 2>/dev/null || true
  /usr/bin/pkill -KILL -f 'queue=cluster_wait' 2>/dev/null || true
}

count_active() {
  /usr/bin/supervisorctl status 2>/dev/null \
    | grep -E 'cabinet-titlo-(relevance|cluster-)' \
    | grep -cE 'RUNNING|STARTING|BACKOFF' || true
}

case "$ACTION" in
  pause)
    # Сначала stop (чтобы не сработал autorestart), потом kill (не ждать stopwaitsecs).
    for prog in "${PROGRAMS[@]}"; do
      /usr/bin/supervisorctl stop "${prog}:*" >/dev/null 2>&1 &
    done
    sleep 3
    kill_workers
    wait || true
    kill_workers
    sleep 1
    left=$(count_active)
    if [[ "${left:-0}" -gt 0 ]]; then
      echo "paused with warning: still active=$left" >&2
      /usr/bin/supervisorctl status 2>/dev/null | grep -E 'cabinet-titlo-(relevance|cluster-)' || true
      exit 1
    fi
    echo "paused"
    ;;
  resume)
    for prog in "${PROGRAMS[@]}"; do
      /usr/bin/supervisorctl start "${prog}:*" >/dev/null 2>&1 || true
    done
    echo "resumed"
    ;;
  status)
    for prog in "${PROGRAMS[@]}"; do
      /usr/bin/supervisorctl status "${prog}:" 2>/dev/null || true
    done
    ;;
  *)
    echo "usage: $0 pause|resume|status" >&2
    exit 2
    ;;
esac
