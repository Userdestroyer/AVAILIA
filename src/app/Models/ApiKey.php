<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Ключ для расширений (Cline, Claude Code…) — ходят через шлюз AVAILIA к моделям.
 * Сам ключ показывается один раз при создании; в базе — только sha256.
 */
#[Fillable(['name', 'prefix', 'hash', 'last_used_at', 'revoked_at'])]
#[Hidden(['hash'])]
class ApiKey extends Model
{
    public const PREFIX = 'av_';

    protected function casts(): array
    {
        return [
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Новый ключ юзера: [запись, сам ключ — показать один раз].
     *
     * @return array{0: self, 1: string}
     */
    public static function issue(User $user, string $name): array
    {
        $secret = self::PREFIX.Str::random(40);
        $key = $user->apiKeys()->create([
            'name' => $name,
            'prefix' => substr($secret, 0, 7),
            'hash' => self::hashOf($secret),
        ]);

        return [$key, $secret];
    }

    public static function hashOf(string $secret): string
    {
        return hash('sha256', $secret);
    }

    /**
     * @return array<string, mixed>
     */
    public function present(): array
    {
        return [
            ...$this->only('id', 'name', 'prefix'),
            'last_used_at' => $this->last_used_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
