<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\Lembrete;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/** Roda a cada minuto; envia o lembrete quando chega um dos horários da tela. */
class WhatsappLembrete extends Command
{
    protected $signature = 'whatsapp:lembrete {--simular : Só mostra o texto e o grupo, não envia}';

    protected $description = 'Pede no grupo interno a atualização dos chamados no portal (horários em Configurações)';

    public function handle(Lembrete $lembrete, EvolutionClient $evolution): int
    {
        $cfg = Lembrete::config();
        $grupo = Lembrete::grupo($cfg);

        if ($this->option('simular')) {
            $this->line('Grupo: '.($grupo['nome'] ?? 'nenhum grupo interno cadastrado'));
            $this->line('Horários: '.implode(', ', $cfg['horarios']).($cfg['ligado'] ? '' : ' (desligado)'));
            $this->line($lembrete->mensagem($cfg));

            return self::SUCCESS;
        }

        $agora = now();
        $horario = Lembrete::pendente($cfg, $agora);
        if ($horario === null || $grupo === null || ! config('whatsapp.connected')) {
            return self::SUCCESS;
        }
        if ($evolution->state() !== 'open') {
            Log::warning("Lembrete das {$horario}: WhatsApp desconectado, tenta de novo no próximo minuto.");

            return self::SUCCESS;
        }

        $texto = $lembrete->mensagem($cfg);
        // Marca antes: se a resposta se perder no meio, é melhor faltar um lembrete do que repetir a cada minuto.
        Lembrete::marcarEnviado($horario, $agora);
        try {
            $lembrete->enviar($grupo, $texto, $horario);
            $this->info("Lembrete das {$horario} enviado.");
        } catch (\Throwable $e) {
            Log::error("Lembrete das {$horario} falhou", ['erro' => $e->getMessage()]);
            $this->error('Falhou: '.$e->getMessage());

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
