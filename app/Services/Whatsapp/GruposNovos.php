<?php

namespace App\Services\Whatsapp;

use App\Models\AppSetting;

/**
 * Grupos em que o número da FOURLINE está e que ninguém cadastrou ainda.
 * O portal só avisa: ativar (ou ignorar) é decisão do gestor, porque cada
 * grupo ativo gera demandas e gasta crédito da IA.
 */
class GruposNovos
{
    public const VISTOS = 'whatsapp.grupos_vistos';

    public const IGNORADOS = 'whatsapp.grupos_ignorados';

    /**
     * Guarda a lista lida do WhatsApp (só grava se mudou).
     *
     * @param  list<array{jid: string, nome: string}>  $lista
     */
    public static function atualizar(array $lista): void
    {
        $lista = array_values($lista);
        if ($lista !== (array) AppSetting::get(self::VISTOS, [])) {
            AppSetting::put(self::VISTOS, $lista);
        }
    }

    /** @return list<array{jid: string, nome: string}> */
    public static function pendentes(): array
    {
        $fora = array_merge(
            array_column(GruposConfig::atual()['grupos'], 'jid'),
            (array) AppSetting::get(self::IGNORADOS, []),
        );

        return collect((array) AppSetting::get(self::VISTOS, []))
            ->reject(fn ($g) => in_array($g['jid'], $fora, true))->values()->all();
    }

    /** @return array{jid: string, nome: string}|null */
    public static function pendente(string $jid): ?array
    {
        return collect(self::pendentes())->firstWhere('jid', $jid);
    }

    /** @param list<string> $jids */
    public static function ignorar(array $jids): void
    {
        $atual = (array) AppSetting::get(self::IGNORADOS, []);
        $novo = array_values(array_unique([...$atual, ...$jids]));
        if ($novo !== $atual) {
            AppSetting::put(self::IGNORADOS, $novo);
        }
    }

    /** Cadastra como grupo de cliente, sem mexer no resto da configuração. */
    public static function ativar(array $grupo, ?int $userId = null): void
    {
        $cfg = GruposConfig::atual();
        $cfg['grupos'][] = ['jid' => $grupo['jid'], 'nome' => $grupo['nome'], 'tipo' => 'cliente', 'remetentes' => []];
        AppSetting::put(GruposConfig::CHAVE, $cfg, $userId);
    }
}
