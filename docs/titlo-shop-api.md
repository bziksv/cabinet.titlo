# Titlo Shop API — публичный справочник

**Каноническая документация:** страница кабинета `/integration/api-keys` → «Справочник API». Справочник строится из `config/integration_api_docs.php`; этот файл оставлен как вводная и описание пилота Vilmed.

## Выдача ключа

1. Войти в кабинет → Профиль → **API keys** (`/integration/api-keys`).
2. Создать ключ (показывается один раз; префикс `titlo_`). Новый ключ получает scope `relevance` и `ai`.
3. Передавать только `Authorization: Bearer …`; ключ хранить только на серверной стороне интеграции.

Базовый URL: `https://cabinet.titlo.ru/api/v1`. Включённые маршруты, параметры, ответы, лимиты, примеры и ошибки поддерживать на странице API keys. Внутренние cron/demo/AJAX endpoints не входят в публичный каталог.

## Vilmed

Модуль: `vilmed.ru/local/modules/titlo.relevance/`. Поля: товар `PREVIEW_TEXT` + `DETAIL_TEXT`, категория `DESCRIPTION` (IB 24).
