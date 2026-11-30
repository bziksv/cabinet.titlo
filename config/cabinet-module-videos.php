<?php

return [
    /*
    | Обучающие ролики модулей без YouTube.
    | Файлы лежат один раз на витрине (titlo.ru/media/module-videos/), кабинет
    | только ссылается на них — без второй копии ~1 ГБ.
    | false — старый fallback на YouTube iframe_api.
    */
    'enabled' => env('CABINET_MODULE_VIDEOS_ENABLED', true),

    /*
    | Базовый origin медиа (без хвостового /). Пусто — искать mp4/jpg в
    | public/media/module-videos/ на этом же хосте (legacy / локальный офлайн).
    */
    'base_url' => rtrim((string) env('CABINET_MODULE_VIDEOS_BASE_URL', 'https://titlo.ru'), '/'),
];
