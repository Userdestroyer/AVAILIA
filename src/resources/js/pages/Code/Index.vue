<script setup>
import { Head, router, usePage } from '@inertiajs/vue3';
import { Check, Copy, KeyRound, Plus, Trash2, TriangleAlert, Zap } from 'lucide-vue-next';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import AppLayout from '@/layouts/AppLayout.vue';
import ModeShell from '@/components/ModeShell.vue';
import { copyText } from '@/lib/clipboard';
import { formatEnergy } from '@/lib/format';
import { deleteJson, postJson } from '@/lib/http';

/**
 * Код: расширения в IDE (Cline, Claude Code…) ходят к моделям через шлюз AVAILIA.
 * Бюджет «Код», ключи, как подключить и последние запросы — обновляются сами, пока вкладка открыта.
 */
defineOptions({ layout: AppLayout });

const props = defineProps({
    budget: { type: Object, required: true },
    keys: { type: Array, default: () => [] },
    requests: { type: Array, default: () => [] },
    models: { type: Array, default: () => [] },
    gatewayUrl: { type: String, required: true },
});

const page = usePage();
const rate = computed(() => page.props.energyRate ?? 10);
const energy = (rub) => formatEnergy(rub * rate.value);
const rub = (value) => `${Number(value).toLocaleString('ru', { maximumFractionDigits: 4 })} ₽`;

// ── Бюджет ─────────────────────────────────────────────
const WINDOWS = [
    { kind: 'session', label: 'Сессия' },
    { kind: 'week', label: 'Неделя' },
];
const percent = (w) => (w?.limit ? Math.min(100, (w.spent / w.limit) * 100) : 0);
const tone = (p) => (p >= 90 ? 'var(--color-hot)' : p >= 70 ? '#f5b84a' : 'var(--color-cool)');
const resets = (w) => (w?.resets_at ? `сброс ${new Date(w.resets_at).toLocaleString('ru', { weekday: 'short', hour: '2-digit', minute: '2-digit' })}` : 'окно начнётся с первого запроса');

// ── Ключи ──────────────────────────────────────────────
const keys = ref([...props.keys]);
const name = ref('');
const creating = ref(false);
const issued = ref(null); // { name, secret } — показывается один раз
const error = ref(null);

const create = async () => {
    const value = name.value.trim() || 'Расширение';
    creating.value = true;
    error.value = null;
    try {
        const { key, secret } = await postJson('/code/keys', { name: value });
        keys.value = [key, ...keys.value];
        issued.value = { name: key.name, secret };
        name.value = '';
    } catch (e) {
        error.value = e.message;
    } finally {
        creating.value = false;
    }
};

// Отозвать — вторым кликом; убираем сразу, не вышло — возвращаем
const confirming = ref(null);
const revoke = async (key) => {
    if (confirming.value !== key.id) {
        confirming.value = key.id;
        setTimeout(() => confirming.value === key.id && (confirming.value = null), 3000);
        return;
    }
    const snapshot = [...keys.value];
    keys.value = keys.value.filter((k) => k.id !== key.id);
    try {
        await deleteJson(`/code/keys/${key.id}`);
    } catch (e) {
        keys.value = snapshot;
        error.value = e.message;
    }
};

const copied = ref(null);
const copy = async (id, text) => {
    try {
        await copyText(text);
        copied.value = id;
        setTimeout(() => copied.value === id && (copied.value = null), 1200);
    } catch {
        // Буфер недоступен — текст на экране, его можно выделить
    }
};

const ago = (iso) => {
    if (!iso) return 'ещё не использовался';
    const minutes = Math.round((Date.now() - new Date(iso).getTime()) / 60000);
    if (minutes < 1) return 'только что';
    if (minutes < 60) return `${minutes} мин назад`;
    return new Date(iso).toLocaleString('ru', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
};

// ── Подключение ────────────────────────────────────────
const CLIENTS = [
    { key: 'cline', label: 'Cline / Roo / Kilo' },
    { key: 'claude', label: 'Claude Code' },
];
const client = ref('cline');
const token = computed(() => issued.value?.secret ?? 'av_…');
const sample = computed(() => props.models.find((m) => m.vendor === 'google') ?? props.models[0]);
const claude = computed(() => props.models.find((m) => m.vendor === 'anthropic' && m.slug.includes('sonnet')) ?? props.models.find((m) => m.vendor === 'anthropic'));
const claudeSettings = computed(() => JSON.stringify({
    env: {
        ANTHROPIC_BASE_URL: props.gatewayUrl,
        ANTHROPIC_AUTH_TOKEN: token.value,
        ...(claude.value ? { ANTHROPIC_MODEL: claude.value.slug } : {}),
    },
}, null, 2));

// ── Журнал: сам обновляется, пока вкладка на виду ──────
let timer = 0;
const refresh = () => !document.hidden && router.reload({ only: ['requests', 'budget'] });
onMounted(() => (timer = setInterval(refresh, 4000)));
onBeforeUnmount(() => clearInterval(timer));

const STATUS = { done: '', failed: 'ошибка', cancelled: 'прервано' };
const tokens = (n) => (n >= 1000 ? `${(n / 1000).toLocaleString('ru', { maximumFractionDigits: 1 })}K` : n);
const seconds = (ms) => (ms == null ? '—' : `${(ms / 1000).toLocaleString('ru', { maximumFractionDigits: 1 })} с`);
</script>

<template>
    <Head title="Код" />

    <ModeShell>
        <div v-frost class="glass scrollbar-glass min-h-0 flex-1 space-y-6 overflow-y-auto rounded-[22px] p-4 md:rounded-[28px] md:p-6">
            <p v-if="error" class="text-sm text-hot-soft">{{ error }}</p>

            <!-- Бюджет -->
            <section>
                <h2 class="brand mb-3 text-[11px] text-(--accent-text)">Бюджет «Код»</h2>
                <div class="grid gap-4 md:grid-cols-2">
                    <div v-for="{ kind, label } in WINDOWS" :key="kind" class="space-y-1.5">
                        <div class="flex items-baseline justify-between text-sm">
                            <span>{{ label }}</span>
                            <span class="text-xs text-fg/60 tabular-nums" :title="budget[kind]?.limit ? `${rub(budget[kind].spent)} из ${rub(budget[kind].limit)}` : rub(budget[kind]?.spent ?? 0)">
                                <template v-if="budget[kind]?.limit">⚡ {{ energy(budget[kind].spent) }} из {{ energy(budget[kind].limit) }}</template>
                                <template v-else>без ограничений</template>
                            </span>
                        </div>
                        <div class="h-1.5 overflow-hidden rounded-full bg-fg/10">
                            <div class="h-full rounded-full transition-[width] duration-700" :style="{ width: `${percent(budget[kind])}%`, background: tone(percent(budget[kind])) }" />
                        </div>
                        <div class="text-[11px] text-fg/45">{{ resets(budget[kind]) }}</div>
                    </div>
                </div>
            </section>

            <!-- Ключи -->
            <section>
                <h2 class="brand mb-3 text-[11px] text-(--accent-text)">Ключи для расширений</h2>

                <div v-if="issued" class="glass-inset mb-3 space-y-2 rounded-2xl p-3">
                    <div class="flex items-center gap-2 text-sm">
                        <TriangleAlert class="size-4 shrink-0 text-hot-soft" :stroke-width="1.5" />
                        Ключ «{{ issued.name }}» показывается один раз — скопируйте его в расширение.
                    </div>
                    <div class="flex items-center gap-2">
                        <code class="min-w-0 flex-1 truncate rounded-xl bg-(--pre-bg) px-3 py-2 font-mono text-sm select-all">{{ issued.secret }}</code>
                        <button type="button" class="pill-active flex shrink-0 items-center gap-1.5 rounded-xl px-3 py-2 text-sm" @click="copy('secret', issued.secret)">
                            <Check v-if="copied === 'secret'" class="size-4" :stroke-width="2" />
                            <Copy v-else class="size-4" :stroke-width="1.5" />
                            Копировать
                        </button>
                    </div>
                </div>

                <form class="mb-3 flex gap-2" @submit.prevent="create">
                    <input
                        v-model="name"
                        maxlength="60"
                        placeholder="Название: «Cline на ноутбуке»"
                        class="glass-inset min-w-0 flex-1 rounded-xl px-3 py-2 text-sm outline-none placeholder:text-fg/35"
                    />
                    <button type="submit" :disabled="creating" class="glass-accent flex shrink-0 items-center gap-1.5 rounded-xl px-3 py-2 text-sm disabled:opacity-50">
                        <Plus class="size-4" :stroke-width="1.5" />
                        Создать ключ
                    </button>
                </form>

                <ul v-if="keys.length" class="space-y-1">
                    <li v-for="key in keys" :key="key.id" class="flex items-center gap-3 rounded-xl px-3 py-2 text-sm hover:bg-fg/5">
                        <KeyRound class="size-4 shrink-0 text-cool-soft" :stroke-width="1.5" />
                        <span class="min-w-0 flex-1 truncate">{{ key.name }}</span>
                        <code class="hidden font-mono text-xs text-fg/45 sm:inline">{{ key.prefix }}…</code>
                        <span class="text-xs text-fg/45">{{ ago(key.last_used_at) }}</span>
                        <button
                            type="button"
                            class="flex items-center gap-1 rounded-lg p-1.5 text-xs transition"
                            :class="confirming === key.id ? 'bg-hot/20 px-2 text-hot-soft' : 'vein hover:text-hot-soft'"
                            :title="confirming === key.id ? 'Нажмите ещё раз — ключ перестанет работать сразу' : 'Отозвать'"
                            @click="revoke(key)"
                        >
                            <Trash2 class="size-3.5" :stroke-width="1.5" />
                            <span v-if="confirming === key.id">Отозвать?</span>
                        </button>
                    </li>
                </ul>
                <p v-else class="text-sm text-fg/45">Ключей пока нет — создайте первый.</p>
            </section>

            <!-- Подключение -->
            <section>
                <h2 class="brand mb-3 text-[11px] text-(--accent-text)">Как подключить</h2>
                <div class="glass-inset mb-3 inline-flex rounded-2xl p-1">
                    <button
                        v-for="item in CLIENTS"
                        :key="item.key"
                        type="button"
                        class="rounded-xl px-3 py-1.5 text-sm transition"
                        :class="client === item.key ? 'pill-active' : 'text-fg/60 hover:text-fg'"
                        @click="client = item.key"
                    >
                        {{ item.label }}
                    </button>
                </div>

                <dl v-if="client === 'cline'" class="space-y-2 text-sm">
                    <div v-for="[label, value] in [
                        ['API Provider', 'OpenAI Compatible'],
                        ['Base URL', `${gatewayUrl}/v1`],
                        ['API Key', token],
                        ['Model ID', sample?.id ?? 'google/gemini-…'],
                    ]" :key="label" class="flex items-center gap-3">
                        <dt class="w-28 shrink-0 text-fg/55">{{ label }}</dt>
                        <dd class="flex min-w-0 flex-1 items-center gap-1">
                            <code class="min-w-0 truncate rounded-lg bg-(--pre-bg) px-2 py-1 font-mono text-[13px]">{{ value }}</code>
                            <button type="button" class="vein rounded-lg p-1.5 hover:text-fg" title="Скопировать" @click="copy(label, value)">
                                <Check v-if="copied === label" class="size-3.5 text-emerald-300" :stroke-width="2" />
                                <Copy v-else class="size-3.5" :stroke-width="1.5" />
                            </button>
                        </dd>
                    </div>
                    <p class="pt-1 text-xs text-fg/50">
                        Model ID в Cline вписывается вручную — из списка ниже. Roo и Kilo подтягивают список сами (из
                        <code class="font-mono">/v1/models</code>). Для Claude точки кэша шлюз ставит сам.
                    </p>
                    <div class="flex flex-wrap gap-1.5 pt-1">
                        <button
                            v-for="model in models"
                            :key="model.id"
                            type="button"
                            class="glass-inset flex items-center gap-1.5 rounded-lg px-2 py-1 font-mono text-xs text-fg/75 hover:text-fg"
                            :class="{ 'opacity-45': !model.code }"
                            :title="model.code ? `${model.name} — скопировать id` : `${model.name}: без инструментов или контекст меньше 128K — агенту в IDE не подойдёт`"
                            @click="copy(model.id, model.id)"
                        >
                            {{ model.id }}
                            <Check v-if="copied === model.id" class="size-3 text-emerald-300" :stroke-width="2" />
                            <Copy v-else class="size-3 opacity-50" :stroke-width="1.5" />
                        </button>
                    </div>
                </dl>

                <div v-else class="space-y-2 text-sm">
                    <p class="text-fg/60">В <code class="font-mono text-[13px]">~/.claude/settings.json</code> — работает и в терминале, и в расширении VS Code:</p>
                    <div class="relative">
                        <pre class="scrollbar-glass overflow-x-auto rounded-xl bg-(--pre-bg) p-3 font-mono text-[13px] leading-relaxed">{{ claudeSettings }}</pre>
                        <button type="button" class="vein absolute top-2 right-2 rounded-lg p-1.5 hover:text-fg" title="Скопировать" @click="copy('claude', claudeSettings)">
                            <Check v-if="copied === 'claude'" class="size-3.5 text-emerald-300" :stroke-width="2" />
                            <Copy v-else class="size-3.5" :stroke-width="1.5" />
                        </button>
                    </div>
                    <p class="text-xs text-fg/50">
                        Имена моделей Claude Code («sonnet», «haiku» с датой) шлюз сам ведёт на включённую модель того же семейства. Точки кэша Claude Code ставит сам.
                    </p>
                </div>
            </section>

            <!-- Журнал -->
            <section>
                <h2 class="brand mb-3 text-[11px] text-(--accent-text)">Последние запросы</h2>
                <div v-if="requests.length" class="overflow-x-auto">
                    <table class="w-full min-w-[40rem] text-sm">
                        <thead class="text-left text-xs text-fg/45">
                            <tr>
                                <th class="py-1.5 pr-3 font-normal">Когда</th>
                                <th class="py-1.5 pr-3 font-normal">Модель</th>
                                <th class="py-1.5 pr-3 font-normal" title="Вход · из кэша · ответ">Токены</th>
                                <th class="py-1.5 pr-3 font-normal">Цена</th>
                                <th class="py-1.5 pr-3 font-normal" title="До первого токена · весь ответ">Скорость</th>
                                <th class="py-1.5 font-normal">Ключ</th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in requests" :key="row.id" class="border-t border-fg/6" :class="{ 'text-fg/50': row.status !== 'done' }">
                                <td class="py-1.5 pr-3 text-xs whitespace-nowrap text-fg/55 tabular-nums">{{ new Date(row.created_at).toLocaleTimeString('ru', { hour: '2-digit', minute: '2-digit', second: '2-digit' }) }}</td>
                                <td class="py-1.5 pr-3">
                                    {{ row.model ?? '—' }}
                                    <span v-if="STATUS[row.status]" class="ml-1 text-xs text-hot-soft" :title="row.error ?? ''">{{ STATUS[row.status] }}</span>
                                </td>
                                <td class="py-1.5 pr-3 text-xs whitespace-nowrap tabular-nums">
                                    {{ tokens(row.input_tokens) }}<span class="text-cool-soft" title="Прочитано из кэша"> · {{ tokens(row.cache_read_tokens) }}</span> · {{ tokens(row.output_tokens) }}
                                </td>
                                <td class="py-1.5 pr-3 whitespace-nowrap tabular-nums" :title="row.rub !== null ? `${row.estimated ? 'Оценка: ' : ''}${rub(row.rub)}` : 'Стоимость неизвестна'">
                                    <template v-if="row.rub !== null">
                                        <Zap class="mb-0.5 inline size-3 fill-current text-cool-soft" :stroke-width="0" />{{ row.estimated ? '≈' : '' }}{{ energy(row.rub) }}
                                    </template>
                                    <template v-else>—</template>
                                </td>
                                <td class="py-1.5 pr-3 text-xs whitespace-nowrap text-fg/55 tabular-nums">{{ seconds(row.ttft_ms) }} · {{ seconds(row.duration_ms) }}</td>
                                <td class="py-1.5 text-xs text-fg/55">{{ row.key ?? '—' }}</td>
                            </tr>
                        </tbody>
                    </table>
                </div>
                <p v-else class="text-sm text-fg/45">Запросов пока не было. Отправьте что-нибудь из расширения — строка появится здесь через пару секунд.</p>
            </section>
        </div>
    </ModeShell>
</template>
