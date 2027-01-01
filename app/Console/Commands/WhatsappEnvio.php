<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Whatsapp\EnvioProgramado;
use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;

/** Roda a cada minuto; na hora marcada envia a arte uma única vez a cada grupo cadastrado. */
class WhatsappEnvio extends Command
{
    protected $signature = 'whatsapp:envio {--simular : Só mostra o que será enviado} {--texto-padrao : Troca a mensagem salva pela padrão, sem mexer na arte e na data}';

    protected $description = 'Envio programado de arte aos grupos do WhatsApp (data e mensagem em Configurações)';

    public function handle(EvolutionClient $evolution, EnvioProgramado $envio): int
    {
        $cfg = EnvioProgramado::config();
        if ($this->option('texto-padrao')) {
            $cfg['texto'] = EnvioProgramado::TEXTO;
            AppSetting::put(EnvioProgramado::CHAVE, $cfg);
            AuditLog::record('whatsapp.envio', 'Trocou a mensagem da arte programada pelo terminal');
        }
        $arte = EnvioProgramado::arquivo($cfg);
        $grupos = GruposConfig::atual()['grupos'];
        $feitos = EnvioProgramado::enviados($cfg);

        if ($this->option('simular')) {
            $this->line('Agora: '.now()->format('d/m/Y H:i:s').' ('.config('app.timezone').')');
            $this->line('Envio: '.EnvioProgramado::quando($cfg)->format('d/m/Y H:i').($cfg['ligado'] ? '' : ' (DESLIGADO)').' | WhatsApp: '.$evolution->state());
            $this->line('Arte: '.($arte ? basename($arte).' ('.round(filesize($arte) / 1024).' KB)' : 'NENHUMA: sem arte nada é enviado'));
            $this->line('Mensagem: '.$cfg['texto']);
            foreach ($grupos as $g) {
                $this->line(' - '.$g['nome'].' | '.($feitos[$g['jid']] ?? 'a enviar'));
            }
            $this->info(count($grupos).' grupo(s).');

            return self::SUCCESS;
        }

        $faltam = array_filter($grupos, fn ($g) => ! isset($feitos[$g['jid']]));
        if (! EnvioProgramado::naHora($cfg, now()) || $faltam === [] || ! config('whatsapp.connected')) {
            return self::SUCCESS;
        }
        if ($arte === null) {
            Log::warning('Envio programado: nenhuma arte cadastrada, nada foi enviado.');

            return self::SUCCESS;
        }

        foreach ($faltam as $g) {
            if ($evolution->state() !== 'open') {
                Log::warning('Envio programado: WhatsApp desconectado, tenta de novo no próximo minuto.');

                return self::SUCCESS;
            }
            // Marca antes: se a resposta se perder, é melhor faltar num grupo do que repetir.
            EnvioProgramado::marcar($cfg, $g['jid'], 'sem confirmação');
            try {
                $envio->enviar($g, $cfg, 'programado');
                EnvioProgramado::marcar($cfg, $g['jid'], 'enviado');
            } catch (\Throwable $e) {
                EnvioProgramado::marcar($cfg, $g['jid'], 'falhou');
                Log::error('Envio programado falhou', ['grupo' => $g['nome'], 'erro' => $e->getMessage()]);
            }
            Sleep::for(EnvioProgramado::INTERVALO_S)->seconds();
        }

        return self::SUCCESS;
    }
}
