<?php

namespace App\Http\Controllers;

use App\Data\TicketData;
use App\Models\AuditLog;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Enums\UserRole;
use App\Mail\TicketCreatedMail;
use App\Models\User;
use App\Repositories\Glpi\GlpiDirectoryRepositoryInterface;
use App\Repositories\Glpi\GlpiInventoryRepositoryInterface;
use App\Repositories\Glpi\GlpiTicketRepositoryInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TicketController extends Controller
{
    public function __construct(
        private readonly GlpiTicketRepositoryInterface $tickets,
    ) {
    }

    public function index(Request $request, GlpiDirectoryRepositoryInterface $dir): View
    {
        $user = $request->user();
        [$base, $heading] = match ($user->role) {
            UserRole::Cliente => [$this->requesterFilter($user), 'Meus chamados'],
            UserRole::Tecnico => [$this->technicianFilter($user), 'Fila de atendimento'],
            UserRole::Gestor => [[], 'Todos os chamados'],
        };

        return $this->listView($request, $base, $heading, $dir);
    }

    /** Chamados abertos pelo próprio usuário (usado pelo técnico). */
    public function mine(Request $request, GlpiDirectoryRepositoryInterface $dir): View
    {
        return $this->listView($request, $this->requesterFilter($request->user()), 'Meus chamados', $dir);
    }

    /**
     * Mapa glpi_user_id => entidade (loja) do solicitante, com cache curto.
     * A coluna "Cliente" usa isto para refletir a loja do cliente mesmo quando
     * o chamado (por limitação do GLPI) ficou preso em outra entidade.
     *
     * @return array<int, string>
     */
    private function requesterEntityMap(GlpiDirectoryRepositoryInterface $dir): array
    {
        return cache()->remember('tickets_requester_entities', 60, fn () => $dir->users()->pluck('entity', 'id')->all());
    }

    public function show(Request $request, int|string $id, GlpiDirectoryRepositoryInterface $dir, GlpiInventoryRepositoryInterface $inventory): View
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404, 'Chamado não encontrado.');
        $this->denyIfNotOwner($request, $ticket);

        try {
            $linkedAssets = $inventory->ticketAssets((int) $ticket->id);
        } catch (\Throwable) {
            $linkedAssets = [];
        }

        return view('tickets.show', [
            'ticket' => $ticket,
            'linkedAssets' => $linkedAssets,
            'timeline' => $this->tickets->timeline($id),
            // Listas para o staff: técnicos (atribuir) e clientes (trocar solicitante).
            'technicians' => $request->user()->role === UserRole::Cliente ? collect() : $this->staffTechnicians($dir),
            'clients' => $request->user()->role === UserRole::Cliente ? collect() : $this->clientUsers($dir),
            'categories' => $request->user()->role === UserRole::Cliente ? collect() : $this->tickets->categories(),
            'attachments' => $this->tickets->attachments($id),
            // "Cliente" = entidade (loja) do solicitante; cai para a entidade do chamado se não achar.
            'clienteEntity' => $this->requesterEntityMap($dir)[$ticket->requesterGlpiId] ?? $ticket->entity,
        ]);
    }

    /** Troca o cliente (solicitante) do chamado após a abertura — só staff. */
    public function changeClient(Request $request, int|string $id, GlpiDirectoryRepositoryInterface $dir): RedirectResponse
    {
        abort_if($this->tickets->find($id) === null, 404);

        $data = $request->validate(['requester_glpi_id' => ['required', 'integer']]);

        $cliente = $dir->users()->firstWhere('id', (int) $data['requester_glpi_id']);
        abort_if($cliente === null, 422, 'Cliente não encontrado.');

        $entityId = (int) ($cliente['entity_id'] ?? 0) ?: null;
        $this->tickets->changeRequester($id, (int) $cliente['id'], $entityId, (string) $cliente['name']);
        $this->tickets->addFollowup($id, 'Cliente do chamado alterado para '.$cliente['name'].' ('.($cliente['entity'] ?? '—').') por '.$request->user()->name.'.');
        AuditLog::record('ticket.client.change', "Trocou cliente do chamado #{$id} para {$cliente['name']} (entidade #{$entityId})");

        // Se o cliente não tem loja (entidade) no GLPI, avisa — o chamado não tem para onde ir.
        if ($entityId === null) {
            return back()->with('error', 'Cliente "'.$cliente['name'].'" não tem loja (entidade) definida no GLPI. Ajuste a entidade do usuário no GLPI para o chamado ir para a loja.');
        }

        // Confirma a entidade resultante (diagnóstico: mostra para onde o chamado foi).
        $depois = $this->tickets->find($id);

        return back()->with('status', 'Cliente atualizado para '.$cliente['name'].'. Entidade do chamado: '.($depois?->entity ?? '—').'.');
    }

    /** Anexa arquivos (imagens/PDF) a um chamado existente. */
    public function storeAttachment(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $this->denyIfNotOwner($request, $ticket);

        $request->validate([
            'files' => ['required', 'array', 'max:5'],
            'files.*' => ['file', 'mimetypes:image/jpeg,image/png,image/gif,image/webp,application/pdf', 'max:8192'],
        ]);

        try {
            foreach ($request->file('files', []) as $file) {
                $this->tickets->addAttachment($id, $file->getRealPath(), $file->getClientOriginalName());
            }
        } catch (\Illuminate\Http\Client\RequestException $e) {
            $detail = (string) ($e->response?->json('1') ?? $e->response?->json('0') ?? 'o GLPI recusou o envio');

            return back()->with('error', 'Não foi possível anexar: '.$detail);
        }

        return back()->with('status', 'Anexo(s) enviado(s).');
    }

    /**
     * Serve um anexo INLINE (proxy do GLPI): permite exibir imagens direto na
     * página (o navegador não consegue chamar a API do GLPI com os tokens).
     */
    public function showAttachment(Request $request, int|string $id, int $docId): \Illuminate\Http\Response
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $this->denyIfNotOwner($request, $ticket);

        // O documento precisa pertencer a ESTE chamado (evita ler doc alheio por id).
        abort_unless(
            $this->tickets->attachments($id)->contains(fn (array $a) => $a['id'] === $docId),
            404, 'Anexo não encontrado neste chamado.',
        );

        $file = $this->tickets->downloadAttachment($docId);

        // Só imagem (exceto SVG) e PDF abrem na tela. Qualquer outro tipo — que pode ter
        // sido anexado direto no GLPI (HTML, SVG…) — vira download e roda isolado, para
        // não executar script no domínio do portal (XSS).
        $mime = strtolower((string) $file['mime']);
        $inline = ($mime !== 'image/svg+xml' && str_starts_with($mime, 'image/')) || $mime === 'application/pdf';
        $nome = str_replace(['"', "\r", "\n"], '', (string) $file['filename']);

        return response($file['content'], 200, array_filter([
            'Content-Type' => $inline ? $mime : 'application/octet-stream',
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.$nome.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => $inline ? null : "sandbox; default-src 'none'",
            'Cache-Control' => 'private, max-age=300',
        ]));
    }

    /** Técnicos/gestores do GLPI, para o seletor "Atribuir a". */
    private function staffTechnicians(GlpiDirectoryRepositoryInterface $dir): Collection
    {
        return $dir->users()
            ->filter(fn (array $u) => UserRole::fromGlpiProfile((string) ($u['profile'] ?? ''))->isStaff())
            ->map(fn (array $u) => ['id' => (int) $u['id'], 'name' => $u['name']])
            ->unique('id')->sortBy('name')->values();
    }

    /** Clientes (solicitantes possíveis) para o staff abrir chamado em nome deles. */
    private function clientUsers(GlpiDirectoryRepositoryInterface $dir): Collection
    {
        return $dir->users()
            ->reject(fn (array $u) => UserRole::fromGlpiProfile((string) ($u['profile'] ?? ''))->isStaff())
            ->map(fn (array $u) => [
                'id' => (int) $u['id'],
                'name' => $u['name'],
                'entity' => $u['entity'] ?? null,
            ])
            ->unique('id')->sortBy('name')->values();
    }

    public function create(Request $request, GlpiDirectoryRepositoryInterface $dir, GlpiInventoryRepositoryInterface $inventory): View
    {
        $isStaff = $request->user()->role !== UserRole::Cliente;

        return view('tickets.create', [
            // Chamado aberto a partir de um equipamento do inventário (?ativo=Tipo:ID).
            'asset' => $this->resolveAsset((string) $request->query('ativo', ''), $inventory),
            'priorities' => TicketPriority::cases(),
            'types' => TicketType::cases(),
            'categories' => $this->tickets->categories(),
            'isStaff' => $isStaff,
            // Só o staff escolhe solicitante/técnico; cliente abre em nome próprio.
            'clients' => $isStaff ? $this->clientUsers($dir) : collect(),
            'technicians' => $isStaff ? $this->staffTechnicians($dir) : collect(),
        ]);
    }

    /**
     * "Tipo:ID" → dados do equipamento, só se ele existir e for visível ao usuário
     * (a leitura é escopada pela entidade dele no GLPI).
     *
     * @return array{itemtype:string,id:int,name:string,type:string,ref:string}|null
     */
    private function resolveAsset(string $ref, GlpiInventoryRepositoryInterface $inventory): ?array
    {
        if (! preg_match('/^([A-Za-z0-9_]+):(\d+)$/', $ref, $m) || ! array_key_exists($m[1], $inventory->types())) {
            return null;
        }

        try {
            $details = $inventory->assetDetails($m[1], (int) $m[2]);
        } catch (\Throwable) {
            return null;
        }

        return $details === null ? null : [
            'itemtype' => $m[1],
            'id' => (int) $m[2],
            'name' => (string) ($details['name'] ?? ''),
            'type' => $inventory->types()[$m[1]]['label'],
            'ref' => $ref,
        ];
    }

    public function store(Request $request, GlpiDirectoryRepositoryInterface $dir, GlpiInventoryRepositoryInterface $inventory): RedirectResponse
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'description' => ['required', 'string'],
            'priority' => ['required', 'string'],
            'type' => ['required', 'string'],
            'category_id' => ['nullable', 'integer'],
            'category' => ['nullable', 'string'],
            'contact_email' => ['nullable', 'email', 'max:255'],
            'asset_ref' => ['nullable', 'string', 'max:80', 'regex:/^[A-Za-z0-9_]+:\d+$/'],
            'due_date' => ['nullable', 'date'],
            'requester_glpi_id' => ['nullable', 'integer'],
            'requester_name' => ['nullable', 'string', 'max:150'],
            'technician_glpi_id' => ['nullable', 'integer'],
            'technician_name' => ['nullable', 'string', 'max:150'],
            'files' => ['nullable', 'array', 'max:5'],
            'files.*' => ['file', 'mimetypes:image/jpeg,image/png,image/gif,image/webp,application/pdf', 'max:8192'],
        ]);

        $user = $request->user();
        $isStaff = $user->role !== UserRole::Cliente;

        // Solicitante: staff pode abrir em nome de um cliente; cliente sempre é ele mesmo.
        $requester = ($isStaff && ! empty($data['requester_glpi_id']))
            ? ['requester' => $data['requester_name'] ?: 'Cliente', 'requester_glpi_id' => (int) $data['requester_glpi_id']]
            : $this->requesterFilter($user);

        // Entidade do chamado = entidade do SOLICITANTE (não a de quem abre).
        // Resolvida no servidor pelo diretório do GLPI (não confia no formulário).
        $requesterId = (int) ($requester['requester_glpi_id'] ?? $user->glpi_id);
        $entityId = optional($dir->users()->firstWhere('id', $requesterId))['entity_id'] ?? null;

        // Técnico responsável: só o staff atribui (opcional) já na abertura.
        $technician = ($isStaff && ! empty($data['technician_glpi_id']))
            ? ['technician' => $data['technician_name'] ?: 'Técnico', 'technician_glpi_id' => (int) $data['technician_glpi_id']]
            : [];

        // E-mail do cliente: o digitado no formulário; senão o do solicitante no portal.
        $clientEmail = $data['contact_email'] ?? null;
        if (! $clientEmail) {
            $clientEmail = User::where('glpi_id', $requesterId)->value('email');
        }
        if (! $clientEmail || str_ends_with($clientEmail, '@glpi.local') || ! filter_var($clientEmail, FILTER_VALIDATE_EMAIL)) {
            $clientEmail = null;
        }
        // Com SMTP do portal ativo, a confirmação sai pelo portal e o GLPI não
        // dispara o "Novo chamado" (evita e-mail duplicado ao cliente).
        $portalSendsMail = ! in_array(config('mail.default'), ['log', 'array'], true);

        $ticket = $this->tickets->create([
            'title' => $data['title'],
            'description' => $data['description'],
            'priority' => $data['priority'],
            'type' => $data['type'],
            'category_id' => $data['category_id'] ?? null,
            'category' => $data['category'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'entity_id' => $entityId ? (int) $entityId : null,
            'disable_glpi_notification' => $clientEmail !== null && $portalSendsMail,
            ...$requester,
            ...$technician,
        ]);

        // Respostas/solução/fechamento (notificações do GLPI) vão para o e-mail informado.
        if (! empty($data['contact_email'])) {
            try {
                $this->tickets->setRequesterNotificationEmail($ticket->id, $data['contact_email']);
            } catch (\Throwable $e) {
                Log::warning('Não foi possível gravar o e-mail de notificação no chamado #'.$ticket->id.': '.$e->getMessage());
            }
        }

        // Vincula o equipamento (aberto a partir do inventário) — histórico de defeitos.
        if (! empty($data['asset_ref']) && ($asset = $this->resolveAsset($data['asset_ref'], $inventory))) {
            try {
                $inventory->linkTicket($asset['itemtype'], $asset['id'], (int) $ticket->id);
            } catch (\Throwable $e) {
                Log::warning('Não foi possível vincular o equipamento ao chamado #'.$ticket->id.': '.$e->getMessage());
            }
        }

        // Anexos enviados junto com a abertura (falha num anexo não perde o chamado).
        foreach ($request->file('files', []) as $file) {
            try {
                $this->tickets->addAttachment($ticket->id, $file->getRealPath(), $file->getClientOriginalName());
            } catch (\Throwable) {
                // segue: o chamado já foi criado
            }
        }

        // Guarda o e-mail informado no cadastro do SOLICITANTE no portal (nunca no
        // de quem abriu pela equipe), se ele ainda usa @glpi.local e o e-mail está livre.
        if (! empty($data['contact_email'])) {
            $requesterUser = User::where('glpi_id', $requesterId)->first();
            if ($requesterUser && str_ends_with((string) $requesterUser->email, '@glpi.local')
                && ! User::where('email', $data['contact_email'])->exists()) {
                $requesterUser->update(['email' => $data['contact_email']]);
            }
        }

        // E-mails via SMTP do portal DEPOIS de responder ao navegador: quem abre o
        // chamado não espera o servidor de e-mail.
        $ticketUrl = route('tickets.show', $ticket->id);
        app()->terminating(fn () => $this->sendTicketCreatedMails($ticket, $ticketUrl, $clientEmail));

        return redirect()->route('tickets.show', $ticket->id)
            ->with('status', "Chamado \"{$ticket->title}\" aberto com sucesso (#{$ticket->id}).");
    }

    private function sendTicketCreatedMails(TicketData $ticket, string $ticketUrl, ?string $clientEmail): void
    {
        try {
            $supportEmail = config('mail.support_address', config('mail.from.address'));

            Log::info('Preparando disparo de e-mail para o chamado #'.$ticket->id, [
                'mailer' => config('mail.default'),
                'host' => config('mail.mailers.smtp.host'),
                'from' => config('mail.from.address'),
                'client_email' => $clientEmail,
                'support_email' => $supportEmail,
            ]);

            // Envia e-mail de confirmação ao cliente
            if ($clientEmail) {
                Mail::to($clientEmail)->send(new TicketCreatedMail($ticket, $ticketUrl, isStaffNotification: false));
                Log::info('E-mail de confirmação enviado ao cliente: '.$clientEmail);
            }

            // Envia alerta para a equipe de suporte Fourline
            if ($supportEmail && filter_var($supportEmail, FILTER_VALIDATE_EMAIL) && $supportEmail !== $clientEmail) {
                Mail::to($supportEmail)->send(new TicketCreatedMail($ticket, $ticketUrl, isStaffNotification: true));
                Log::info('E-mail de alerta enviado ao suporte: '.$supportEmail);
            }
        } catch (\Throwable $e) {
            Log::error('Falha ao enviar e-mail do chamado #'.$ticket->id.': '.$e->getMessage(), [
                'exception' => $e,
            ]);
        }
    }

    public function addComment(Request $request, int|string $id): RedirectResponse
    {
        $request->validate(['content' => ['required', 'string', 'max:2000']]);
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $this->denyIfNotOwner($request, $ticket);

        $this->tickets->addFollowup($id, $request->string('content')->value());

        return redirect()->route('tickets.show', $id)->with('status', 'Comentário adicionado.');
    }

    public function assign(Request $request, int|string $id): RedirectResponse
    {
        abort_if($this->tickets->find($id) === null, 404);

        $data = $request->validate([
            'technician_glpi_id' => ['nullable', 'integer'],
            'technician_name' => ['nullable', 'string', 'max:150'],
        ]);

        $user = $request->user();
        // Sem técnico informado = "assumir" (atribui a si mesmo).
        $toId = ! empty($data['technician_glpi_id']) ? (int) $data['technician_glpi_id'] : (int) $user->glpi_id;
        $self = $toId === (int) $user->glpi_id;
        $toName = $self ? $user->name : ($data['technician_name'] ?: 'Técnico');

        $this->tickets->update($id, [
            'technician' => $toName,
            'technician_glpi_id' => $toId,
            'status' => TicketStatus::InProgress->value,
        ]);
        $this->tickets->addFollowup($id, $self
            ? 'Chamado assumido por '.$user->name.'.'
            : 'Chamado atribuído a '.$toName.' por '.$user->name.'.');

        return back()->with('status', $self ? 'Você assumiu o chamado.' : 'Chamado atribuído a '.$toName.'.');
    }

    public function updateSla(Request $request, int|string $id): RedirectResponse
    {
        abort_if($this->tickets->find($id) === null, 404);
        $data = $request->validate(['due_date' => ['required', 'date']]);

        $this->tickets->update($id, ['due_date' => $data['due_date']]);
        $prazo = \Carbon\CarbonImmutable::parse($data['due_date'])->format('d/m/Y H:i');
        $this->tickets->addFollowup($id, 'Prazo (SLA) definido para '.$prazo.'.');

        return back()->with('status', 'Prazo atualizado para '.$prazo.'.');
    }

    private const FECHADO_TRAVADO = 'O GLPI não altera chamado Fechado. Mude a situação para Resolvido, corrija a data e feche de novo.';

    /** Corrige a data de abertura (ex.: chamado registrado depois do atendimento) — staff. */
    public function updateOpenedAt(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $data = $request->validate(
            ['opened_at' => ['required', 'date', 'before_or_equal:now']],
            ['opened_at.before_or_equal' => 'A data de abertura não pode ser no futuro.'],
        );

        if ($ticket->status === TicketStatus::Closed) {
            return back()->withErrors(['opened_at' => self::FECHADO_TRAVADO]);
        }
        $nova = \Carbon\CarbonImmutable::parse($data['opened_at']);
        if ($ticket->solvedAt !== null && $nova->gt($ticket->solvedAt)) {
            return back()->withInput()->withErrors(['opened_at' => "A abertura não pode ser depois do fechamento ({$ticket->solvedAt->format('d/m/Y H:i')})."]);
        }

        $de = $ticket->createdAt->format('d/m/Y H:i');
        $para = $nova->format('d/m/Y H:i');
        if ($de === $para) {
            return back()->with('status', 'A data de abertura já era '.$para.'.');
        }

        $atualizado = $this->tickets->update($id, ['opened_at' => $data['opened_at']]);
        // O GLPI pode recusar a data sem devolver erro: confere antes de dizer que salvou.
        if ($atualizado->createdAt->format('d/m/Y H:i') !== $para) {
            return back()->withInput()->withErrors(['opened_at' => 'O GLPI não aceitou essa data. Nada foi alterado.']);
        }
        $this->tickets->addFollowup($id, "Data de abertura alterada de {$de} para {$para} por {$request->user()->name}.");
        AuditLog::record('ticket.opened_at', "Alterou a abertura do chamado #{$id} de {$de} para {$para}");

        return back()->with('status', 'Data de abertura alterada para '.$para.'.');
    }

    /** Corrige a data de fechamento; se o chamado ainda está aberto, também o resolve — staff. */
    public function updateClosedAt(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $data = $request->validate(
            ['closed_at' => ['required', 'date', 'before_or_equal:now']],
            ['closed_at.before_or_equal' => 'A data de fechamento não pode ser no futuro.'],
        );

        if ($ticket->status === TicketStatus::Closed) {
            return back()->withErrors(['closed_at' => self::FECHADO_TRAVADO]);
        }
        $nova = \Carbon\CarbonImmutable::parse($data['closed_at']);
        if ($nova->lt($ticket->createdAt->startOfMinute())) {
            return back()->withInput()->withErrors(['closed_at' => "O fechamento não pode ser antes da abertura ({$ticket->createdAt->format('d/m/Y H:i')})."]);
        }

        $para = $nova->format('d/m/Y H:i');
        $de = $ticket->solvedAt?->format('d/m/Y H:i');
        $aberto = $ticket->status !== TicketStatus::Solved;
        if (! $aberto && $de === $para) {
            return back()->with('status', 'A data de fechamento já era '.$para.'.');
        }

        // O GLPI grava a hora atual ao mudar a situação: primeiro resolve, depois corrige a data.
        if ($aberto) {
            $this->tickets->update($id, ['status' => TicketStatus::Solved->value]);
        }
        // Mesmo minuto da abertura: usa a hora cheia dela, para o GLPI não ver fechamento antes da abertura.
        $gravar = $nova->lt($ticket->createdAt) ? $ticket->createdAt : $nova;
        $atualizado = $this->tickets->update($id, ['closed_at' => $gravar->format('Y-m-d H:i:s')]);
        if ($atualizado->solvedAt?->format('d/m/Y H:i') !== $para) {
            return back()->withInput()->withErrors(['closed_at' => 'O GLPI não aceitou essa data.'.($aberto ? ' O chamado ficou Resolvido com a data de agora.' : ' Nada foi alterado.')]);
        }

        $texto = $aberto ? "Chamado resolvido em {$para}" : "Data de fechamento alterada de {$de} para {$para}";
        $this->tickets->addFollowup($id, "{$texto} por {$request->user()->name}.");
        AuditLog::record('ticket.closed_at', "Chamado #{$id}: {$texto}");

        return back()->with('status', $texto.'.');
    }

    /** Troca a categoria do chamado (ITILCategory do GLPI) — staff. */
    public function updateCategory(Request $request, int|string $id): RedirectResponse
    {
        abort_if($this->tickets->find($id) === null, 404);
        $data = $request->validate(['category_id' => ['required', 'integer', 'min:1']]);

        $cat = $this->tickets->categories()->firstWhere('id', (int) $data['category_id']);
        abort_if($cat === null, 422, 'Categoria inválida.');
        $nome = $cat['completename'] ?: $cat['name'];

        $this->tickets->update($id, ['category_id' => (int) $data['category_id']]);
        $this->tickets->addFollowup($id, 'Categoria alterada para "'.$nome.'" por '.$request->user()->name.'.');

        return back()->with('status', 'Categoria alterada para "'.$nome.'".');
    }

    public function updateStatus(Request $request, int|string $id): RedirectResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::enum(TicketStatus::class)],
            'note' => ['nullable', 'string', 'max:2000'],
        ]);
        abort_if($this->tickets->find($id) === null, 404);

        $this->tickets->update($id, ['status' => $data['status']]);
        $label = TicketStatus::from($data['status'])->label();
        $by = $request->user()->name;
        $note = ! empty($data['note']) ? ' '.$data['note'] : '';
        $this->tickets->addFollowup($id, 'Status alterado para "'.$label.'" por '.$by.'.'.$note);

        return back()->with('status', 'Status atualizado para "'.$label.'".');
    }

    /** Exclui o chamado (move para a lixeira do GLPI) — staff. */
    public function destroy(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);

        $this->tickets->delete($id);
        AuditLog::record('ticket.delete', "Excluiu (lixeira) o chamado #{$id} \"{$ticket->title}\"");

        return redirect()->route('tickets.index')
            ->with('status', "Chamado #{$id} excluído (movido para a lixeira do GLPI).");
    }

    public function approve(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $this->denyIfNotOwner($request, $ticket);
        $this->tickets->update($id, ['status' => TicketStatus::Closed->value]);
        $this->tickets->addFollowup($id, 'Solução aprovada pelo solicitante. Chamado encerrado.');

        return back()->with('status', 'Chamado encerrado. Obrigado pelo retorno!');
    }

    public function reopen(Request $request, int|string $id): RedirectResponse
    {
        $ticket = $this->tickets->find($id);
        abort_if($ticket === null, 404);
        $this->denyIfNotOwner($request, $ticket);
        $this->tickets->update($id, ['status' => TicketStatus::InProgress->value]);
        $this->tickets->addFollowup($id, 'Chamado reaberto pelo solicitante.');

        return back()->with('status', 'Chamado reaberto.');
    }

    /**
     * Filtro/atributos de solicitante. Inclui o nome (driver Fake) e o
     * glpi_id (driver Api filtra pelos atores do GLPI).
     */
    private function requesterFilter($user): array
    {
        return array_filter([
            'requester' => $user->name,
            'requester_glpi_id' => $user->glpi_id,
        ], fn ($v) => $v !== null);
    }

    private function technicianFilter($user): array
    {
        return array_filter([
            'technician' => $user->name,
            'technician_glpi_id' => $user->glpi_id,
        ], fn ($v) => $v !== null);
    }

    private function denyIfNotOwner(Request $request, TicketData $ticket): void
    {
        $user = $request->user();
        if ($user->role !== UserRole::Cliente) {
            return;
        }

        // O repositório lê o chamado com o TOKEN do próprio usuário no GLPI,
        // então o GLPI já aplicou a visibilidade dele: se find() devolveu o
        // chamado, o cliente tem acesso. Com sessão GLPI ativa, confiamos nisso
        // (era aqui que nascia o falso 403 por divergência de nome/ID).
        if (session('glpi_token')) {
            return;
        }

        // Sem token de usuário (fallback raro pela conta de serviço): garante
        // que o chamado é do próprio solicitante comparando com a lista dele.
        $owns = $this->tickets->all($this->requesterFilter($user))
            ->contains(fn (TicketData $t) => (string) $t->id === (string) $ticket->id);

        abort_unless($owns, 403, 'Você não tem acesso a este chamado.');
    }

    private function listView(Request $request, array $base, string $heading, GlpiDirectoryRepositoryInterface $dir): View
    {
        $filters = $base;
        $status = $request->string('status')->value();
        // 'all' = mostrar tudo (inclui fechados); um status específico filtra por ele.
        if ($status !== '' && $status !== 'all') {
            $filters['status'] = $status;
        }

        $all = $this->tickets->all($filters);

        // Padrão (sem filtro): esconde os chamados FECHADOS, mostrando só os ativos.
        if ($status === '') {
            $all = $all->reject(fn (TicketData $t) => $t->status === TicketStatus::Closed)->values();
        }

        // Equipe: "Atribuídos a mim" (técnico do chamado = usuário logado). A escolha
        // fica lembrada na sessão até ele voltar para "Todos".
        $user = $request->user();
        $canFilterMine = $user->role !== UserRole::Cliente;
        if ($request->has('meus')) {
            session(['tickets_meus' => $request->boolean('meus')]);
        }
        $onlyMine = $canFilterMine && (bool) session('tickets_meus', false);
        $isMine = fn (TicketData $t) => ($user->glpi_id && $t->technicianGlpiId === (int) $user->glpi_id)
            || ($t->technicianGlpiId === null && $t->technicianName !== null && $t->technicianName === $user->name);
        $mineCount = $canFilterMine ? $all->filter($isMine)->count() : null;
        if ($onlyMine) {
            $all = $all->filter($isMine)->values();
        }

        $reqEntities = $this->requesterEntityMap($dir);

        $q = trim((string) $request->string('q'));
        if ($q !== '') {
            $needle = mb_strtolower($q);
            $needleAscii = Str::ascii($needle);

            $all = $all->filter(function (TicketData $t) use ($needle, $needleAscii, $reqEntities) {
                $clientEntity = (string) ($reqEntities[$t->requesterGlpiId] ?? $t->entity);
                $searchable = [
                    $t->title,
                    (string) $t->id,
                    $t->entity,
                    $clientEntity,
                    $t->requesterName,
                ];

                foreach ($searchable as $field) {
                    $lower = mb_strtolower((string) $field);
                    if (str_contains($lower, $needle) || str_contains(Str::ascii($lower), $needleAscii)) {
                        return true;
                    }
                }

                return false;
            })->values();
        }

        // Mais recente primeiro (ID decrescente: 321 em vez de 123)
        $all = $all->sortByDesc(fn (TicketData $t) => (int) $t->id)->values();

        $perPageOptions = [10, 25, 50, 100];
        $perPage = (int) $request->integer('per_page', 10);
        if (! in_array($perPage, $perPageOptions, true)) {
            if ($perPage >= 5 && $perPage <= 100) {
                $perPageOptions[] = $perPage;
                sort($perPageOptions);
            } else {
                $perPage = 10;
            }
        }

        $page = max(1, (int) $request->integer('page', 1));
        $tickets = new LengthAwarePaginator(
            $all->forPage($page, $perPage)->values(),
            $all->count(),
            $perPage,
            $page,
            ['path' => $request->url(), 'query' => $request->query()],
        );

        return view('tickets.index', [
            'tickets' => $tickets,
            'statuses' => TicketStatus::cases(),
            'currentStatus' => $status,
            'q' => $q,
            'perPage' => $perPage,
            'perPageOptions' => $perPageOptions,
            'heading' => $onlyMine ? 'Atribuídos a mim' : $heading,
            'reqEntities' => $reqEntities,
            'canFilterMine' => $canFilterMine,
            'onlyMine' => $onlyMine,
            'mineCount' => $mineCount,
        ]);
    }
}
