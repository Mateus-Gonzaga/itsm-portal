<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

/** Configuração editável pela tela (chave → valor JSON), com cache. */
class AppSetting extends Model
{
    protected $fillable = ['key', 'value', 'updated_by'];

    protected $casts = ['value' => 'array'];

    public static function get(string $key, mixed $padrao = null): mixed
    {
        $v = Cache::remember("app_setting:{$key}", 300, fn () => static::where('key', $key)->first()?->value);

        return $v ?? $padrao;
    }

    public static function put(string $key, mixed $valor, ?int $userId = null): void
    {
        static::updateOrCreate(['key' => $key], ['value' => $valor, 'updated_by' => $userId]);
        Cache::forget("app_setting:{$key}");
    }
}
