<?php

namespace App\Http\Controllers\Internal;

use App\Enums\Capability;
use App\Http\Controllers\Controller;
use App\Models\ApiKey;
use App\Models\Provider;
use App\Models\ProviderModel;
use App\Models\UsageWindow;
use App\Services\Code\CodeGateway;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Шлюз «Код» глазами Go-гейтвея: можно ли этому ключу этот запрос, какие модели есть, сколько стоил запрос.
 * Ключ приходит в теле, а не в адресе — не попадает в логи веб-сервера.
 */
class CodeController extends Controller
{
    public function check(Request $request, CodeGateway $gateway): JsonResponse
    {
        $validated = $request->validate([
            'key' => ['required', 'string', 'max:200'],
            'model' => ['required', 'string', 'max:200'],
            // Запрос с инструментами (агент читает файлы, запускает команды)
            'tools' => ['boolean'],
        ]);

        $key = $gateway->key($validated['key']);
        if (! $key) {
            return $this->error(401, 'Ключ AVAILIA не найден или отозван — создайте новый во вкладке «Код».');
        }

        if ($exceeded = $gateway->exceeded($key->user)) {
            $window = $exceeded['kind'] === UsageWindow::SESSION ? 'сессии' : 'недели';
            $at = $exceeded['resets_at']->copy()->timezone(config('app.display_timezone', 'Europe/Moscow'))->format('d.m H:i');

            return $this->error(429, "Бюджет «Код» на эту {$window} исчерпан — восстановится {$at} (МСК).");
        }

        $offer = $gateway->resolve($validated['model']);
        if (! $offer) {
            $available = $gateway->offers()->pluck('external_id')->take(12)->implode(', ');

            return $this->error(404, "Модель «{$validated['model']}» не включена в AVAILIA. Доступны: {$available}.");
        }

        // Агенту нужны инструменты — модель без них ответит текстом вместо действий; лучше сказать сразу
        if ($request->boolean('tools') && ! $offer->supports(Capability::Tools)) {
            $fits = $gateway->offers()->filter(fn ($o) => CodeGateway::fitsCode($o))->pluck('external_id')->take(8)->implode(', ');

            return $this->error(422, "{$offer->aiModel->name} не вызывает инструменты — агенту не подойдёт. Для кода: {$fits}.");
        }

        return response()->json([
            'user_id' => $key->user_id,
            'api_key_id' => $key->id,
            'ai_model_id' => $offer->ai_model_id,
            'model' => $offer->external_id,
            // Claude кэширует только по явным точкам — гейтвей поставит их, если клиент не поставил
            'cache_points' => $offer->aiModel->vendor->slug === 'anthropic',
        ]);
    }

    /**
     * Список моделей в формате OpenAI (GET /v1/models) — расширение подставит их в выбор.
     */
    public function models(Request $request, CodeGateway $gateway): JsonResponse
    {
        $request->validate(['key' => ['required', 'string', 'max:200']]);
        if (! $gateway->key($request->string('key'))) {
            return $this->error(401, 'Ключ AVAILIA не найден или отозван.');
        }

        return response()->json([
            'object' => 'list',
            'data' => $gateway->offers()->map(fn (ProviderModel $offer) => [
                'id' => $offer->external_id,
                'object' => 'model',
                'created' => $offer->aiModel->created_at?->timestamp ?? 0,
                'owned_by' => $offer->aiModel->vendor->slug,
                'display_name' => $offer->aiModel->name,
                'context_length' => $offer->context_length,
            ])->values(),
        ]);
    }

    public function usage(Request $request, CodeGateway $gateway): JsonResponse
    {
        $result = $request->validate([
            'api_key_id' => ['required', 'integer'],
            'ai_model_id' => ['required', 'integer'],
            'format' => ['required', 'in:chat,messages'],
            'status' => ['required', 'in:done,failed,cancelled'],
            'usage' => ['nullable', 'array'],
            'error' => ['nullable', 'string'],
            'ttft_ms' => ['nullable', 'integer', 'min:0'],
            'duration_ms' => ['nullable', 'integer', 'min:0'],
        ]);

        // Ключ могли отозвать, пока шёл ответ, — расход всё равно его владельца
        $key = ApiKey::with('user')->findOrFail($result['api_key_id']);
        $offer = ProviderModel::where('ai_model_id', $result['ai_model_id'])
            ->where('provider_id', Provider::where('slug', 'polza')->value('id'))
            ->with('aiModel.vendor')
            ->firstOrFail();

        $record = $gateway->record($key, $offer, $result);

        return response()->json(['id' => $record->id]);
    }

    private function error(int $status, string $message): JsonResponse
    {
        return response()->json(['message' => $message], $status);
    }
}
