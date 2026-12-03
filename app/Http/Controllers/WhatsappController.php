<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Repositories\Glpi\GlpiDirectoryRepositoryInterface;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use App\Services\Whatsapp\EvolutionClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * CRM do WhatsApp: lista de conversas, conversa aberta e ações da equipe.
 * Nesta etapa não há conexão: o que a equipe "envia" fica gravado como não
 * enviado (delivery = local) e sai quando a Evolution API for ligada.
 */
class WhatsappController extends Controller
{
    private const FILTROS = ['todas', 'aguardando', 'equipe', 'minhas', 'assistente', 'encerrada'];

    public function index(Request $request, GlpiDirectoryRepositoryInterface $dir, GlpiTicketRepositoryInterface $tickets): View
    {
        $user = $request->user();
        $filtro = in_array($request->query('f'), self::FILTROS, true) ? $request->query('f') : 'todas';
        $q = trim((string) $request->query('q', ''));

        $base = WhatsappConversation::query()->with(['lastMessage', 'assignee']);
        $lista = (clone $base)
            ->when($filtro === 'minhas', fn ($b) => $b->where('assigned_user_id', $user->id)->where('status', 'equipe'))
            ->when(! in_array($filtro, ['todas', 'minhas'], true), fn ($b) => $b->where('status', $filtro))
            ->when($filtro === 'todas', fn ($b) => $b->where('status', '!=', 'encerrada'))
            ->when($q !== '', function ($b) use ($q) {
                $like = '%'.mb_strtolower($q).'%';
                $digits = preg_replace('/\D/', '', $q);
                $b->where(function ($w) use ($like, $digits) {
                    $w->whereRaw('lower(coalesce(contact_name, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(glpi_user_name, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(glpi_entity, \'\')) like ?', [$like]);
                    if ($digits !== '') {
                        $w->orWhere('phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            // Aguardando equipe primeiro; depois as mais recentes.
            ->orderByRaw("case when status = 'aguardando' then 0 else 1 end")
            ->orderByDesc('last_message_at')
            ->limit(200)
            ->get();

        $contagem = WhatsappConversation::query()
            ->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status');
        $minhas = WhatsappConversation::where('assigned_user_id', $user->id)->where('status', 'equipe')->count();

        $atual = $request->filled('c')
            ? WhatsappConversation::with(['messages.user', 'assignee'])->find((int) $request->query('c'))
            : null;
        if ($atual && $atual->unread > 0) {
            $atual->update(['unread' => 0]);
        }

        return view('whatsapp.index', [
            'lista' => $lista,
            'atual' => $atual,
            'filtro' => $filtro,
            'q' => $q,
            'contagem' => $contagem,
            'minhas' => $minhas,
            'chamados' => $atual ? $this->chamadosDoCliente($atual, $tickets) : collect(),
            'clientes' => $atual && ! $atual->glpi_user_id ? $this->clientes($dir) : collect(),
            'conectado' => (bool) config('whatsapp.connected'),
        ]);
    }

    /** Aba Contatos: todos os números que já falaram com a FL, com o cliente do GLPI. */
    public function contatos(Request $request, GlpiDirectoryRepositoryInterface $dir): View
    {
        $q = trim((string) $request->query('q', ''));
        $vinculo = in_array($request->query('v'), ['sim', 'nao'], true) ? $request->query('v') : '';

        $contatos = WhatsappConversation::query()
            ->withCount(['messages as mensagens_count' => fn ($m) => $m->where('direction', '!=', 'int')])
            ->when($vinculo === 'sim', fn ($b) => $b->whereNotNull('glpi_user_id'))
            ->when($vinculo === 'nao', fn ($b) => $b->whereNull('glpi_user_id'))
            ->when($q !== '', function ($b) use ($q) {
                $like = '%'.mb_strtolower($q).'%';
                $digits = preg_replace('/\D/', '', $q);
                $b->where(function ($w) use ($like, $digits) {
                    $w->whereRaw('lower(coalesce(contact_name, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(glpi_user_name, \'\')) like ?', [$like])
                        ->orWhereRaw('lower(coalesce(glpi_entity, \'\')) like ?', [$like]);
                    if ($digits !== '') {
                        $w->orWhere('phone', 'like', '%'.$digits.'%');
                    }
                });
            })
            ->orderByDesc('last_message_at')
            ->paginate(25)->withQueryString();

        return view('whatsapp.contatos', [
            'contatos' => $contatos,
            'q' => $q,
            'vinculo' => $vinculo,
            'total' => WhatsappConversation::count(),
            'semVinculo' => WhatsappConversation::whereNull('glpi_user_id')->count(),
            'clientes' => $this->clientes($dir),
            'conectado' => (bool) config('whatsapp.connected'),
        ]);
    }

    /** Edita o contato: nome e cliente do GLPI (vazio = desvincular). */
    public function atualizarContato(Request $request, WhatsappConversation $conversa, GlpiDirectoryRepositoryInterface $dir): RedirectResponse
    {
        $data = $request->validate([
            'contact_name' => ['nullable', 'string', 'max:120'],
            'glpi_user_id' => ['nullable', 'integer'],
        ]);

        $campos = ['contact_name' => $data['contact_name'] ?? null];
        if (empty($data['glpi_user_id'])) {
            $campos += ['glpi_user_id' => null, 'glpi_user_name' => null, 'glpi_entity' => null];
        } elseif ((int) $data['glpi_user_id'] !== (int) $conversa->glpi_user_id) {
            $cliente = $dir->users()->firstWhere('id', (int) $data['glpi_user_id']);
            abort_if($cliente === null, 422, 'Cliente não encontrado no GLPI.');
            $campos += ['glpi_user_id' => $cliente['id'], 'glpi_user_name' => $cliente['name'], 'glpi_entity' => $cliente['entity'] ?? null];
        }

        $antes = $conversa->glpi_user_name;
        $conversa->update($campos);
        if (array_key_exists('glpi_user_id', $campos) && $antes !== $conversa->glpi_user_name) {
            AuditLog::record('whatsapp.vincular', "Contato WhatsApp {$conversa->phone}: cliente ".($antes ?: '—').' → '.($conversa->glpi_user_name ?: '—'));
        }

        return redirect()->route('whatsapp.contatos', $request->only('q', 'v', 'page'))->with('status', 'Contato atualizado.');
    }

    /** Equipe assume a conversa: o assistente para de responder nela. */
    public function assumir(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        $conversa->update(['status' => 'equipe', 'assigned_user_id' => $request->user()->id]);
        $this->sistema($conversa, $request->user()->name.' assumiu a conversa.');

        return $this->voltar($conversa, 'Conversa assumida.');
    }

    /** Devolve a conversa para a fila (Aguardando equipe). */
    public function devolver(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        // Enquanto o assistente só faz triagem, devolver = voltar para a fila da equipe.
        $conversa->update(['status' => 'aguardando', 'assigned_user_id' => null, 'handoff_reason' => null]);
        $this->sistema($conversa, $request->user()->name.' devolveu a conversa para a fila.');

        return $this->voltar($conversa, 'Conversa devolvida para a fila.');
    }

    public function encerrar(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        $conversa->update(['status' => 'encerrada', 'unread' => 0, 'auto_ticket_at' => null]);
        $this->sistema($conversa, 'Conversa encerrada por '.$request->user()->name.'.');

        return $this->voltar($conversa, 'Conversa encerrada.');
    }

    public function reabrir(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        $conversa->update(['status' => 'equipe', 'assigned_user_id' => $request->user()->id]);
        $this->sistema($conversa, 'Conversa reaberta por '.$request->user()->name.'.');

        return $this->voltar($conversa, 'Conversa reaberta.');
    }

    /** Resposta da equipe ao cliente. Sem conexão, fica gravada como "não enviada". */
    public function enviar(Request $request, WhatsappConversation $conversa, EvolutionClient $evolution): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:4000']]);
        $user = $request->user();

        // Quem responde passa a ser o responsável (o assistente para).
        if ($conversa->status !== 'equipe' || $conversa->assigned_user_id !== $user->id) {
            $conversa->update(['status' => 'equipe', 'assigned_user_id' => $user->id]);
        }

        $msg = WhatsappMessage::create([
            'whatsapp_conversation_id' => $conversa->id,
            'direction' => 'out',
            'author' => 'equipe',
            'user_id' => $user->id,
            'body' => $data['body'],
            'delivery' => 'local',
        ]);
        $conversa->update(['last_message_at' => now()]);

        if (! config('whatsapp.connected')) {
            return $this->voltar($conversa, 'Mensagem gravada. Ela será enviada quando o WhatsApp estiver conectado.');
        }

        // Envia pela Evolution; o status de entrega/leitura chega depois pelo webhook.
        try {
            $waId = $evolution->sendText($conversa->phone, $data['body']);
            $msg->update(['delivery' => 'enviada', 'wa_message_id' => $waId ?: null]);

            return $this->voltar($conversa, null);
        } catch (\Throwable $e) {
            $msg->update(['delivery' => 'falhou', 'meta' => ['erro' => Str::limit($e->getMessage(), 300)]]);

            return redirect()->route('whatsapp.index', ['c' => $conversa->id] + request()->only('f', 'q'))
                ->with('error', 'Não foi possível enviar pelo WhatsApp. Verifique a conexão na aba Conexão.');
        }
    }

    /** Tenta reenviar uma mensagem que falhou. */
    public function reenviar(WhatsappMessage $mensagem, EvolutionClient $evolution): RedirectResponse
    {
        abort_unless($mensagem->direction === 'out' && in_array($mensagem->delivery, ['falhou', 'local'], true), 422);
        $conversa = $mensagem->conversation;
        try {
            $waId = $evolution->sendText($conversa->phone, (string) $mensagem->body);
            $mensagem->update(['delivery' => 'enviada', 'wa_message_id' => $waId ?: null]);

            return $this->voltar($conversa, 'Mensagem reenviada.');
        } catch (\Throwable) {
            return redirect()->route('whatsapp.index', ['c' => $conversa->id])->with('error', 'Ainda não foi possível enviar. Verifique a conexão.');
        }
    }

    /** Aba Conexão: estado do número e QR Code. */
    public function conexao(EvolutionClient $evolution): View
    {
        return view('whatsapp.conexao', [
            'configurada' => $evolution->configured(),
            'estado' => $evolution->configured() ? $evolution->state() : 'nao-configurada',
            'conectado' => (bool) config('whatsapp.connected'),
            'numero' => (string) config('whatsapp.numero'),
        ]);
    }

    /** Estado atual (consultado pela tela a cada poucos segundos enquanto o QR está aberto). */
    public function conexaoEstado(EvolutionClient $evolution): JsonResponse
    {
        return response()->json(['estado' => $evolution->configured() ? $evolution->state() : 'nao-configurada']);
    }

    /** Gera o QR Code (cria a instância e registra o webhook, se preciso). */
    public function conexaoQr(EvolutionClient $evolution): JsonResponse
    {
        try {
            $qr = $evolution->connect();
            AuditLog::record('whatsapp.conectar', 'Gerou QR Code para conectar o WhatsApp');

            return response()->json(['ok' => true, 'qr' => $qr['base64'], 'estado' => $evolution->state()]);
        } catch (\Throwable $e) {
            return response()->json(['ok' => false, 'erro' => 'Não foi possível falar com a Evolution API: '.Str::limit($e->getMessage(), 200)], 502);
        }
    }

    public function conexaoSair(EvolutionClient $evolution): RedirectResponse
    {
        try {
            $evolution->logout();
            AuditLog::record('whatsapp.desconectar', 'Desconectou o WhatsApp do portal');

            return redirect()->route('whatsapp.conexao')->with('status', 'WhatsApp desconectado do portal.');
        } catch (\Throwable) {
            return redirect()->route('whatsapp.conexao')->with('error', 'Não foi possível desconectar agora.');
        }
    }

    /** Foto de perfil guardada no portal (só a equipe acessa). */
    public function foto(WhatsappConversation $conversa)
    {
        abort_unless($conversa->avatar_path && \Illuminate\Support\Facades\Storage::disk('local')->exists($conversa->avatar_path), 404);

        return response()->file(\Illuminate\Support\Facades\Storage::disk('local')->path($conversa->avatar_path), [
            'Content-Type' => 'image/jpeg',
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    /** Marca de "algo mudou" para a tela se atualizar sozinha (sem WebSocket). */
    public function atualizacoes(): JsonResponse
    {
        return response()->json([
            'marca' => (int) WhatsappMessage::max('id').'-'.(string) WhatsappConversation::max('updated_at'),
        ]);
    }

    /** Nota interna: só a equipe vê; nunca vai para o cliente. */
    public function nota(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        $data = $request->validate(['body' => ['required', 'string', 'max:2000']]);

        WhatsappMessage::create([
            'whatsapp_conversation_id' => $conversa->id,
            'direction' => 'int',
            'author' => 'nota',
            'user_id' => $request->user()->id,
            'body' => $data['body'],
        ]);

        return $this->voltar($conversa, 'Nota interna adicionada.');
    }

    /** Vincula o número a um cliente do GLPI (quando não foi reconhecido sozinho). */
    public function vincular(Request $request, WhatsappConversation $conversa, GlpiDirectoryRepositoryInterface $dir): RedirectResponse
    {
        $data = $request->validate(['glpi_user_id' => ['required', 'integer']]);
        $cliente = $dir->users()->firstWhere('id', (int) $data['glpi_user_id']);
        abort_if($cliente === null, 422, 'Cliente não encontrado no GLPI.');

        $conversa->update([
            'glpi_user_id' => $cliente['id'],
            'glpi_user_name' => $cliente['name'],
            'glpi_entity' => $cliente['entity'] ?? null,
        ]);
        $this->sistema($conversa, 'Contato vinculado ao cliente '.$cliente['name'].' por '.$request->user()->name.'.');
        AuditLog::record('whatsapp.vincular', "Vinculou o WhatsApp {$conversa->phone} ao cliente {$cliente['name']} (GLPI #{$cliente['id']})");

        return $this->voltar($conversa, 'Contato vinculado a '.$cliente['name'].'.');
    }

    /** Abre a tela de novo chamado já preenchida com o cliente e o resumo das últimas mensagens. */
    public function abrirChamado(WhatsappConversation $conversa): RedirectResponse
    {
        // Sugestão do assistente: usa o que ele montou (o técnico revisa no formulário).
        $t = $conversa->triagem;
        if (request()->boolean('sugestao') && is_array($t) && ! empty($t['precisa_chamado'])) {
            return redirect()->route('tickets.create', array_filter([
                'titulo' => $t['titulo'] ?? null,
                'descricao' => trim(($t['descricao'] ?? '')."\n\n".$this->origem($conversa).'.'),
                'solicitante' => $conversa->glpi_user_id,
                'tipo' => $t['tipo'] ?? null,
                'prioridade' => $t['prioridade'] ?? null,
                'categoria' => ($t['categoria_id'] ?? 0) ?: null,
            ]));
        }

        $ultimas = $conversa->messages()->where('author', 'cliente')->reorder()->latest('id')->limit(6)->get()->reverse();
        $descricao = $this->origem($conversa).":\n\n"
            .$ultimas->map(fn ($m) => '• '.Str::limit((string) $m->body, 300))->implode("\n");
        $titulo = Str::limit((string) optional($ultimas->last())->body, 80, '…') ?: 'Atendimento via WhatsApp';

        return redirect()->route('tickets.create', array_filter([
            'titulo' => $titulo,
            'descricao' => $descricao,
            'solicitante' => $conversa->glpi_user_id,
        ]));
    }

    /** "Analisar agora": roda a triagem desta conversa na hora. */
    public function analisar(WhatsappConversation $conversa, \App\Services\Whatsapp\Triagem $triagem): RedirectResponse
    {
        if (! $triagem->ligada()) {
            return $this->voltar($conversa, 'O assistente de triagem está desligado (falta a chave da Anthropic no .env).');
        }
        $r = $triagem->analisar($conversa);

        return $this->voltar($conversa, $r ? null : 'Não foi possível analisar agora. Tente de novo em instantes.');
    }

    /** Dispensa a sugestão (fica registrado quem dispensou). */
    public function descartarSugestao(Request $request, WhatsappConversation $conversa): RedirectResponse
    {
        $t = (array) $conversa->triagem;
        $t['sugerir'] = false;
        $t['descartada_por'] = $request->user()->name;
        $conversa->forceFill(['triagem' => $t])->save();

        return $this->voltar($conversa, null);
    }

    /** "Recebido pelo WhatsApp de Nome (número)"; sem nome de contato, só o número. */
    private function origem(WhatsappConversation $c): string
    {
        $nome = trim((string) ($c->contact_name ?: $c->glpi_user_name));

        return 'Recebido pelo WhatsApp de '.($nome !== '' ? "{$nome} ({$c->formattedPhone()})" : $c->formattedPhone());
    }

    // ------------------------------------------------------------------

    private function sistema(WhatsappConversation $conversa, string $texto): void
    {
        WhatsappMessage::create([
            'whatsapp_conversation_id' => $conversa->id,
            'direction' => 'int',
            'author' => 'sistema',
            'body' => $texto,
        ]);
    }

    private function voltar(WhatsappConversation $conversa, ?string $status): RedirectResponse
    {
        $r = redirect()->route('whatsapp.index', ['c' => $conversa->id] + request()->only('f', 'q'));

        return $status ? $r->with('status', $status) : $r;
    }

    /** Últimos chamados do cliente vinculado (GLPI fora = lista vazia). */
    private function chamadosDoCliente(WhatsappConversation $c, GlpiTicketRepositoryInterface $tickets): Collection
    {
        if (! $c->glpi_user_id) {
            return collect();
        }
        try {
            return $tickets->all(['requester_glpi_id' => (int) $c->glpi_user_id])
                ->sortByDesc(fn ($t) => $t->createdAt->getTimestamp())->take(5)->values();
        } catch (\Throwable) {
            return collect();
        }
    }

    /** Clientes do GLPI (sem a equipe) para vincular o número. */
    private function clientes(GlpiDirectoryRepositoryInterface $dir): Collection
    {
        try {
            return $dir->users()
                ->reject(fn (array $u) => UserRole::fromGlpiProfile((string) ($u['profile'] ?? ''))->isStaff())
                ->map(fn (array $u) => ['id' => (int) $u['id'], 'name' => $u['name'], 'entity' => $u['entity'] ?? null])
                ->unique('id')->sortBy('name')->values();
        } catch (\Throwable) {
            return collect();
        }
    }
}
