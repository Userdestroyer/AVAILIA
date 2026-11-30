<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Инструменты (tools) у уже подключённых текстовых моделей Claude, GPT, Gemini, Grok — все их умеют.
     * Без отметки шлюз «Код» не пустил бы к ним агента до ближайшего models:import.
     */
    public function up(): void
    {
        $offers = DB::table('provider_models')
            ->join('ai_models', 'ai_models.id', '=', 'provider_models.ai_model_id')
            ->join('vendors', 'vendors.id', '=', 'ai_models.vendor_id')
            ->where('ai_models.type', 'text')
            ->whereIn('vendors.slug', ['anthropic', 'google', 'xai', 'openai'])
            ->whereNotExists(fn ($query) => $query->from('provider_model_capabilities')
                ->whereColumn('provider_model_capabilities.provider_model_id', 'provider_models.id')
                ->where('capability', 'tools'))
            ->pluck('provider_models.id');

        DB::table('provider_model_capabilities')->insert($offers->map(fn ($id) => [
            'provider_model_id' => $id,
            'capability' => 'tools',
            'created_at' => now(),
            'updated_at' => now(),
        ])->all());
    }

    public function down(): void
    {
        DB::table('provider_model_capabilities')->where('capability', 'tools')->delete();
    }
};
