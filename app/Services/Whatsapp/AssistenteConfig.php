<?php

namespace App\Services\Whatsapp;

use App\Models\AppSetting;
use Illuminate\Support\Str;

/**
 * Condições do assistente de triagem definidas pelo gestor na tela
 * Configurações > Assistente do WhatsApp. Sem nada salvo, valem os padrões do .env.
 */
class AssistenteConfig
{
    public const CHAVE = 'whatsapp.assistente';

    /** @return array{ligado:bool,confianca:int,regras:string,ignorar:string,so_horario:bool,hora_inicio:string,hora_fim:string,dias:array<int>} */
    public const CHAVE_API = 'whatsapp.anthropic_key';

    /** Chave da Anthropic: a do .env tem prioridade; senão a colada na tela (guardada criptografada). */
    public static function chaveApi(): string
    {
        $env = (string) config('whatsapp.triagem.api_key');
        if ($env !== '') {
            return $env;
        }
        $enc = \App\Models\AppSetting::get(self::CHAVE_API);
        try {
            return is_string($enc) && $enc !== '' ? \Illuminate\Support\Facades\Crypt::decryptString($enc) : '';
        } catch (\Throwable) {
            return '';
        }
    }

    public static function atual(): array
    {
        return array_merge(self::padrao(), (array) AppSetting::get(self::CHAVE, []));
    }

    public static function padrao(): array
    {
        return [
            'ligado' => config('whatsapp.triagem.modo') !== 'desligado',
            'confianca' => (int) config('whatsapp.triagem.confianca', 80),
            'regras' => '',
            'ignorar' => '',
            'so_horario' => false,
            'hora_inicio' => '08:00',
            'hora_fim' => '18:00',
            'dias' => [1, 2, 3, 4, 5], // 1 = segunda … 7 = domingo
            // Abertura automática: nunca | fora_expediente | sempre
            'auto_abrir' => 'nunca',
            'auto_so_vinculados' => true,
            'espera_min' => 2,         // minutos sem o cliente escrever antes de analisar
            // Créditos (só para estimar o saldo no portal; o oficial fica no painel da Anthropic)
            'credito_usd' => 5.0,
            'credito_desde' => null,   // data da última recarga (Y-m-d); vazio = todo o consumo
            'alerta_usd' => 1.0,
            'cotacao' => 5.5,          // US$ → R$ (só exibição)
        ];
    }

    /** Palavras/expressões que, sozinhas, não viram chamado (uma por linha ou separadas por vírgula). */
    public static function palavrasIgnorar(array $cfg): array
    {
        return collect(preg_split('/[\r\n,;]+/', (string) $cfg['ignorar']))
            ->map(fn ($p) => Str::lower(trim($p)))->filter(fn ($p) => mb_strlen($p) >= 3)->unique()->values()->all();
    }

    /** Regras em lista limpa (uma por linha). */
    public static function regras(array $cfg): array
    {
        return collect(preg_split('/\r?\n/', (string) $cfg['regras']))
            ->map(fn ($r) => trim(ltrim(trim($r), '-•*')))->filter()->values()->all();
    }

    /** Agora é expediente da equipe (dias + horas da tela)? */
    public static function noExpediente(array $cfg, ?\DateTimeInterface $agora = null): bool
    {
        $agora = $agora ? \Illuminate\Support\Carbon::instance($agora) : now();
        $hora = $agora->format('H:i');

        return in_array((int) $agora->isoWeekday(), array_map('intval', (array) $cfg['dias']), true)
            && $hora >= $cfg['hora_inicio'] && $hora < $cfg['hora_fim'];
    }

    /** Dentro do horário escolhido? (só vale para a análise automática) */
    public static function dentroDoHorario(array $cfg, ?\DateTimeInterface $agora = null): bool
    {
        if (empty($cfg['so_horario'])) {
            return true;
        }
        $agora = $agora ? \Illuminate\Support\Carbon::instance($agora) : now();
        $hora = $agora->format('H:i');

        return in_array((int) $agora->isoWeekday(), array_map('intval', (array) $cfg['dias']), true)
            && $hora >= $cfg['hora_inicio'] && $hora < $cfg['hora_fim'];
    }
}
