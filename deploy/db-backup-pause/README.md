# Пауза воркеров кабинета на время FastPanel-бэкапа

## Зачем

`mysqldump` plan 25 (`lk_redbox_su_db`) идёт 3.5–15 ч с 01:00. Кабинет на `155.212.171.103` долбит ту же БД (relevance/cluster) → load/lock storm.

SSH с кабинета на DB нет → флаг в MySQL.

В helper-скрипте на кабинете **нельзя** звать массив `GROUPS` — в bash это readonly (gid), присвоение молча не работает.

## DB-сервер (`178.250.157.140`)

```bash
install -m 755 deploy/db-backup-pause/cabinet-backup-lock-flag.sh /usr/local/sbin/cabinet-backup-lock-flag.sh
cp deploy/db-backup-pause/cron.d-cabinet-backup-lock-flag /etc/cron.d/cabinet-backup-lock-flag
chmod 644 /etc/cron.d/cabinet-backup-lock-flag
/usr/local/sbin/cabinet-backup-lock-flag.sh
mysql lk_redbox_su_db -e 'SELECT * FROM cabinet_db_backup_pause'
```

## Кабинет (`cabinet.titlo.ru`)

```bash
install -m 755 deploy/db-backup-pause/cabinet-backup-pause-workers.sh /usr/local/sbin/cabinet-backup-pause-workers.sh
cp deploy/db-backup-pause/sudoers.d-cabinet-backup-pause /etc/sudoers.d/cabinet-titlo-backup-pause
chmod 440 /etc/sudoers.d/cabinet-titlo-backup-pause
visudo -cf /etc/sudoers.d/cabinet-titlo-backup-pause
```

Artisan `queue:sync-backup-pause` (Kernel: every 5 min):

- `active=1` → `sudo -n …/cabinet-backup-pause-workers.sh pause`
- `active=0` и был наш state → `… resume`

Состояние: `storage/app/backup-pause.state`  
Лог: `storage/logs/backup-pause.log`
