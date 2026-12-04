<?php

namespace App\Services\Whatsapp;

use App\Models\AppSetting;

/**
 * Quem entra no CRM do WhatsApp (Configurações > WhatsApp: equipe e grupos).
 *
 * - equipe: números da FOURLINE. No privado são ignorados; nos grupos de cliente
 *   aparecem como fala da equipe (não viram demanda).
 * - grupos: só os listados entram. tipo "cliente" capta quem não é da equipe;
 *   tipo "interno" capta só os números em "remetentes" (ex.: o chefe).
 */
class GruposConfig
{
    public const CHAVE = 'whatsapp.grupos';

    /** @return array{equipe: list<string>, grupos: list<array{jid: string, nome: string, tipo: string, remetentes: list<string>}>} */
    public static function atual(): array
    {
        $v = (array) AppSetting::get(self::CHAVE, []);

        return ['equipe' => array_values((array) ($v['equipe'] ?? [])), 'grupos' => array_values((array) ($v['grupos'] ?? []))];
    }

    /** Só dígitos. */
    public static function digitos(?string $n): string
    {
        return preg_replace('/\D/', '', (string) $n);
    }

    /**
     * Compara números tolerando o 9º dígito e o DDI: iguais se os 8 últimos
     * dígitos e o DDD batem (ou se um deles não tem DDD).
     */
    public static function mesmoNumero(string $a, string $b): bool
    {
        $a = self::digitos($a);
        $b = self::digitos($b);
        if (strlen($a) < 8 || strlen($b) < 8 || substr($a, -8) !== substr($b, -8)) {
            return false;
        }
        $ddd = fn ($n) => strlen($n) >= 12 && str_starts_with($n, '55') ? substr($n, 2, 2) : (strlen($n) >= 10 && strlen($n) <= 11 ? substr($n, 0, 2) : null);

        return $ddd($a) === null || $ddd($b) === null || $ddd($a) === $ddd($b);
    }

    /** @param list<string> $lista */
    public static function naLista(string $numero, array $lista): bool
    {
        foreach ($lista as $n) {
            if (self::mesmoNumero($numero, (string) $n)) {
                return true;
            }
        }

        return false;
    }

    public static function daEquipe(string $numero, ?array $cfg = null): bool
    {
        return self::naLista($numero, ($cfg ?? self::atual())['equipe']);
    }

    /** @return array{jid: string, nome: string, tipo: string, remetentes: list<string>}|null */
    public static function grupo(string $jid, ?array $cfg = null): ?array
    {
        foreach (($cfg ?? self::atual())['grupos'] as $g) {
            if (($g['jid'] ?? '') === $jid) {
                return $g;
            }
        }

        return null;
    }

    /**
     * Decide o que fazer com uma fala de grupo.
     *
     * @return 'cliente'|'equipe'|null  null = ignorar
     */
    public static function papelNoGrupo(array $grupo, string $remetente, ?array $cfg = null): ?string
    {
        $cfg ??= self::atual();
        if (($grupo['tipo'] ?? 'cliente') === 'interno') {
            return self::naLista($remetente, (array) ($grupo['remetentes'] ?? [])) ? 'cliente' : null;
        }

        return self::daEquipe($remetente, $cfg) ? 'equipe' : 'cliente';
    }

    /** Converte "um por linha / vírgula" em lista de números (só dígitos, sem repetidos). */
    public static function lista(?string $texto): array
    {
        return collect(preg_split('/[\r\n,;]+/', (string) $texto))
            ->map(fn ($n) => self::digitos($n))->filter(fn ($n) => strlen($n) >= 8)->unique()->values()->all();
    }
}
