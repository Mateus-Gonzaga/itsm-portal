<?php

namespace App\Services\Whatsapp;

use Anthropic\Client;
use App\Models\WhatsappConversation;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Assistente de triagem: lê a conversa e SUGERE (não envia nada ao cliente)
 * se precisa de chamado, com título, descrição, tipo, prioridade e categoria.
 * Um técnico confirma pelo botão "Abrir chamado sugerido".
 *
 * Antes da IA, um filtro de regras (grátis) descarta conversas que só têm
 * cumprimentos/agradecimentos ("ok", "obrigado", emoji...).
 */
class Triagem
{
    /** Mensagens que, sozinhas, nunca viram chamado. */
    private const TRIVIAIS = [
        'ok', 'okay', 'blz', 'beleza', 'obrigado', 'obrigada', 'obg', 'vlw', 'valeu', 'show', 'certo',
        'sim', 'nao', 'não', 'bom dia', 'boa tarde', 'boa noite', 'oi', 'ola', 'olá', 'tudo bem', 'tudo bem?',
        'perfeito', 'top', 'entendi', 'combinado', 'de nada', 'tchau', 'ate mais', 'até mais',
    ];

    public function __construct(private GlpiTicketRepositoryInterface $tickets) {}

    public function ligada(): bool
    {
        return config('whatsapp.triagem.modo') !== 'desligado' && (string) config('whatsapp.triagem.api_key') !== '';
    }

    /** Conversa com fala nova do cliente desde a última análise? */
    public function pendente(WhatsappConversation $c): bool
    {
        $ultima = $c->messages()->where('author', 'cliente')->latest('id')->value('created_at');

        return $ultima !== null && ($c->triagem_em === null || $c->triagem_em->lt($ultima));
    }

    /** Filtro de regras: true = só há conversa trivial (não chama a IA). */
    public function trivial(array $falas): bool
    {
        foreach ($falas as $t) {
            $n = Str::lower(trim(preg_replace('/[^\p{L}\p{N}\s?]/u', '', $t)));
            if ($n !== '' && ! in_array($n, self::TRIVIAIS, true) && mb_strlen($n) > 3) {
                return false;
            }
        }

        return true;
    }

    /**
     * Analisa e grava em $c->triagem. Retorna o resultado (ou null se não rodou).
     *
     * @return array<string, mixed>|null
     */
    public function analisar(WhatsappConversation $c): ?array
    {
        if (! $this->ligada()) {
            return null;
        }

        $msgs = $c->messages()->whereIn('author', ['cliente', 'equipe', 'assistente'])
            ->latest('id')->limit(20)->get()->reverse()->values();
        $doCliente = $msgs->where('author', 'cliente')->pluck('body')->filter()->map(fn ($b) => (string) $b)->all();

        if ($this->trivial($doCliente)) {
            return $this->gravar($c, [
                'precisa_chamado' => false, 'confianca' => 100, 'motivo' => 'Só cumprimentos ou agradecimentos.',
                'titulo' => '', 'descricao' => '', 'tipo' => 'request', 'prioridade' => 'medium', 'categoria_id' => 0,
                'fonte' => 'regras',
            ]);
        }

        $categorias = $this->categorias();
        $conversa = $msgs->map(function ($m) {
            $quem = $m->author === 'cliente' ? 'CLIENTE' : 'FOURLINE';

            return "[{$m->created_at->format('d/m H:i')}] {$quem}: ".($m->body ?: '('.($m->media_type ?: 'mídia').')');
        })->implode("\n");

        $sistema = <<<TXT
Você faz a triagem do WhatsApp de suporte de TI da FOURLINE, que atende redes de drogarias (lojas, PDVs, impressoras, rede, sistemas).
Leia a conversa e decida se ela pede um chamado técnico (problema, falha, pedido de acesso, instalação, configuração).
Não é chamado: cumprimentos, agradecimentos, assuntos comerciais/financeiros, ou quando a própria equipe já resolveu na conversa.
Escreva em português do Brasil. Título curto e objetivo (até 80 caracteres), sem o nome do cliente.
Descrição: o problema, loja/equipamento citados e o que o cliente já tentou, em frases curtas. Não invente dados.
Prioridade: urgent = loja ou caixa parado; high = afeta vendas ou vários usuários; medium = um usuário/equipamento; low = dúvida ou pedido sem pressa.
Tipo: incident para falha; request para pedido.
categoria_id: o id da lista que melhor combina, ou 0 se nenhuma combinar.
confianca: de 0 a 100, o quanto você tem certeza da decisão precisa_chamado.
Categorias disponíveis (id: nome):
{$categorias}
TXT;

        try {
            $client = new Client(apiKey: (string) config('whatsapp.triagem.api_key'));
            $resp = $client->messages->create(
                model: (string) config('whatsapp.triagem.modelo'),
                maxTokens: 2000,
                system: $sistema,
                messages: [['role' => 'user', 'content' => "Conversa:\n".$conversa]],
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::schema()]],
            );
        } catch (\Throwable $e) {
            Log::warning('Triagem WhatsApp falhou', ['conversa' => $c->id, 'erro' => $e->getMessage()]);

            return null;
        }

        if ($resp->stopReason === 'refusal') {
            return null;
        }
        $dados = null;
        foreach ($resp->content as $b) {
            if ($b->type === 'text') {
                $dados = json_decode($b->text, true);
                break;
            }
        }
        if (! is_array($dados) || ! isset($dados['precisa_chamado'])) {
            return null;
        }
        $dados['confianca'] = max(0, min(100, (int) $dados['confianca']));
        $dados['fonte'] = 'ia';

        return $this->gravar($c, $dados);
    }

    /** @param array<string, mixed> $dados */
    private function gravar(WhatsappConversation $c, array $dados): array
    {
        $dados['sugerir'] = (bool) $dados['precisa_chamado'] && $dados['confianca'] >= (int) config('whatsapp.triagem.confianca', 80);
        $c->forceFill(['triagem' => $dados, 'triagem_em' => now()])->save();
        Cache::put(Recebimento::CACHE_MUDANCA, now()->getTimestamp(), now()->addDay());

        return $dados;
    }

    private function categorias(): string
    {
        try {
            $l = $this->tickets->categories()->map(fn ($c) => ($c['id'] ?? 0).': '.($c['completename'] ?? $c['name'] ?? ''))->implode("\n");
        } catch (\Throwable) {
            $l = '';
        }

        return $l !== '' ? $l : '(nenhuma)';
    }

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'precisa_chamado' => ['type' => 'boolean'],
                'confianca' => ['type' => 'integer'],
                'motivo' => ['type' => 'string', 'description' => 'Uma frase explicando a decisão.'],
                'titulo' => ['type' => 'string'],
                'descricao' => ['type' => 'string'],
                'tipo' => ['type' => 'string', 'enum' => ['incident', 'request']],
                'prioridade' => ['type' => 'string', 'enum' => ['low', 'medium', 'high', 'urgent']],
                'categoria_id' => ['type' => 'integer'],
            ],
            'required' => ['precisa_chamado', 'confianca', 'motivo', 'titulo', 'descricao', 'tipo', 'prioridade', 'categoria_id'],
            'additionalProperties' => false,
        ];
    }
}
