<?php

namespace App\Http\Controllers;

use App\Enums\UsageScope;
use App\Models\ApiKey;
use App\Models\CodeRequest;
use App\Services\Code\CodeGateway;
use App\Services\Limits\Money;
use App\Services\Limits\UsageMeter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Вкладка «Код»: расширения в IDE через шлюз AVAILIA — бюджет, ключи, как подключить, последние запросы.
 */
class CodeController extends Controller
{
    // Ключей у одного юзера — с запасом на все устройства и расширения
    private const MAX_KEYS = 20;

    public function index(Request $request, UsageMeter $meter, CodeGateway $gateway): Response
    {
        $user = $request->user();

        return Inertia::render('Code/Index', [
            'budget' => $meter->summary($user)[UsageScope::Code->value],
            'keys' => $user->apiKeys()->whereNull('revoked_at')->latest()->get()->map->present(),
            // Журнал обновляется сам, пока вкладка открыта, — «отправил запрос, посмотрел цену»
            'requests' => fn () => $user->codeRequests()->with('aiModel:id,name', 'apiKey:id,name')->latest('id')->limit(50)->get()
                ->map(fn (CodeRequest $row) => [
                    ...$row->only('id', 'format', 'status', 'input_tokens', 'output_tokens', 'cache_read_tokens', 'cache_write_tokens', 'estimated', 'ttft_ms', 'duration_ms', 'error'),
                    'model' => $row->aiModel?->name,
                    'key' => $row->apiKey?->name,
                    'rub' => $row->cost === null ? null : round((float) Money::toRub($row->cost, $row->cost_currency, $row->created_at), 4),
                    'created_at' => $row->created_at?->toIso8601String(),
                ]),
            // Что можно указать в расширении: id у Polza; для Claude Code — наш slug
            'models' => $gateway->offers()->map(fn ($offer) => [
                'id' => $offer->external_id,
                'slug' => $offer->aiModel->slug,
                'name' => $offer->aiModel->name,
                'vendor' => $offer->aiModel->vendor->slug,
                'context' => $offer->context_length,
                // Инструменты и контекст от 128K — годится агенту
                'code' => CodeGateway::fitsCode($offer),
            ])->sortByDesc('code')->values(),
            // Адрес шлюза — тот, по которому открыта страница: работает и в локальной сети, и на проде
            'gatewayUrl' => $request->getSchemeAndHttpHost().'/gw',
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $user = $request->user();

        if ($user->apiKeys()->whereNull('revoked_at')->count() >= self::MAX_KEYS) {
            return response()->json(['message' => 'Ключей уже '.self::MAX_KEYS.' — отзовите ненужные.'], 422);
        }

        [$key, $secret] = ApiKey::issue($user, trim($validated['name']));

        // Сам ключ — один раз, в ответе на создание; дальше его нигде не увидеть
        return response()->json(['key' => $key->present(), 'secret' => $secret], 201);
    }

    /**
     * Отозвать: шлюз перестаёт принимать ключ сразу. Чужой — 404.
     */
    public function destroy(Request $request, string $key): HttpResponse
    {
        $request->user()->apiKeys()->whereNull('revoked_at')->findOrFail($key)->update(['revoked_at' => now()]);

        return response()->noContent();
    }
}
