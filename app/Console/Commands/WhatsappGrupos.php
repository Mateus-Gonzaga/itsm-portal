<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposConfig;
use App\Services\Whatsapp\GruposNovos;
use Illuminate\Console\Command;

/** Procura grupos novos em que o número da FL entrou; o aviso aparece nas telas do WhatsApp. */
class WhatsappGrupos extends Command
{
    protected $signature = 'whatsapp:grupos {--ativar : Ativa como grupo de cliente todos os que ainda não foram tratados}';

    protected $description = 'Procura grupos do WhatsApp ainda não cadastrados no portal';

    public function handle(EvolutionClient $evolution): int
    {
        if (! config('whatsapp.connected') || ! $evolution->configured() || $evolution->state() !== 'open') {
            return self::SUCCESS;
        }
        try {
            GruposNovos::atualizar($evolution->grupos());
        } catch (\Throwable $e) {
            $this->warn('Não foi possível listar os grupos: '.$e->getMessage());

            return self::SUCCESS; // tenta de novo na próxima rodada
        }
        foreach (GruposNovos::pendentes() as $g) {
            $nome = $g['nome'] ?: $g['jid'];
            if ($this->option('ativar')) {
                GruposNovos::ativar($g);
                AuditLog::record('whatsapp.grupos', "Ativou o grupo de cliente pelo terminal: {$nome}");
                $this->line('Ativado: '.$nome);
            } else {
                $this->line('Grupo novo: '.$nome);
            }
        }
        if ($this->option('ativar')) {
            $this->info(count(GruposConfig::atual()['grupos']).' grupo(s) ativo(s), '.count(GruposNovos::pendentes()).' pendente(s).');
        }

        return self::SUCCESS;
    }
}
