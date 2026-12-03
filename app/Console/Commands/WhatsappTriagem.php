<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\Whatsapp\AssistenteConfig;
use App\Services\Whatsapp\AutoChamado;
use App\Services\Whatsapp\Triagem;
use Illuminate\Console\Command;

/**
 * Roda a triagem nas conversas abertas com fala nova do cliente, depois do tempo
 * de espera definido na tela (junta mensagens seguidas numa análise só) e, se
 * configurado, abre o chamado sozinho (fora do expediente ou sempre).
 */
class WhatsappTriagem extends Command
{
    protected $signature = 'whatsapp:triagem {--conversa= : Analisa só esta conversa, já}';

    protected $description = 'Assistente de triagem: sugere (ou abre) chamados a partir das conversas do WhatsApp';

    public function handle(Triagem $triagem, AutoChamado $auto): int
    {
        $cfg = AssistenteConfig::atual();
        if (! $triagem->ligada($cfg)) {
            $this->line('Triagem desligada (sem ANTHROPIC_API_KEY ou desligada em Configurações).');

            return self::SUCCESS;
        }

        $manual = (bool) $this->option('conversa');
        // "Só analisar no expediente" não vale quando a abertura automática é justamente fora dele.
        $foraLiberado = ($cfg['auto_abrir'] ?? 'nunca') !== 'nunca';
        if (! $manual && ! $foraLiberado && ! AssistenteConfig::dentroDoHorario($cfg)) {
            $this->line('Fora do horário definido em Configurações > Assistente do WhatsApp.');

            return self::SUCCESS;
        }

        $espera = max(0, (int) ($cfg['espera_min'] ?? 1));
        $q = $manual
            ? WhatsappConversation::whereKey($this->option('conversa'))
            : WhatsappConversation::query()->whereIn('status', ['aguardando', 'equipe'])
                ->where('last_message_at', '<=', now()->subMinutes($espera)->addSeconds($espera === 0 ? -30 : 0));

        $n = 0;
        foreach ($q->get() as $c) {
            if (! $manual && ! $triagem->pendente($c)) {
                continue;
            }
            $r = $triagem->analisar($c);
            $n++;
            $linha = "#{$c->id}: ".($r ? ($r['sugerir'] ? 'sugere chamado' : 'sem chamado')." ({$r['confianca']}%)" : 'falhou');
            if ($r && ! $manual) {
                $motivo = $auto->impedimento($c->fresh(), $r, $cfg);
                if ($motivo === null) {
                    $id = $auto->abrir($c->fresh(), $r);
                    $linha .= $id ? " → chamado #{$id} aberto" : ' → falhou ao abrir chamado';
                }
            }
            $this->line($linha);
        }
        $this->info("{$n} conversa(s) analisada(s).");

        return self::SUCCESS;
    }
}
