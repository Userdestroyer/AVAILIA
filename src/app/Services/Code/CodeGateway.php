<?php

namespace App\Services\Code;

use App\Enums\AiModelType;
use App\Enums\Capability;
use App\Enums\UsageScope;
use App\Models\ApiKey;
use App\Models\CodeRequest;
use App\Models\Provider;
use App\Models\ProviderModel;
use App\Models\User;
use App\Services\Ai\ProviderRegistry;
use App\Services\Limits\Money;
use App\Services\Limits\UsageMeter;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Шлюз «Код»: расширения в IDE ходят к моделям через AVAILIA — Go-гейтвей держит соединение,
 * а здесь проверяется ключ и лимит, выбирается модель и учитывается расход (сфера «Код»).
 * Модели — включённые в AVAILIA текстовые, у Polza: она принимает и OpenAI, и Anthropic формат.
 */
class CodeGateway
{
    public function __construct(
        private UsageMeter $meter,
        private ProviderRegistry $providers,
    ) {}

    /**
     * Действующий ключ по его секрету (только хэш — сам ключ нигде не хранится).
     */
    public function key(string $secret): ?ApiKey
    {
        if (! str_starts_with($secret, ApiKey::PREFIX)) {
            return null;
        }

        $key = ApiKey::where('hash', ApiKey::hashOf($secret))->whereNull('revoked_at')->with('user')->first();
        // Отметка «когда пользовались» — не чаще раза в минуту, без записи на каждый запрос
        if ($key && (! $key->last_used_at || $key->last_used_at->lt(now()->subMinute()))) {
            $key->forceFill(['last_used_at' => now()])->saveQuietly();
        }

        return $key;
    }

    /**
     * @return array{kind: string, resets_at: \Carbon\CarbonInterface}|null исчерпанное окно
     */
    public function exceeded(User $user): ?array
    {
        return $this->meter->check($user, UsageScope::Code);
    }

    /**
     * Модель по имени, как его прислало расширение: id у Polza («anthropic/claude-sonnet-5.5»), наш slug
     * («claude-sonnet-5-5»), с датой версии или без. Claude Code сам подставляет имена вроде
     * «claude-haiku-4-5-20251001» — такие ведём на включённую модель того же семейства.
     */
    public function resolve(string $requested): ?ProviderModel
    {
        $offers = $this->offers();
        $needle = strtolower(trim($requested));
        $normal = fn (string $id) => preg_replace('/-\d{8}$/', '', str_replace('.', '-', strtolower(Str::afterLast($id, '/'))));

        return $offers->first(fn (ProviderModel $offer) => strtolower($offer->external_id) === $needle)
            ?? $offers->first(fn (ProviderModel $offer) => $normal($offer->external_id) === $normal($needle) || $normal($offer->aiModel->slug) === $normal($needle))
            ?? $this->sameFamily($offers, $normal($needle));
    }

    /**
     * Включённые модели — для списка моделей в расширении (GET /v1/models).
     *
     * @return Collection<int, ProviderModel>
     */
    public function offers(): Collection
    {
        return ProviderModel::where('provider_id', Provider::where('slug', 'polza')->value('id'))
            ->where('is_active', true)
            ->whereHas('aiModel', fn ($query) => $query->where('type', AiModelType::Text)->where('is_active', true))
            ->with(['aiModel.vendor', 'capabilities'])
            ->get()
            ->sortBy(fn (ProviderModel $offer) => [$offer->aiModel->vendor->sort, $offer->aiModel->sort])
            ->values();
    }

    /**
     * Годится ли модель агенту в IDE: вызывает инструменты и держит контекст проекта (от 128K; неизвестный — не судим).
     */
    public static function fitsCode(ProviderModel $offer): bool
    {
        return $offer->supports(Capability::Tools) && ($offer->context_length === null || $offer->context_length >= 128_000);
    }

    /**
     * Итог запроса от гейтвея: стоимость (что сообщила Polza, иначе по расценкам, иначе оценка) — в лимит «Код»,
     * метаданные — в журнал. Содержимого запроса и ответа здесь нет и не бывает.
     *
     * @param  array{api_key_id: int, ai_model_id: int, format: string, status: string, usage?: ?array, error?: ?string, ttft_ms?: ?int, duration_ms?: ?int}  $result
     */
    public function record(ApiKey $key, ProviderModel $offer, array $result): CodeRequest
    {
        $provider = $this->providers->provider('polza');
        $raw = $result['usage'] ?? [];
        $usage = $provider->parseUsage($raw, $result['format']);
        $reported = $raw ? $provider->reportedCost($raw) : null;
        $cost = $reported['amount'] ?? ($raw ? $offer->calculateCost($usage->input, $usage->output, $usage->cacheRead, $usage->cacheWrite) : null);
        $estimated = false;

        // Ответ был, а цену не узнали — оценка: иначе через модель без расценок лимит обходился бы
        if ($cost === null && $raw) {
            $cost = ProviderModel::estimateCost($offer, $usage);
            $estimated = true;
        }

        $request = $key->user->codeRequests()->create([
            'api_key_id' => $key->id,
            'ai_model_id' => $offer->ai_model_id,
            'format' => $result['format'],
            'status' => $result['status'],
            'input_tokens' => $usage->input,
            'output_tokens' => $usage->output,
            'cache_read_tokens' => $usage->cacheRead,
            'cache_write_tokens' => $usage->cacheWrite,
            'cost' => $cost,
            'cost_currency' => $reported['currency'] ?? $offer->price_currency ?? 'RUB',
            'estimated' => $estimated,
            'ttft_ms' => $result['ttft_ms'] ?? null,
            'duration_ms' => $result['duration_ms'] ?? null,
            'error' => isset($result['error']) ? Str::limit($result['error'], 290) : null,
        ]);

        if ($cost !== null) {
            $this->meter->charge($key->user, UsageScope::Code, Money::toRub($cost, $request->cost_currency, now()), $request, $estimated);
        }

        return $request;
    }

    /**
     * @param  Collection<int, ProviderModel>  $offers
     */
    private function sameFamily(Collection $offers, string $name): ?ProviderModel
    {
        if (! str_starts_with($name, 'claude')) {
            return null;
        }

        foreach (['opus', 'sonnet', 'haiku', 'fable'] as $family) {
            if (str_contains($name, $family)) {
                return $offers->first(fn (ProviderModel $offer) => $offer->aiModel->vendor->slug === 'anthropic' && str_contains($offer->aiModel->slug, $family));
            }
        }

        return null;
    }
}
