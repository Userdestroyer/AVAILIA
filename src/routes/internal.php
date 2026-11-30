<?php

use App\Http\Controllers\Internal\CodeController;
use App\Http\Controllers\Internal\GatewayController;
use App\Http\Middleware\VerifyGatewaySecret;
use Illuminate\Support\Facades\Route;

// withTrashed: если юзер успел удалить вопрос, ответ всё равно сохраним и учтём его стоимость
Route::post('/gateway/messages/{message}/complete', [GatewayController::class, 'complete'])->withTrashed();

// Шлюз «Код»: расширения в IDE → гейтвей → Polza
Route::middleware(VerifyGatewaySecret::class)->prefix('code')->group(function () {
    Route::post('/authorize', [CodeController::class, 'check']);
    Route::post('/models', [CodeController::class, 'models']);
    Route::post('/usage', [CodeController::class, 'usage']);
});
