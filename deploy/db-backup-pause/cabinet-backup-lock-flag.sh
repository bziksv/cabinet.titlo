#!/bin/bash
# На DB-сервере (178.250.157.140): раз в минуту пишет флаг в lk_redbox_su_db,
# если FastPanel держит /tmp/fastbackup_*.lock (plan 25 lk.redbox, 51 almamed, …).
# Кабинет читает флаг и останавливает тяжёлые queue-воркеры.
set -euo pipefail

DB="${CABINET_BACKUP_FLAG_DB:-lk_redbox_su_db}"
DETAIL=""
ACTIVE=0

shopt -s nullglob
locks=(/tmp/fastbackup_*.lock)
if ((${#locks[@]} > 0)); then
  ACTIVE=1
  DETAIL=$(printf '%s,' "${locks[@]}" | sed 's/,$//')
fi

# detail для SQL
DETAIL_ESC=${DETAIL//\'/\'\'}

mysql --batch --skip-column-names "$DB" <<SQL
CREATE TABLE IF NOT EXISTS cabinet_db_backup_pause (
  id TINYINT UNSIGNED NOT NULL PRIMARY KEY,
  active TINYINT(1) NOT NULL DEFAULT 0,
  detail VARCHAR(512) NULL,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

INSERT INTO cabinet_db_backup_pause (id, active, detail)
VALUES (1, ${ACTIVE}, IF(${ACTIVE}=1, '${DETAIL_ESC}', NULL))
ON DUPLICATE KEY UPDATE
  active = VALUES(active),
  detail = VALUES(detail);
SQL
