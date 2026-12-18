<?php

namespace App\Console\Commands;

use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposNovos;
use Illuminate\Console\Command;

/** Procura grupos novos em que o número da FL entrou; o aviso aparece nas telas do WhatsApp. */
class WhatsappGrupos extends Command
{
    protected $signature = 'whatsapp:grupos';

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
            $this->line('Grupo novo: '.($g['nome'] ?: $g['jid']));
        }

        return self::SUCCESS;
    }
}
