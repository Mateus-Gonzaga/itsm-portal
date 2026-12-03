<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\Whatsapp\Triagem;
use Illuminate\Console\Command;

/**
 * Roda a triagem nas conversas abertas com fala nova do cliente. Espera o cliente
 * ficar 40 s sem escrever (junta mensagens seguidas numa análise só).
 */
class WhatsappTriagem extends Command
{
    protected $signature = 'whatsapp:triagem {--conversa= : Analisa só esta conversa, já}';

    protected $description = 'Assistente de triagem: sugere chamados a partir das conversas do WhatsApp';

    public function handle(Triagem $triagem): int
    {
        if (! $triagem->ligada()) {
            $this->line('Triagem desligada (sem ANTHROPIC_API_KEY ou WHATSAPP_TRIAGEM_MODO=desligado).');

            return self::SUCCESS;
        }

        if (! $this->option('conversa') && ! \App\Services\Whatsapp\AssistenteConfig::dentroDoHorario(\App\Services\Whatsapp\AssistenteConfig::atual())) {
            $this->line('Fora do horário definido em Configurações > Assistente do WhatsApp.');

            return self::SUCCESS;
        }

        $q = WhatsappConversation::query()->whereIn('status', ['aguardando', 'equipe'])
            ->where('last_message_at', '<=', now()->subSeconds(40));
        if ($id = $this->option('conversa')) {
            $q = WhatsappConversation::whereKey($id);
        }

        $n = 0;
        foreach ($q->get() as $c) {
            if (! $this->option('conversa') && ! $triagem->pendente($c)) {
                continue;
            }
            $r = $triagem->analisar($c);
            $n++;
            $this->line("#{$c->id}: ".($r ? ($r['sugerir'] ? 'sugere chamado' : 'sem chamado')." ({$r['confianca']}%)" : 'falhou'));
        }
        $this->info("{$n} conversa(s) analisada(s).");

        return self::SUCCESS;
    }
}
