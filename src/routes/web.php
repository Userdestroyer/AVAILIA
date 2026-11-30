<?php

use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Admin\LimitsController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\CodeController;
use App\Http\Controllers\ContextController;
use App\Http\Controllers\FileController;
use App\Http\Controllers\ImageController;
use App\Http\Controllers\MessageController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TextController;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/text');

Route::middleware('guest')->group(function () {
    Route::get('/login', [LoginController::class, 'create'])->name('login');
    Route::post('/login', [LoginController::class, 'store']);
});

Route::middleware('auth')->group(function () {
    Route::get('/text', [TextController::class, 'index'])->name('text');
    Route::get('/text/{chat}', [TextController::class, 'show'])->name('text.chat');
    Route::delete('/text/{chat}', [TextController::class, 'destroy'])->name('text.chat.destroy');
    Route::post('/text/messages', [MessageController::class, 'store'])->name('text.messages');

    // Картриджи контекста «Обо мне» — редактируются в модалке профиля
    Route::get('/context/plates', [ContextController::class, 'index'])->name('context.plates');
    Route::post('/context/plates', [ContextController::class, 'store'])->name('context.plates.store');
    Route::patch('/context/plates/{plate}', [ContextController::class, 'update'])->name('context.plates.update');
    Route::delete('/context/plates/{plate}', [ContextController::class, 'destroy'])->name('context.plates.destroy');
    Route::delete('/text/messages/{message}', [MessageController::class, 'destroy'])->name('text.messages.destroy');
    Route::post('/text/messages/{message}/metrics', [MessageController::class, 'metrics'])->name('text.messages.metrics');
    Route::post('/text/messages/{message}/regenerate', [MessageController::class, 'regenerate'])->name('text.messages.regenerate');
    Route::patch('/text/messages/{message}/current', [MessageController::class, 'select'])->name('text.messages.current');
    Route::get('/text/messages/{message}/context', [MessageController::class, 'context'])->name('text.messages.context');
    // Режимы — пока заглушки; переключение без перезагрузки страницы (Inertia)
    Route::get('/files', [FileController::class, 'index'])->name('files.index');
    Route::post('/files', [FileController::class, 'store'])->name('files.store');
    Route::get('/files/{file}', [FileController::class, 'show'])->whereUuid('file')->name('files.show');
    Route::get('/files/{file}/thumb', [FileController::class, 'thumb'])->whereUuid('file')->name('files.thumb');

    Route::get('/images', [ImageController::class, 'index'])->name('images');
    Route::get('/images/{chat}', [ImageController::class, 'show'])->whereUuid('chat')->name('images.chat');
    Route::post('/images/messages', [ImageController::class, 'store'])->name('images.messages');
    Route::get('/images/messages/{message}', [ImageController::class, 'status'])->name('images.messages.status');
    Route::get('/code', [CodeController::class, 'index'])->name('code');
    Route::post('/code/keys', [CodeController::class, 'store'])->name('code.keys.store');
    Route::delete('/code/keys/{key}', [CodeController::class, 'destroy'])->whereNumber('key')->name('code.keys.destroy');
    Route::inertia('/video', 'Mode/Placeholder', ['mode' => 'video'])->name('video');
    Route::inertia('/audio', 'Mode/Placeholder', ['mode' => 'audio'])->name('audio');
    Route::middleware('can:admin')->prefix('admin')->name('admin.')->group(function () {
        Route::get('/', [AdminController::class, 'index'])->name('index');
        Route::put('/provider', [AdminController::class, 'activate'])->name('provider');
        Route::put('/service-model', [AdminController::class, 'serviceModel'])->name('service-model');
        Route::patch('/plans/{plan}', [LimitsController::class, 'updatePlan'])->name('plans.update');
        Route::patch('/users/{user}', [LimitsController::class, 'updateUser'])->name('users.update');
        Route::post('/users/{user}/tokens', [LimitsController::class, 'grantTokens'])->name('users.tokens');
        Route::post('/models', [AdminController::class, 'storeModel'])->name('models.store');
        Route::patch('/models/{model}', [AdminController::class, 'updateModel'])->name('models.update');
        Route::put('/providers/{provider:slug}/models/{model}', [AdminController::class, 'upsertOffering'])->name('offerings.upsert');
        Route::delete('/providers/{provider:slug}/models/{model}', [AdminController::class, 'destroyOffering'])->name('offerings.destroy');
        Route::post('/providers/polza/sync', [AdminController::class, 'syncPolza'])->name('polza.sync');
    });

    Route::patch('/settings', [SettingsController::class, 'update'])->name('settings');
    Route::post('/logout', [LoginController::class, 'destroy'])->name('logout');
});
