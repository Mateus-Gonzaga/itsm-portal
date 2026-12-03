<?php

namespace App\Services\Whatsapp;

use App\Models\AuditLog;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Repositories\Glpi\GlpiDirectoryRepositoryInterface;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Abertura automática de chamado pelo assistente (Configurações > Assistente do WhatsApp):
 * "nunca", "fora do expediente" ou "sempre". Só abre quando a sugestão passa da
 * certeza mínima, ninguém da equipe respondeu depois da última fala do cliente e
 * ainda não abriu chamado automático neste atendimento. Nunca escreve ao cliente.
 */
class AutoChamado
{
    public function __construct(
        private GlpiTicketRepositoryInterface $tickets,
        private GlpiDirectoryRepositoryInterface $dir,
    ) {}

    /** Motivo de NÃO abrir (null = pode abrir). */
    public function impedimento(WhatsappConversation $c, array $r, array $cfg, ?\DateTimeInterface $agora = null): ?string
    {
        $modo = $cfg['auto_abrir'] ?? 'nunca';
        if ($modo === 'nunca') {
            return 'abertura automática desligada';
        }
        if ($modo === 'fora_expediente' && AssistenteConfig::noExpediente($cfg, $agora)) {
            return 'dentro do expediente';
        }
        if (empty($r['sugerir'])) {
            return 'sem sugestão de chamado';
        }
        if ($c->auto_ticket_at) {
            return 'já abriu chamado neste atendimento';
        }
        if (! empty($cfg['auto_so_vinculados']) && ! $c->glpi_user_id) {
            return 'contato não vinculado a cliente';
        }
        $ultCliente = $c->messages()->where('author', 'cliente')->max('id');
        if ($c->messages()->where('author', 'equipe')->where('id', '>', (int) $ultCliente)->exists()) {
            return 'a equipe já respondeu';
        }

        return null;
    }

    /** Abre o chamado. Retorna o número ou null se falhar. */
    public function abrir(WhatsappConversation $c, array $r): ?int
    {
        $nome = trim((string) ($c->contact_name ?: $c->glpi_user_name));
        $origem = 'Recebido pelo WhatsApp de '.($nome !== '' ? "{$nome} ({$c->formattedPhone()})" : $c->formattedPhone());

        $entidade = null;
        if ($c->glpi_user_id) {
            try {
                $entidade = optional($this->dir->users()->firstWhere('id', (int) $c->glpi_user_id))['entity_id'] ?? null;
            } catch (\Throwable) {
            }
        }

        try {
            $t = $this->tickets->create(array_filter([
                'title' => $r['titulo'] ?: 'Atendimento via WhatsApp',
                'description' => trim(($r['descricao'] ?? '')."\n\n".$origem.".\nAberto automaticamente pelo assistente ({$r['confianca']}% de certeza)."),
                'type' => $r['tipo'] ?? 'incident',
                'priority' => $r['prioridade'] ?? 'medium',
                'category_id' => ($r['categoria_id'] ?? 0) ?: null,
                'requester' => $c->glpi_user_id ? ($c->glpi_user_name ?: 'Cliente') : null,
                'requester_glpi_id' => $c->glpi_user_id ? (int) $c->glpi_user_id : null,
                'entity_id' => $entidade ? (int) $entidade : null,
            ], fn ($v) => $v !== null));
        } catch (\Throwable $e) {
            Log::warning('Abertura automática de chamado falhou', ['conversa' => $c->id, 'erro' => $e->getMessage()]);

            return null;
        }

        $r['sugerir'] = false;
        $r['chamado_id'] = $t->id;
        $c->forceFill(['auto_ticket_at' => now(), 'last_ticket_id' => $t->id, 'triagem' => $r])->save();
        WhatsappMessage::create([
            'whatsapp_conversation_id' => $c->id, 'direction' => 'int', 'author' => 'sistema',
            'body' => "Assistente abriu o chamado #{$t->id} automaticamente: {$r['titulo']}",
        ]);
        AuditLog::record('whatsapp.auto_chamado', "Assistente abriu o chamado #{$t->id} da conversa {$c->phone}");
        Cache::put(Recebimento::CACHE_MUDANCA, now()->getTimestamp(), now()->addDay());

        return (int) $t->id;
    }
}
