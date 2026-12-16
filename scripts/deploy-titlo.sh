#!/usr/bin/env bash
# Деплой cabinet.titlo.ru на prod (185.23.82.233; SSH root только через Tailscale 100.83.114.26).
# Включает push в remote titlo, git pull, composer, кэши и ОБЯЗАТЕЛЬНЫЙ перезапуск queue workers.
set -euo pipefail

SSH_HOST="${DEPLOY_SSH:-root@100.83.114.26}"
BRANCH="${DEPLOY_BRANCH:-main}"
# Сервер тянет из github.com/bziksv/cabinet.titlo; локальный origin может указывать на другой репозиторий.
PUSH_REMOTE="${DEPLOY_REMOTE:-titlo}"
PUSH_URL_PATTERN='bziksv/cabinet\.titlo(\.git)?$'

REMOTE_URL="$(git remote get-url "$PUSH_REMOTE" 2>/dev/null || true)"
if ! printf '%s' "$REMOTE_URL" | grep -qE "$PUSH_URL_PATTERN"; then
  echo "ОШИБКА: remote '${PUSH_REMOTE}' = '${REMOTE_URL:-нет}', ожидается github.com/bziksv/cabinet.titlo"
  echo "Добавьте: git remote add titlo https://github.com/bziksv/cabinet.titlo.git"
  exit 1
fi

if [ "${DEPLOY_SKIP_PUSH:-0}" != "1" ]; then
  echo "git push ${PUSH_REMOTE} ${BRANCH}"
  git push "$PUSH_REMOTE" "$BRANCH"
fi

LOCAL_SHA="$(git rev-parse "$BRANCH")"
git fetch -q "$PUSH_REMOTE" "$BRANCH"
REMOTE_SHA="$(git rev-parse "${PUSH_REMOTE}/${BRANCH}")"
if [ "$LOCAL_SHA" != "$REMOTE_SHA" ]; then
  echo "ОШИБКА: ${BRANCH} локально ${LOCAL_SHA:0:8}, в ${PUSH_REMOTE} ${REMOTE_SHA:0:8} — выкатывать нечего/не то"
  exit 1
fi

echo "Deploy cabinet.titlo.ru → ${SSH_HOST} (branch ${BRANCH} @ ${LOCAL_SHA:0:8})"

ssh -o BatchMode=yes "$SSH_HOST" bash -s "$BRANCH" "$LOCAL_SHA" <<'REMOTE'
set -euo pipefail
BRANCH="$1"
EXPECTED_SHA="$2"
APP=/var/www/cabinet_titl_usr/data/www/cabinet.titlo.ru
PHP=/opt/php85/bin/php
USER=cabinet_titl_usr
COMPOSER="$(command -v composer || true)"
if [ -z "$COMPOSER" ]; then
  echo "ОШИБКА: composer не найден на сервере (ожидается /usr/local/bin/composer)"
  exit 1
fi

cd "$APP"
DIRTY="$(git status --porcelain --untracked-files=no)"
if [ -n "$DIRTY" ]; then
  echo "ОШИБКА: на сервере незакоммиченные правки в tracked-файлах — reset --hard их сотрёт:"
  echo "$DIRTY"
  echo "Перенесите их в репозиторий или сохраните (git diff > /root/…patch) и повторите."
  exit 1
fi

git fetch origin
git checkout "$BRANCH"
git reset --hard "origin/${BRANCH}"

ACTUAL_SHA="$(git rev-parse HEAD)"
if [ "$ACTUAL_SHA" != "$EXPECTED_SHA" ]; then
  echo "ОШИБКА: на сервере ${ACTUAL_SHA:0:8}, ожидался ${EXPECTED_SHA:0:8} — origin сервера не тот репозиторий?"
  git remote -v
  exit 1
fi

COMPOSER_ALLOW_SUPERUSER=1 "$PHP" "$COMPOSER" install --no-dev --optimize-autoloader --no-interaction --ignore-platform-reqs

if git diff --name-only HEAD@{1} HEAD 2>/dev/null | grep -qE '^(package(-lock)?\.json|resources/(js|sass)/)'; then
  NODE_OPTIONS=--openssl-legacy-provider npm run production
fi

chown -R "$USER:$USER" "$APP"

sudo -u "$USER" "$PHP" artisan migrate --force --no-interaction
sudo -u "$USER" "$PHP" artisan config:clear
sudo -u "$USER" "$PHP" artisan config:cache
sudo -u "$USER" "$PHP" artisan route:clear
sudo -u "$USER" "$PHP" artisan view:cache

# Workers держат старый PHP-код в памяти — без рестарта jobs идут со старым кодом.
sudo -u "$USER" "$PHP" artisan queue:restart

SUPERVISOR_GROUPS=(
  cabinet-titlo-default
  cabinet-titlo-db-optimize
  cabinet-titlo-cluster-child
  cabinet-titlo-cluster-main
  cabinet-titlo-cluster-wait
  cabinet-titlo-position
  cabinet-titlo-relevance
  cabinet-titlo-relevance-medium
  cabinet-titlo-monitoring-helper
  cabinet-titlo-monitoring-change-dates
  cabinet-titlo-monitoring-wait
  cabinet-titlo-monitoring-competitors-stat
  cabinet-titlo-competitor-analyse
  cabinet-titlo-ai-generation
  cabinet-titlo-site-audit
  cabinet-titlo-site-audit-aggregate
  cabinet-titlo-wordstat
  cabinet-titlo-phrase-commerce
)

# Рестарт в фоне, отвязанно от SSH: relevance ждёт текущие задачи до 16 минут (stopwaitsecs=960),
# а SSH-сессию сервер закрывает через 10 минут — синхронный restart обрывался и оставлял группу остановленной.
RESTARTED=()
for group in "${SUPERVISOR_GROUPS[@]}"; do
  if supervisorctl status "${group}:" 2>/dev/null | grep -qE 'RUNNING|STARTING'; then
    echo "restart ${group} (в фоне)"
    setsid nohup bash -c "supervisorctl restart '${group}:*'; sleep 5; supervisorctl start '${group}:*'" \
      > "/tmp/deploy-restart-${group}.log" 2>&1 < /dev/null &
    RESTARTED+=("$group")
  fi
done

not_running() {
  local group
  for group in "${RESTARTED[@]}"; do
    supervisorctl status "${group}:" 2>/dev/null | grep -v RUNNING || true
  done
}

sleep 15
DEADLINE=$((SECONDS + 420))
while [ -n "$(not_running)" ] && [ "$SECONDS" -lt "$DEADLINE" ]; do
  sleep 10
done

PENDING="$(not_running)"
if [ -n "$PENDING" ]; then
  echo "ВНИМАНИЕ: ещё не поднялись (рестарт продолжается в фоне, проверьте supervisorctl status через несколько минут):"
  echo "$PENDING"
else
  echo "Все группы воркеров RUNNING: ${#RESTARTED[@]}"
fi

curl -sI https://cabinet.titlo.ru/login | head -3
echo "Deploy OK"
REMOTE
