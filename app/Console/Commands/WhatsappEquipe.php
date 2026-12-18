<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Whatsapp\GruposConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/** Inclui um número da equipe pelo terminal, sem mexer nos grupos. Sem argumentos, só lista. */
class WhatsappEquipe extends Command
{
    protected $signature = 'whatsapp:equipe {numero? : Com DDD, só dígitos} {nome?* : Nome da pessoa}';

    protected $description = 'Lista os números da equipe ou inclui um novo';

    public function handle(): int
    {
        $cfg = GruposConfig::atual();
        if ($numero = GruposConfig::digitos($this->argument('numero'))) {
            $nome = Str::title(implode(' ', $this->argument('nome')));
            if (strlen($numero) < 10 || strlen($numero) > 13) {
                $this->error('Informe o número com DDD.');

                return self::FAILURE;
            }
            if (! GruposConfig::daEquipe($numero, $cfg)) {
                $cfg['equipe'][] = $numero;
            }
            if ($nome !== '') {
                $cfg['nomes'] = array_filter($cfg['nomes'], fn ($n) => ! GruposConfig::mesmoNumero((string) $n, $numero), ARRAY_FILTER_USE_KEY);
                $cfg['nomes'][$numero] = $nome;
            }
            AppSetting::put(GruposConfig::CHAVE, $cfg);
            AuditLog::record('whatsapp.grupos', "Incluiu número da equipe pelo terminal: {$numero} {$nome}");
        }
        $this->line('Equipe:');
        $this->line(GruposConfig::texto($cfg['equipe'], $cfg));

        return self::SUCCESS;
    }
}
