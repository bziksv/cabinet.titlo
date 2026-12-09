<section class="mt-4" id="api-reference" aria-labelledby="api-reference-heading">
    <h2 class="h4" id="api-reference-heading">Справочник API</h2>
    <p class="text-secondary">Публичное API v1: релевантность и генерация текстов. Остальные модули кабинета не объявлены здесь как публичное API. Внутренние AJAX, cron и демо-запросы не предназначены для интеграций по ключу.</p>
    <nav class="d-flex flex-wrap gap-3 mb-3" aria-label="Разделы API">
        <a href="#api-start">Быстрый старт</a><a href="#api-methods">Все методы</a><a href="#api-limits">Лимиты и ошибки</a>
    </nav>
    <div class="card mb-3" id="api-start"><div class="card-body">
        <h3 class="h5">Авторизация и быстрый старт</h3>
        <p>Базовый адрес: <code>{{ url('/api/v1') }}</code></p>
        <p>Для каждого запроса: <code>Authorization: Bearer YOUR_API_KEY</code> и <code>Accept: application/json</code>. Для JSON-тела добавьте <code>Content-Type: application/json</code>. Cookies кабинета и CSRF-токен не нужны. Ключ работает с данными своего владельца; чтение данных другого пользователя возвращает 404.</p>
        <p>Новые ключи на этой странице имеют права <code>relevance</code> и <code>ai</code>. Храните ключ на сервере интеграции, не в браузерном JavaScript и не в URL. Полный ключ показывается один раз; при утрате создайте новый, старый отзовите.</p>
        @php
            $apiBase = url('/api/v1');
            $samplePayload = json_encode(['url' => 'https://example.com/catalog/', 'phrase' => 'медицинское оборудование', 'engine' => 'yandex', 'region' => '213', 'top' => 20], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $curlExample = "curl -X POST '" . $apiBase . "/relevance/analyses'\n"
                . "  -H 'Authorization: Bearer YOUR_API_KEY'\n"
                . "  -H 'Accept: application/json'\n"
                . "  -H 'Content-Type: application/json'\n"
                . "  -d '" . $samplePayload . "'";
            $curlExample = str_replace("\n", " ".chr(92)."\n", $curlExample);
        @endphp
        <pre class="bg-light border rounded p-3 text-dark" style="white-space:pre-wrap;overflow-wrap:anywhere"><code>{{ $curlExample }}</code></pre>
        <p>Ответ HTTP 202: <code>{"analysis_id":"UUID","status":"queued"}</code>. Это принятие в обработку, не готовый результат.</p>
        <ol><li>Сохраните <code>analysis_id</code>.</li><li>Запрашивайте <code>GET /relevance/analyses/{analysis_id}</code> до <code>done</code> или <code>failed</code>.</li><li>При <code>done</code> возьмите числовой <code>history_id</code> и получите <code>GET /relevance/histories/{history_id}</code>.</li></ol>
        <p class="small text-secondary mb-0">UUID анализа и числовой ID истории — разные идентификаторы. Не повторяйте POST при каждом опросе. После сетевого обрыва не гарантируется универсальная идемпотентность всех операций.</p>
    </div></div>
    <div id="api-methods"><h3 class="h5">Все методы публичного API v1</h3>
        @foreach(config('integration_api_docs', []) as $endpoint)
            <details class="card mb-2">
                <summary class="card-header py-3" style="cursor:pointer;overflow-wrap:anywhere"><span class="badge bg-secondary me-2">{{ $endpoint['method'] }}</span><code>{{ $endpoint['path'] }}</code><span class="d-block small mt-1">{{ $endpoint['title'] }}</span></summary>
                <div class="card-body"><h4 class="h6">Параметры</h4><p>{{ $endpoint['params'] }}</p><h4 class="h6">Ответ</h4><p class="mb-0">{{ $endpoint['response'] }}</p></div>
            </details>
        @endforeach
    </div>
    <div class="card mt-3" id="api-limits"><div class="card-body">
        <h3 class="h5">Лимиты, ожидание и ошибки</h3>
        <ul>
            <li>На один ключ: чтение — {{ number_format((int) config('integration_api.throttle_read_per_minute', 300), 0, '', ' ') }} запросов/мин; запись (POST/PUT/PATCH/DELETE) — {{ number_format((int) config('integration_api.throttle_write_per_minute', 60), 0, '', ' ') }} запросов/мин. Счётчики раздельные, общие для методов соответствующей группы.</li>
            <li>Пачка релевантности: до {{ number_format((int) config('integration_api.batch_max_items', 100), 0, '', ' ') }} строк. Пачка генерации фраз: до {{ min(50, max(1, (int) config('integration_api.phrase_batch_size', 30))) }} названий.</li>
            <li>Генерация: name до {{ number_format((int) config('integration_api.ai_name_max_chars', 500), 0, '', ' ') }} символов, prompt до {{ number_format((int) config('integration_api.ai_prompt_max_chars', 12000), 0, '', ' ') }}, note до {{ number_format((int) config('integration_api.ai_note_max_chars', 2000), 0, '', ' ') }}; keywords ограничиваются первыми {{ (int) config('integration_api.ai_keywords_max', 80) }} словами. Общий месячный предел запросов генерации: {{ number_format((int) config('integration_api.ai_monthly_request_limit', 50000), 0, '', ' ') }}.</li>
            <li>Сроки публичной ссылки (ttl_days): {{ implode(', ', \App\Support\RelevancePublicShareTtl::allowedDays()) }}; 0 — бессрочная. Любое недопустимое значение молча нормализуется в 30 дней.</li>
            <li>Релевантность расходует лимит владельца ключа; генерация учитывается в его аккаунте. API не обходит ограничения тарифа и доступность сбора выдачи. Длительность зависит от очереди; фиксированное время готовности не гарантируется.</li>
        </ul>
        <dl class="mb-0">
            <dt>401 · unauthorized</dt><dd>Отсутствует, неверен или отозван ключ.</dd>
            <dt>403 · forbidden</dt><dd>Ключ не имеет права на группу методов.</dd>
            <dt>404 · not_found</dt><dd>Объект не найден либо принадлежит другому пользователю.</dd>
            <dt>422 · ошибка входных данных</dt><dd>Проверьте error/message и параметры. В разных методах error может быть validation_error либо текст причины.</dd>

            <dt>429 · rate_limited / relevance_limit_exhausted / ai_monthly_limit_exhausted</dt><dd>При rate_limited ответ содержит retry_after в секундах — выдержите паузу. Исчерпание месячного лимита не исправляется частыми повторами.</dd>
            <dt>500 · server_error</dt><dd>Сохраните request_id, если он есть в ответе, время запроса и ID операции для поддержки. Не передавайте полный API-ключ.</dd>
        </dl>
    </div></div>
</section>
