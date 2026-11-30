<?php

use App\Enums\PlanCode;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Код (расширения в IDE через шлюз) — своя статья расходов: ₽ в месяц, окна «сессия + неделя»
        Schema::table('plans', function (Blueprint $table) {
            $table->decimal('code_monthly', 12, 2)->nullable()->after('agent_monthly');
        });
        DB::table('plans')->where('code', PlanCode::Promo->value)->update(['code_monthly' => 100]);
        DB::table('plans')->where('code', PlanCode::Custom->value)->update(['code_monthly' => 1500]);

        // Ключи для расширений: показываются один раз, в базе — только хэш
        Schema::create('api_keys', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // Начало ключа — узнать его в списке («av_3f9a…»)
            $table->string('prefix', 16);
            $table->char('hash', 64)->unique();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index('user_id');
        });

        // Журнал запросов через шлюз — только метаданные: ни промптов, ни кода, ни ответов
        Schema::create('code_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('api_key_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_model_id')->nullable()->constrained()->nullOnDelete();
            $table->string('format', 16);
            $table->string('status', 16);
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('cache_read_tokens')->default(0);
            $table->unsignedInteger('cache_write_tokens')->default(0);
            $table->decimal('cost', 14, 8)->nullable();
            $table->char('cost_currency', 3)->default('RUB');
            // Стоимость не сообщили и расценок нет — в лимит пошла оценка
            $table->boolean('estimated')->default(false);
            $table->unsignedInteger('ttft_ms')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('error', 300)->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('code_requests');
        Schema::dropIfExists('api_keys');
        Schema::table('plans', fn (Blueprint $table) => $table->dropColumn('code_monthly'));
    }
};
