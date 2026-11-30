<?php

namespace Tests\Feature;

use App\Enums\Capability;
use App\Enums\UsageScope;
use App\Models\ApiKey;
use App\Models\CodeRequest;
use App\Models\Plan;
use App\Models\ProviderModelCapability;
use App\Models\User;
use App\Models\UsageWindow;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestDox;
use Tests\TestCase;

class CodeGatewayTest extends TestCase
{
    use RefreshDatabase;

    protected string $seeder = DatabaseSeeder::class;

    protected bool $seed = true;

    private const SECRET = ['X-Gateway-Secret' => 'gateway-secret'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['ai.gateway.secret' => 'gateway-secret']);
    }

    #[Group('D1')]
    #[TestDox('Ключ показывается один раз и хранится хэшем; чужой ключ не отозвать; отозванный шлюз не пускает')]
    public function test_keys_are_shown_once_and_isolated(): void
    {
        $owner = User::factory()->create();
        $created = $this->actingAs($owner)->postJson('/code/keys', ['name' => 'Cline'])->assertCreated();
        $secret = $created->json('secret');

        $this->assertStringStartsWith('av_', $secret);
        $this->assertSame(ApiKey::hashOf($secret), ApiKey::sole()->hash);
        $this->get('/code')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('keys.0.name', 'Cline')
            ->missing('keys.0.hash')
            ->missing('secret'));

        $this->actingAs(User::factory()->create())->deleteJson('/code/keys/'.$created->json('key.id'))->assertNotFound();
        $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => 'claude-sonnet-5-5'], self::SECRET)->assertOk();

        $this->actingAs($owner)->deleteJson('/code/keys/'.$created->json('key.id'))->assertNoContent();
        $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => 'claude-sonnet-5-5'], self::SECRET)->assertUnauthorized();
        // Без секрета гейтвея внутренние адреса закрыты
        $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => 'claude-sonnet-5-5'])->assertForbidden();
    }

    public static function models(): array
    {
        return [
            'id у Polza' => ['anthropic/claude-sonnet-5.5', 'anthropic/claude-sonnet-5.5'],
            'наш slug' => ['claude-sonnet-5-5', 'anthropic/claude-sonnet-5.5'],
            // Claude Code сам подставляет имена с датой — ведём на включённую модель того же семейства
            'имя Claude Code с датой' => ['claude-haiku-4-5-20251001', 'anthropic/claude-haiku-5.5'],
            'чужая модель' => ['gpt-unknown', null],
            // Агенту нужны инструменты, а модель их не умеет — отказ сразу, а не текст вместо действий
            'без инструментов' => ['claude-sonnet-5-5', null, true],
        ];
    }

    #[Group('D1')]
    #[DataProvider('models')]
    #[TestDox('Шлюз пускает только включённые в AVAILIA модели — по id Polza, slug или семейству Claude; Claude — с точками кэша; агенту — только модели с инструментами')]
    public function test_model_resolution(string $requested, ?string $expected, bool $withoutTools = false): void
    {
        [, $secret] = ApiKey::issue(User::factory()->create(), 'Claude Code');
        if ($withoutTools) {
            ProviderModelCapability::where('capability', Capability::Tools)->delete();
        }

        $response = $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => $requested, 'tools' => true], self::SECRET);

        match (true) {
            $withoutTools => $response->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'не вызывает инструменты')),
            $expected === null => $response->assertNotFound()->assertJsonPath('message', fn ($m) => str_contains($m, 'не включена')),
            default => $response->assertOk()->assertJsonPath('model', $expected)->assertJsonPath('cache_points', true),
        };
    }

    #[Group('D1')]
    #[TestDox('Расход запроса — в сферу «Код» (не в текст), в журнале только метаданные; исчерпан бюджет «Код» — шлюз отказывает')]
    public function test_usage_goes_to_code_budget(): void
    {
        $user = User::factory()->create();
        [$key, $secret] = ApiKey::issue($user, 'Cline');
        $grant = $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => 'claude-sonnet-5-5'], self::SECRET)->json();

        $this->postJson('/internal/code/usage', [
            'api_key_id' => $key->id,
            'ai_model_id' => $grant['ai_model_id'],
            'format' => 'chat',
            'status' => 'done',
            'usage' => ['prompt_tokens' => 12000, 'completion_tokens' => 300, 'prompt_tokens_details' => ['cached_tokens' => 10000], 'cost_rub' => 1.25],
            'ttft_ms' => 800,
            'duration_ms' => 4000,
        ], self::SECRET)->assertOk();

        $request = CodeRequest::sole();
        $this->assertSame([2000, 300, 10000, '1.25000000'], [$request->input_tokens, $request->output_tokens, $request->cache_read_tokens, $request->cost]);
        $this->assertEqualsCanonicalizing(['1.2500', '1.2500'], UsageWindow::where('user_id', $user->id)->where('scope', UsageScope::Code)->pluck('spent')->map(fn ($v) => number_format((float) $v, 4))->all());
        $this->assertSame(0, UsageWindow::where('user_id', $user->id)->where('scope', UsageScope::Text)->count());
        $this->actingAs($user)->get('/code')->assertInertia(fn (AssertableInertia $page) => $page
            ->where('requests.0.rub', 1.25)
            ->where('budget.session.spent', 1.25));

        // Бюджет сессии исчерпан — следующий запрос не пройдёт
        $user->effectivePlan()->update(['code_monthly' => 1]);
        $this->postJson('/internal/code/authorize', ['key' => $secret, 'model' => 'claude-sonnet-5-5'], self::SECRET)->assertTooManyRequests();
    }
}
