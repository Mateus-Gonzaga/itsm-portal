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
 * Um técnico confirma pelo botão "Abrir chamado".
 *
 * As condições (liga/desliga, certeza mínima, regras, palavras ignoradas e
 * horário) vêm da tela Configurações > Assistente do WhatsApp (AssistenteConfig).
 * Antes da IA, um filtro de regras (grátis) descarta conversas triviais.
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

    /** Tem chave e não foi desligado (no .env ou na tela). */
    public function ligada(?array $cfg = null): bool
    {
        $cfg ??= AssistenteConfig::atual();

        return AssistenteConfig::chaveApi() !== ''
            && config('whatsapp.triagem.modo') !== 'desligado'
            && ! empty($cfg['ligado']);
    }

    /** Conversa com fala nova do cliente desde a última análise? */
    public function pendente(WhatsappConversation $c): bool
    {
        $ultima = $c->messages()->where('author', 'cliente')->max('created_at');

        return $ultima !== null && ($c->triagem_em === null || $c->triagem_em->lt($ultima));
    }

    /** Filtro grátis: true = só cumprimentos ou palavras que o gestor mandou ignorar. */
    public function trivial(array $falas, array $ignorar = []): bool
    {
        foreach ($falas as $t) {
            $n = Str::lower(trim(preg_replace('/[^\p{L}\p{N}\s?]/u', '', (string) $t)));
            if ($n === '' || in_array($n, self::TRIVIAIS, true) || mb_strlen($n) <= 3) {
                continue;
            }
            if ($ignorar && collect($ignorar)->contains(fn ($p) => str_contains($n, $p))) {
                continue; // fala sobre assunto que o gestor marcou como "não é chamado"
            }

            return false;
        }

        return true;
    }

    /**
     * Analisa a conversa e grava em $c->triagem. Retorna o resultado (ou null se não rodou).
     *
     * @return array<string, mixed>|null
     */
    public function analisar(WhatsappConversation $c): ?array
    {
        $cfg = AssistenteConfig::atual();
        if (! $this->ligada($cfg)) {
            return null;
        }

        $msgs = $c->messages()->whereIn('author', ['cliente', 'equipe', 'assistente'])
            ->reorder()->latest('id')->limit(20)->get()->reverse()->values();
        $linhas = $msgs->map(fn ($m) => [
            'quem' => $m->author === 'cliente' ? 'cliente' : 'equipe',
            'quando' => $m->created_at->format('d/m H:i'),
            'texto' => (! empty($m->meta['nome']) && $c->isGroup() ? '['.$m->meta['nome'].'] ' : '').($m->body ?: '('.($m->media_type ?: 'mídia').')'),
        ])->all();

        $r = $this->consultar($linhas, $cfg, 'analise');
        if ($r === null) {
            Log::warning('Triagem WhatsApp falhou', ['conversa' => $c->id]);

            return null;
        }
        $c->forceFill(['triagem' => $r, 'triagem_em' => now()])->save();
        Cache::put(Recebimento::CACHE_MUDANCA, now()->getTimestamp(), now()->addDay());

        return $r;
    }

    /**
     * Núcleo da triagem (usado também pelo "Simular" da tela de configuração; não grava nada).
     *
     * @param  array<int, array{quem:string,quando?:string,texto:string}>  $linhas
     * @return array<string, mixed>|null
     */
    public function consultar(array $linhas, array $cfg, string $origem = 'simulacao'): ?array
    {
        $doCliente = collect($linhas)->where('quem', 'cliente')->pluck('texto')->all();
        if ($this->trivial($doCliente, AssistenteConfig::palavrasIgnorar($cfg))) {
            ConsumoIa::registrar($origem, 'regras');

            return $this->fechar([
                'precisa_chamado' => false, 'confianca' => 100, 'motivo' => 'Só cumprimentos, agradecimentos ou assuntos marcados para ignorar.',
                'titulo' => '', 'descricao' => '', 'tipo' => 'request', 'prioridade' => 'medium', 'categoria_id' => 0,
                'fonte' => 'regras',
            ], $cfg);
        }

        $conversa = collect($linhas)->map(fn ($l) => '['.($l['quando'] ?? '').'] '.($l['quem'] === 'cliente' ? 'CLIENTE' : 'FOURLINE').': '.$l['texto'])->implode("\n");

        try {
            $client = new Client(apiKey: AssistenteConfig::chaveApi());
            $resp = $client->messages->create(
                model: (string) config('whatsapp.triagem.modelo'),
                maxTokens: 2000,
                system: $this->instrucoes($cfg),
                messages: [['role' => 'user', 'content' => "Conversa:\n".$conversa]],
                outputConfig: ['effort' => 'low', 'format' => ['type' => 'json_schema', 'schema' => self::schema()]],
            );
        } catch (\Throwable $e) {
            Log::warning('Triagem WhatsApp: erro na API', ['erro' => $e->getMessage()]);

            return null;
        }

        $modelo = (string) config('whatsapp.triagem.modelo');
        ConsumoIa::registrar($origem, 'ia', $modelo, (int) ($resp->usage->inputTokens ?? 0), (int) ($resp->usage->outputTokens ?? 0));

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

        return $this->fechar($dados, $cfg);
    }

    private function fechar(array $dados, array $cfg): array
    {
        $dados['sugerir'] = (bool) $dados['precisa_chamado'] && $dados['confianca'] >= (int) $cfg['confianca'];

        return $dados;
    }

    private function instrucoes(array $cfg): string
    {
        $categorias = $this->categorias();
        $txt = <<<TXT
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
        $regras = AssistenteConfig::regras($cfg);
        if ($regras) {
            $txt .= "\n\nRegras da FOURLINE (definidas pelo gestor; seguem por cima das orientações acima):\n"
                .collect($regras)->map(fn ($r) => '- '.$r)->implode("\n");
        }

        return $txt;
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
