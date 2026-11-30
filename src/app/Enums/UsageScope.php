<?php

namespace App\Enums;

/**
 * Сфера трат — у каждой свой лимит в тарифе (см. docs/LIMITS.md).
 */
enum UsageScope: string
{
    // Ответы в чате и фоновые вызовы сервисной модели — деньги в окнах «сессия + неделя»
    case Text = 'text';
    // Агентная и фоновая работа, голосовой ассистент — тоже окна, свой бюджет
    case Agent = 'agent';
    // Код: расширения в IDE (Cline, Claude Code…) через шлюз — окна «сессия + неделя», свой бюджет
    case Code = 'code';
    // Генерация картинок, видео, аудио — баланс токенов
    case Content = 'content';

    public function label(): string
    {
        return match ($this) {
            self::Text => 'Текст',
            self::Agent => 'Агенты',
            self::Code => 'Код',
            self::Content => 'Контент',
        };
    }
}
