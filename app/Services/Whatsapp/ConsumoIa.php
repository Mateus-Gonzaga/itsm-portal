<?php

namespace App\Services\Whatsapp;

use Illuminate\Support\Facades\DB;

/**
 * Conta o consumo da IA a cada análise (tokens informados pela própria API) e
 * estima o saldo: crédito informado pelo gestor − gasto desde a data do crédito.
 * É uma estimativa do portal; o valor oficial fica no painel da Anthropic.
 */
class ConsumoIa
{
    /** Preço por milhão de tokens (US$), por modelo. */
    private const PRECOS = [
        'claude-haiku-5-5' => [0.10, 0.50],
        'claude-sonnet-5-5' => [2.00, 10.00],
        'claude-opus-5-5' => [4.00, 20.00],
    ];

    public static function custo(string $modelo, int $entrada, int $saida): float
    {
        [$pe, $ps] = self::PRECOS[$modelo] ?? self::PRECOS['claude-haiku-5-5'];

        return ($entrada * $pe + $saida * $ps) / 1_000_000;
    }

    public static function registrar(string $origem, string $fonte, ?string $modelo = null, int $entrada = 0, int $saida = 0): void
    {
        try {
            DB::table('ai_usage')->insert([
                'origem' => $origem, 'fonte' => $fonte, 'modelo' => $modelo,
                'input_tokens' => $entrada, 'output_tokens' => $saida,
                'custo_usd' => $modelo ? self::custo($modelo, $entrada, $saida) : 0,
                'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // contar consumo nunca pode derrubar a triagem
        }
    }

    /** @return array<string, mixed> */
    public static function resumo(array $cfg): array
    {
        $mes = DB::table('ai_usage')->where('created_at', '>=', now()->startOfMonth())
            ->selectRaw("count(*) filter (where fonte = 'ia') as ia, count(*) filter (where fonte = 'regras') as regras,
                         coalesce(sum(input_tokens),0) as entrada, coalesce(sum(output_tokens),0) as saida, coalesce(sum(custo_usd),0) as custo")
            ->first();

        $desde = $cfg['credito_desde'] ?? null;
        $gastoDesde = (float) DB::table('ai_usage')->when($desde, fn ($q) => $q->where('created_at', '>=', $desde))->sum('custo_usd');
        $credito = (float) ($cfg['credito_usd'] ?? 0);
        $saldo = max(0, $credito - $gastoDesde);
        $porAnalise = (int) $mes->ia > 0 ? (float) $mes->custo / (int) $mes->ia : null;

        return [
            'credito' => $credito,
            'saldo' => $saldo,
            'gasto_desde' => $gastoDesde,
            'baixo' => $credito > 0 && $saldo < (float) ($cfg['alerta_usd'] ?? 1),
            'mes_custo' => (float) $mes->custo,
            'mes_entrada' => (int) $mes->entrada,
            'mes_saida' => (int) $mes->saida,
            'mes_ia' => (int) $mes->ia,
            'mes_regras' => (int) $mes->regras,
            'por_analise' => $porAnalise,
            'analises_restantes' => $porAnalise ? (int) floor($saldo / $porAnalise) : null,
            'cotacao' => (float) ($cfg['cotacao'] ?? 5.5),
        ];
    }
}
