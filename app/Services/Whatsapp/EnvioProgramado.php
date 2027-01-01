<?php

namespace App\Services\Whatsapp;

use App\Models\AppSetting;
use App\Models\AuditLog;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

/**
 * Arte com mensagem enviada UMA vez a todos os grupos cadastrados, na data e hora
 * da tela (Configurações > WhatsApp: equipe e grupos). Outra data = novo envio.
 */
class EnvioProgramado
{
    public const CHAVE = 'whatsapp.envio';

    /** ['quando' => data do envio, 'grupos' => [jid => situação]] */
    public const ENVIADOS = 'whatsapp.envio.enviados';

    /** WhatsApp fora do ar na hora: tenta por este tempo e desiste. */
    public const TOLERANCIA_MIN = 60;

    public const INTERVALO_S = 4;

    public function __construct(private EvolutionClient $evolution) {}

    /** @return array{ligado: bool, quando: string, texto: string, arte: string} */
    public static function config(): array
    {
        return array_merge([
            'ligado' => true,
            'quando' => '2027-01-01 00:09',
            'texto' => 'Feliz 2027! 🎉 A FOURLINE agradece a confiança e a parceria. Que seja um ano de saúde, paz e muito sucesso!',
            'arte' => '',
        ], (array) AppSetting::get(self::CHAVE, []));
    }

    public static function quando(array $cfg): Carbon
    {
        return Carbon::parse($cfg['quando'], config('app.timezone'));
    }

    /** Caminho da arte no servidor, ou null se ainda não foi enviada. */
    public static function arquivo(array $cfg): ?string
    {
        return $cfg['arte'] !== '' && Storage::disk('local')->exists($cfg['arte']) ? Storage::disk('local')->path($cfg['arte']) : null;
    }

    /** @return array<string, string> situação por grupo no envio desta data */
    public static function enviados(array $cfg): array
    {
        $e = (array) AppSetting::get(self::ENVIADOS, []);

        return ($e['quando'] ?? null) === $cfg['quando'] ? (array) $e['grupos'] : [];
    }

    public static function marcar(array $cfg, string $jid, string $situacao): void
    {
        AppSetting::put(self::ENVIADOS, ['quando' => $cfg['quando'], 'grupos' => [$jid => $situacao] + self::enviados($cfg)]);
    }

    public static function naHora(array $cfg, Carbon $agora): bool
    {
        $q = self::quando($cfg);

        return $cfg['ligado'] && $agora->gte($q) && $agora->lt($q->copy()->addMinutes(self::TOLERANCIA_MIN));
    }

    /** Envia a um grupo. Lança exceção se o WhatsApp recusar. */
    public function enviar(array $grupo, array $cfg, string $motivo): void
    {
        // Antes de enviar: a própria arte volta pelo webhook e não deve virar conversa no portal.
        Cache::put(Lembrete::chaveEco($grupo['jid'], $cfg['texto']), true, now()->addMinutes(15));
        $this->evolution->sendImage($grupo['jid'], (string) self::arquivo($cfg), $cfg['texto']);
        AuditLog::record('whatsapp.envio', "Arte enviada ao grupo \"{$grupo['nome']}\" ({$motivo})");
    }
}
