<?php

return [

    // Провайдер по умолчанию, пока в админке не выбран другой (app_settings: ai.provider)
    'provider' => env('AI_PROVIDER', 'proxyapi'),

    // Сервисная модель для фоновых задач (название чата и т.п.), пока в админке не выбрана другая
    // (app_settings: ai.service_model). Быстрая и дешёвая, без рассуждений по умолчанию
    'service_model' => env('AI_SERVICE_MODEL', 'claude-haiku-5-5'),

    // Go-гейтвей стримит ответы: забирает задание из Redis по одноразовому токену
    // и по завершении вызывает внутренний эндпоинт Laravel с этим секретом
    'gateway' => [
        'secret' => env('GATEWAY_SECRET'),
        'stream_ttl' => 120,
    ],

    'providers' => [
        'proxyapi' => [
            'url' => env('PROXY_API_URL', 'https://api.proxyapi.ru/v1'),
            'key' => env('PROXY_API_KEY'),
        ],
        'polza' => [
            'url' => env('POLZA_API_URL', 'https://polza.ai/api/v1'),
            'key' => env('POLZA_API_KEY'),
            // Поиск polza:web_search, ₽ за один — для оценки, если Polza не сообщила стоимость сама
            'web_search_price' => 0.5,
        ],
    ],

    // Импорт новых моделей из каталога Polza (artisan models:import): префикс id у Polza → наш вендор,
    // в порядке приоритета; у каждого берутся самые свежие per_vendor моделей, недостающие добавляются скрытыми
    'import' => [
        'vendors' => [
            'google' => 'google',
            'anthropic' => 'anthropic',
            'x-ai' => 'xai',
            'openai' => 'openai',
            // Сильны в коде и дёшевы — для расширений в IDE (шлюз «Код»)
            'qwen' => 'qwen',
            'deepseek' => 'deepseek',
            'moonshotai' => 'moonshot',
            'z-ai' => 'zai',
        ],
        // Картинки: GPT Image, Nano Banana, Grok Image, Seedream (у Polza Seedream и Grok — под двумя префиксами)
        'image_vendors' => [
            'openai' => 'openai',
            'google' => 'google',
            'x-ai' => 'xai',
            'grok-imagine-image-2-0' => 'xai',
            'bytedance' => 'bytedance',
            'seedream' => 'bytedance',
        ],
        'per_vendor' => 10,
    ],

];
