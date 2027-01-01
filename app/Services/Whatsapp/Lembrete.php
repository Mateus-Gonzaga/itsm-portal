<?php

namespace App\Services\Whatsapp;

use App\Data\TicketData;
use App\Enums\TicketStatus;
use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Lembrete automático no grupo interno ("Demandas"): pede à equipe para
 * atualizar os chamados no portal nos horários definidos na tela.
 */
class Lembrete
{
    public const CHAVE = 'whatsapp.lembrete';

    /** Horário → data do último envio (no banco: o deploy limpa o cache e não pode causar reenvio). */
    public const ENVIADOS = 'whatsapp.lembrete.enviados';

    /** Se o WhatsApp estiver fora do ar na hora certa, tenta por este tempo e depois desiste. */
    public const TOLERANCIA_MIN = 30;

    public function __construct(
        private EvolutionClient $evolution,
        private GlpiTicketRepositoryInterface $tickets,
    ) {}

    /** @return array{ligado: bool, jid: string, horarios: list<string>, dias: list<int>, texto: string, resumo: bool} */
    public static function config(): array
    {
        return array_merge([
            'ligado' => true,
            'jid' => '',
            'horarios' => ['12:00', '18:00'],
            'dias' => [1, 2, 3, 4, 5, 6, 7],
            'texto' => "🔔 *Atualização dos chamados*\nPessoal, por favor atualizem os chamados de vocês no portal: andamento, pendências e o que já foi resolvido.",
            'resumo' => true,
        ], (array) AppSetting::get(self::CHAVE, []));
    }

    /**
     * Grupo de destino: o escolhido na tela; sem escolha, o único grupo interno
     * ou o que tiver "demandas" no nome. Nunca um grupo de cliente.
     *
     * @return array{jid: string, nome: string, tipo: string, remetentes: list<string>}|null
     */
    public static function grupo(?array $cfg = null): ?array
    {
        $cfg ??= self::config();
        $internos = collect(GruposConfig::atual()['grupos'])->where('tipo', 'interno')->values();
        if ($cfg['jid'] !== '') {
            return $internos->firstWhere('jid', $cfg['jid']);
        }

        return $internos->count() === 1
            ? $internos->first()
            : $internos->first(fn ($g) => str_contains(mb_strtolower((string) $g['nome']), 'demandas'));
    }

    /** Horário a enviar agora ("12:00"), ou null se não há nada pendente. */
    public static function pendente(array $cfg, Carbon $agora): ?string
    {
        if (! $cfg['ligado'] || ! in_array($agora->dayOfWeekIso, array_map('intval', $cfg['dias']), true)) {
            return null;
        }
        $enviados = (array) AppSetting::get(self::ENVIADOS, []);
        foreach ($cfg['horarios'] as $h) {
            $hora = $agora->copy()->setTimeFromTimeString($h);
            if ($agora->gte($hora) && $agora->lt($hora->copy()->addMinutes(self::TOLERANCIA_MIN))
                && ($enviados[$h] ?? null) !== $agora->toDateString()) {
                return $h;
            }
        }

        return null;
    }

    /** Texto final, com o resumo dos chamados em aberto (só números, sem dados de cliente). */
    public function mensagem(?array $cfg = null): string
    {
        $cfg ??= self::config();
        $texto = trim($cfg['texto']);
        if (! $cfg['resumo']) {
            return $texto;
        }
        try {
            $abertos = $this->tickets->all()
                ->reject(fn (TicketData $t) => in_array($t->status, [TicketStatus::Solved, TicketStatus::Closed], true));
        } catch (\Throwable $e) {
            Log::warning('Lembrete do WhatsApp: sem resumo, GLPI não respondeu', ['erro' => $e->getMessage()]);

            return $texto;
        }
        // O repositório devolve lista vazia também quando o GLPI falha: sem números, sem resumo.
        if ($abertos->isEmpty()) {
            return $texto;
        }
        $partes = ['*'.$abertos->count().'* em aberto'];
        if ($n = $abertos->filter(fn (TicketData $t) => $t->isOverdue())->count()) {
            $partes[] = "*{$n}* ".($n === 1 ? 'atrasado' : 'atrasados');
        }
        if ($n = $abertos->filter(fn (TicketData $t) => ! $t->technicianName)->count()) {
            $partes[] = "*{$n}* sem técnico";
        }

        return $texto."\n\n📋 ".implode(' · ', $partes);
    }

    /** Envia ao grupo. Lança exceção se o WhatsApp recusar. */
    public function enviar(array $grupo, string $texto, string $motivo): void
    {
        // Antes de enviar: o webhook pode devolver a própria mensagem antes da resposta da Evolution.
        Cache::put(self::chaveEco($grupo['jid'], $texto), true, now()->addMinutes(15));
        $this->evolution->sendText($grupo['jid'], $texto);
        AuditLog::record('whatsapp.lembrete', "Lembrete de atualização enviado ao grupo \"{$grupo['nome']}\" ({$motivo})");
    }

    public static function marcarEnviado(string $horario, Carbon $agora): void
    {
        AppSetting::put(self::ENVIADOS, [$horario => $agora->toDateString()] + (array) AppSetting::get(self::ENVIADOS, []));
    }

    /** A mensagem que chegou pelo webhook é o próprio lembrete? (não entra na conversa do grupo) */
    public static function ehEco(string $jid, ?string $texto): bool
    {
        return $texto !== null && Cache::has(self::chaveEco($jid, $texto));
    }

    /** Também usada pelo envio programado de arte: a própria mensagem não entra na conversa do grupo. */
    public static function chaveEco(string $jid, string $texto): string
    {
        return 'whatsapp:lembrete:eco:'.sha1($jid.'|'.trim($texto));
    }
}
