<?php

namespace App\Repositories\Glpi;

use App\Data\TicketComment;
use App\Data\TicketData;
use App\Enums\TicketPriority;
use App\Enums\TicketStatus;
use App\Enums\TicketType;
use App\Repositories\Glpi\Support\GlpiCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Implementação REAL contra a API REST do GLPI 11 (apirest.php).
 *
 * Autentica via Basic auth (initSession) e reusa o session_token durante a
 * requisição. Mapeia os campos do GLPI para os DTOs neutros (TicketData /
 * TicketComment) — ninguém acima desta classe conhece o formato do GLPI.
 */
class ApiGlpiTicketRepository implements GlpiTicketRepositoryInterface
{
    private ?string $sessionToken = null;

    /** Mapa id->nome de exibição dos usuários do GLPI, carregado sob demanda. */
    private ?array $userMap = null;

    /** Listagem completa já montada nesta requisição. */
    private ?Collection $allTicketsMemo = null;

    public function __construct(
        private readonly string $apiUrl,
        private readonly string $appToken,
        private readonly string $user,
        private readonly string $password,
    ) {
    }

    public function all(array $filters = []): Collection
    {
        // Cache curto por escopo de visibilidade; qualquer escrita invalida.
        return GlpiCache::remember('tickets', GlpiCache::scope().':all:'.md5(json_encode($filters)), 60,
            fn () => $this->loadAll($filters));
    }

    private function loadAll(array $filters): Collection
    {
        // Filtro por ator (solicitante/técnico) usa a busca do GLPI, que conhece
        // os atores; os chamados vêm da listagem em lote (sem 1 leitura por chamado).
        if (! empty($filters['requester_glpi_id'])) {
            $tickets = $this->ticketsByActor(4, (int) $filters['requester_glpi_id']);
        } elseif (! empty($filters['technician_glpi_id'])) {
            $tickets = $this->ticketsByActor(5, (int) $filters['technician_glpi_id']);
        } else {
            $tickets = $this->allTickets();
        }

        if (! empty($filters['status'])) {
            $tickets = $tickets->filter(fn (TicketData $t) => $t->status->value === $filters['status']);
        }
        // Fallback por nome (driver Fake passa nome; mantém compatibilidade).
        if (empty($filters['requester_glpi_id']) && ! empty($filters['requester'])) {
            $tickets = $tickets->filter(fn (TicketData $t) => $t->requesterName === $filters['requester']);
        }
        if (empty($filters['technician_glpi_id']) && ! empty($filters['technician'])) {
            $tickets = $tickets->filter(fn (TicketData $t) => $t->technicianName === $filters['technician']);
        }

        // Mais recente primeiro (ID decrescente: 321 em vez de 123)
        return $tickets->sortByDesc(fn (TicketData $t) => (int) $t->id)->values();
    }

    /** Lista todos os chamados (visão do gestor) via getAllItems. */
    private function allTickets(): Collection
    {
        if ($this->allTicketsMemo !== null) {
            return $this->allTicketsMemo;
        }

        $rows = GlpiCache::fetchAll($this->client(), '/Ticket', ['expand_dropdowns' => 'true']);
        if ($rows === []) {
            return collect();
        }

        $allActors = $this->allTicketActors();

        return $this->allTicketsMemo = collect($rows)->map(function (array $t) use ($allActors) {
            $id = (int) ($t['id'] ?? 0);
            $actors = $allActors[$id] ?? null;

            // Se o bulk /Ticket_User falhou ou não trouxe o chamado, busca pontual
            if ($actors === null && empty($allActors)) {
                $actors = $this->ticketActors($id);
            }

            return $this->toTicketData($t, $actors);
        })->values();
    }

    /**
     * Chamados em que o usuário GLPI é o ator do tipo informado
     * (campo 4 = solicitante, 5 = técnico atribuído na busca do GLPI).
     */
    private function ticketsByActor(int $field, int $glpiUserId): Collection
    {
        $resp = $this->client()->get('/search/Ticket', [
            'criteria[0][field]' => $field,
            'criteria[0][searchtype]' => 'equals',
            'criteria[0][value]' => $glpiUserId,
            'forcedisplay[0]' => 2, // 2 = id
            'range' => '0-4999',
        ]);

        if (! $resp->successful()) {
            return collect();
        }

        $ids = collect($resp->json('data') ?? [])
            ->map(fn (array $row) => (int) ($row['2'] ?? 0))
            ->filter()
            ->values();

        if ($ids->isEmpty()) {
            return collect();
        }

        // Monta a partir da listagem em lote (mesmo token = mesma visibilidade);
        // só cai na leitura individual se algum ID não vier na listagem.
        $byId = $this->allTickets()->keyBy(fn (TicketData $t) => (int) $t->id);

        return $ids->map(fn (int $id) => $byId->get($id) ?? $this->loadOne($id))->filter()->values();
    }

    public function find(int|string $id): ?TicketData
    {
        return GlpiCache::remember('tickets', GlpiCache::scope().':find:'.(int) $id, 30,
            fn () => $this->loadOne((int) $id));
    }

    private function loadOne(int $id): ?TicketData
    {
        $resp = $this->client()->get("/Ticket/{$id}", ['expand_dropdowns' => 'true']);

        if ($resp->status() === 404 || ! $resp->successful()) {
            return null;
        }

        return $this->toTicketData($resp->json(), $this->ticketActors($id));
    }

    public function create(array $attributes): TicketData
    {
        $input = [
            'name' => $attributes['title'] ?? 'Sem título',
            'content' => $attributes['description'] ?? '',
            'type' => ($attributes['type'] ?? 'incident') === 'request' ? 2 : 1,
            'priority' => $this->priorityToGlpi($attributes['priority'] ?? 'medium'),
        ];
        // Define o solicitante como ator do chamado (não é campo simples no GLPI).
        if (! empty($attributes['requester_glpi_id'])) {
            $input['_users_id_requester'] = (int) $attributes['requester_glpi_id'];
        }
        // Técnico responsável definido já na abertura (ator de atribuição).
        if (! empty($attributes['technician_glpi_id'])) {
            $input['_users_id_assign'] = (int) $attributes['technician_glpi_id'];
        }
        // Entidade do chamado = entidade do cliente/solicitante (coluna "Cliente").
        if (! empty($attributes['entity_id'])) {
            $input['entities_id'] = (int) $attributes['entity_id'];
        }
        // Prazo de atendimento (SLA) — data-limite gravada direto no chamado.
        if (! empty($attributes['due_date'])) {
            $input['time_to_resolve'] = CarbonImmutable::parse($attributes['due_date'], config('app.timezone', 'America/Sao_Paulo'))
                ->setTimezone(config('glpi.timezone', 'UTC'))
                ->format('Y-m-d H:i:s');
        }
        // Categoria do chamado (ITILCategory no GLPI).
        if (! empty($attributes['category_id']) || ! empty($attributes['itilcategories_id'])) {
            $input['itilcategories_id'] = (int) ($attributes['category_id'] ?? $attributes['itilcategories_id']);
        }
        // O portal já enviou a confirmação de abertura: evita o "Novo chamado" duplicado do GLPI.
        if (! empty($attributes['disable_glpi_notification'])) {
            $input['_disablenotif'] = true;
        }

        $resp = $this->client()->post('/Ticket', ['input' => $input]);
        $resp->throw();
        $this->invalidate();

        $id = $resp->json('id') ?? $resp->json('0.id');

        return $this->find($id) ?? throw new RuntimeException('Chamado criado no GLPI mas não encontrado: '.$id);
    }

    public function update(int|string $id, array $attributes): TicketData
    {
        $input = ['id' => (int) $id];
        if (isset($attributes['title'])) {
            $input['name'] = $attributes['title'];
        }
        if (isset($attributes['description'])) {
            $input['content'] = $attributes['description'];
        }
        if (isset($attributes['status'])) {
            $input['status'] = $this->statusToGlpi($attributes['status']);
        }
        if (isset($attributes['priority'])) {
            $input['priority'] = $this->priorityToGlpi($attributes['priority']);
        }
        // Atribui o técnico como ator (type 2) quando informado.
        if (! empty($attributes['technician_glpi_id'])) {
            $input['_users_id_assign'] = (int) $attributes['technician_glpi_id'];
        }
        if (! empty($attributes['due_date'])) {
            $input['time_to_resolve'] = CarbonImmutable::parse($attributes['due_date'], config('app.timezone', 'America/Sao_Paulo'))
                ->setTimezone(config('glpi.timezone', 'UTC'))
                ->format('Y-m-d H:i:s');
        }
        if (! empty($attributes['closed_at'])) {
            $input['solvedate'] = CarbonImmutable::parse($attributes['closed_at'], config('app.timezone', 'America/Sao_Paulo'))
                ->setTimezone(config('glpi.timezone', 'UTC'))
                ->format('Y-m-d H:i:s');
        }
        if (! empty($attributes['opened_at'])) {
            $input['date'] = CarbonImmutable::parse($attributes['opened_at'], config('app.timezone', 'America/Sao_Paulo'))
                ->setTimezone(config('glpi.timezone', 'UTC'))
                ->format('Y-m-d H:i:s');
        }
        if (! empty($attributes['category_id']) || ! empty($attributes['itilcategories_id'])) {
            $input['itilcategories_id'] = (int) ($attributes['category_id'] ?? $attributes['itilcategories_id']);
        }

        $this->client()->put("/Ticket/{$id}", ['input' => $input])->throw();
        $this->invalidate();

        return $this->find($id) ?? throw new RuntimeException("Chamado {$id} não encontrado após update.");
    }

    public function changeRequester(int|string $id, int $userId, ?int $entityId, string $name): void
    {
        // 1) Move o chamado para a entidade do cliente (é o que a coluna "Cliente" mostra).
        if ($entityId) {
            $this->client()->put("/Ticket/{$id}", ['input' => ['id' => (int) $id, 'entities_id' => $entityId]])->throw();
        }

        // 2) Remove o(s) solicitante(s) atual(is) (ator type 1) e define o novo.
        $resp = $this->client()->get("/Ticket/{$id}/Ticket_User");
        if ($resp->successful() && is_array($resp->json())) {
            foreach ($resp->json() as $link) {
                if ((int) ($link['type'] ?? 0) === 1 && ! empty($link['id'])) {
                    $this->client()->delete('/Ticket_User/'.(int) $link['id']);
                }
            }
        }
        $this->client()->post('/Ticket_User', [
            'input' => ['tickets_id' => (int) $id, 'users_id' => $userId, 'type' => 1],
        ])->throw();
        $this->invalidate();
    }

    public function setRequesterNotificationEmail(int|string $id, string $email): void
    {
        // Ator solicitante (type 1): liga a notificação e grava o e-mail alternativo.
        // Sem solicitante vinculado, cria um solicitante "só e-mail" (users_id 0).
        $resp = $this->client()->get("/Ticket/{$id}/Ticket_User");
        $links = $resp->successful() && is_array($resp->json()) ? $resp->json() : [];
        $requesters = array_filter($links, fn ($l) => (int) ($l['type'] ?? 0) === 1 && ! empty($l['id']));

        if ($requesters === []) {
            $this->client()->post('/Ticket_User', ['input' => [
                'tickets_id' => (int) $id, 'users_id' => 0, 'type' => 1,
                'use_notification' => 1, 'alternative_email' => $email,
            ]])->throw();
            $this->invalidate();

            return;
        }

        foreach ($requesters as $link) {
            $this->client()->put('/Ticket_User/'.(int) $link['id'], ['input' => [
                'id' => (int) $link['id'], 'use_notification' => 1, 'alternative_email' => $email,
            ]])->throw();
        }
        $this->invalidate();
    }

    public function delete(int|string $id): void
    {
        // Sem force_purge => vai para a lixeira do GLPI (reversível).
        $this->client()->delete("/Ticket/{$id}")->throw();
        $this->invalidate();
    }

    /** Escrita no GLPI: descarta leituras em cache de chamados e da agenda. */
    private function invalidate(): void
    {
        $this->allTicketsMemo = null;
        GlpiCache::flush('tickets', 'planning');
    }

    public function timeline(int|string $id): Collection
    {
        return GlpiCache::remember('tickets', GlpiCache::scope().':timeline:'.(int) $id, 30,
            fn () => $this->loadTimeline($id));
    }

    private function loadTimeline(int|string $id): Collection
    {
        $resp = $this->client()->get("/Ticket/{$id}/ITILFollowup", ['expand_dropdowns' => 'true']);

        if (! $resp->successful() || ! is_array($resp->json())) {
            return collect();
        }

        $userMap = $this->userMap();

        return collect($resp->json())
            ->map(function (array $f) use ($userMap) {
                $rawUser = $f['users_id'] ?? null;
                $authorName = is_numeric($rawUser)
                    ? ($userMap[(int) $rawUser] ?? "Usuário #{$rawUser}")
                    : ($this->dropdownName($rawUser) ?? 'GLPI');

                $role = match (strtolower($authorName)) {
                    'glpi' => 'Sistema',
                    default => 'Equipe',
                };

                return new TicketComment(
                    author: $authorName,
                    authorRole: $role,
                    content: trim(strip_tags((string) ($f['content'] ?? ''))),
                    createdAt: $this->date($f['date'] ?? null),
                );
            })
            ->sortBy(fn (TicketComment $c) => $c->createdAt->getTimestamp())
            ->values();
    }

    public function addFollowup(int|string $id, string $content): void
    {
        $input = [
            'itemtype' => 'Ticket',
            'items_id' => (int) $id,
            'content' => $content,
        ];

        // Se há um usuário logado com glpi_id, vincula o comentário diretamente a ele no GLPI
        if ($uid = auth()->user()?->glpi_id) {
            $input['users_id'] = (int) $uid;
        }

        $this->client()->post('/ITILFollowup', ['input' => $input])->throw();
        $this->invalidate();
    }

    public function attachments(int|string $ticketId): Collection
    {
        return GlpiCache::remember('tickets', GlpiCache::scope().':attachments:'.(int) $ticketId, 120,
            fn () => $this->loadAttachments($ticketId));
    }

    private function loadAttachments(int|string $ticketId): Collection
    {
        $links = $this->client()->get("/Ticket/{$ticketId}/Document_Item");
        if (! $links->successful() || ! is_array($links->json())) {
            return collect();
        }

        return collect($links->json())
            ->pluck('documents_id')->filter()->unique()->values()
            ->map(function ($docId) {
                $d = $this->client()->get('/Document/'.(int) $docId);
                if (! $d->successful()) {
                    return null;
                }
                $j = $d->json();
                $mime = (string) ($j['mime'] ?? '');

                return [
                    'id' => (int) $docId,
                    'name' => (string) ($j['name'] ?? 'anexo'),
                    'filename' => (string) ($j['filename'] ?? 'arquivo'),
                    'mime' => $mime,
                    'isImage' => str_starts_with($mime, 'image/'),
                ];
            })
            ->filter()
            ->values();
    }

    public function addAttachment(int|string $ticketId, string $path, string $originalName): void
    {
        // O GLPI exige que o _filename do manifest case EXATAMENTE com o nome do
        // arquivo enviado — espaços/acentos quebram esse casamento ("Arquivo X
        // não encontrado"). Então sanitizamos o nome antes de enviar.
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        $base = pathinfo($originalName, PATHINFO_FILENAME);
        $base = \Illuminate\Support\Str::slug($base) ?: 'anexo';
        $safe = $base.($ext !== '' ? ".{$ext}" : '');

        // Upload multipart do GLPI: parte "uploadManifest" (JSON) + "filename[0]".
        // O itemtype/items_id no manifest já vincula o Documento ao chamado.
        $manifest = json_encode(['input' => [
            'name' => $safe,
            '_filename' => [$safe],
            'itemtype' => 'Ticket',
            'items_id' => (int) $ticketId,
        ]]);

        Http::baseUrl($this->apiUrl)
            ->withHeaders(array_filter([
                'Session-Token' => $this->session(),
                'App-Token' => $this->appToken ?: null,
            ]))
            ->attach('filename[0]', file_get_contents($path), $safe)
            ->post('/Document', ['uploadManifest' => $manifest])
            ->throw();
        $this->invalidate();
    }

    public function downloadAttachment(int $documentId): array
    {
        $meta = $this->client()->get("/Document/{$documentId}");
        $j = $meta->successful() ? (array) $meta->json() : [];

        // Com Accept: octet-stream o GLPI devolve o ARQUIVO em vez do JSON.
        $resp = Http::baseUrl($this->apiUrl)
            ->withHeaders(array_filter([
                'Session-Token' => $this->session(),
                'App-Token' => $this->appToken ?: null,
                'Accept' => 'application/octet-stream',
            ]))
            ->get("/Document/{$documentId}", ['alt' => 'media']);
        $resp->throw();

        return [
            'content' => $resp->body(),
            'mime' => (string) ($j['mime'] ?? ($resp->header('Content-Type') ?: 'application/octet-stream')),
            'filename' => (string) ($j['filename'] ?? 'anexo'),
        ];
    }

    public function categories(): Collection
    {
        return cache()->remember('glpi_itil_categories', 300, function () {
            try {
                $resp = $this->client()->get('/ITILCategory', ['range' => '0-999']);
                if (! $resp->successful() || ! is_array($resp->json())) {
                    return collect();
                }

                return collect($resp->json())
                    ->map(fn (array $c) => [
                        'id' => (int) ($c['id'] ?? 0),
                        'name' => $this->dropdownName($c['name'] ?? ''),
                        'completename' => $this->dropdownName($c['completename'] ?? ($c['name'] ?? '')),
                    ])
                    ->filter(fn (array $c) => $c['id'] > 0 && ! empty($c['completename']))
                    ->sortBy('completename', SORT_NATURAL | SORT_FLAG_CASE)
                    ->values();
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning('Erro ao buscar categorias do GLPI: '.$e->getMessage());

                return collect();
            }
        });
    }

    // ----------------------------------------------------------------
    // Infra HTTP / sessão
    // ----------------------------------------------------------------

    private function client(): PendingRequest
    {
        $userToken = session('glpi_token');
        if (is_string($userToken) && $userToken !== '') {
            return GlpiCache::client($this->apiUrl, $this->appToken, $userToken);
        }

        return GlpiCache::client($this->apiUrl, $this->appToken, $this->session(),
            fn () => $this->session(fresh: true));
    }

    private function session(bool $fresh = false): string
    {
        // Usuário logado via GLPI: usa o token DELE (isolamento nativo por entidade).
        $userToken = session('glpi_token');
        if (is_string($userToken) && $userToken !== '') {
            return $userToken;
        }

        if ($this->sessionToken !== null && ! $fresh) {
            return $this->sessionToken;
        }

        // Conta de serviço: token reaproveitado entre requisições (cache).
        return $this->sessionToken = GlpiCache::serviceToken(
            $this->apiUrl, $this->user, $this->password, $this->appToken, fresh: $fresh,
        );
    }

    // ----------------------------------------------------------------
    // Mapeamento GLPI -> DTO neutro
    // ----------------------------------------------------------------

    private function toTicketData(array $t, ?array $actors = null): TicketData
    {
        return new TicketData(
            id: (int) ($t['id'] ?? 0),
            title: (string) ($t['name'] ?? '(sem título)'),
            description: trim(strip_tags((string) ($t['content'] ?? ''))),
            status: $this->mapStatus((int) ($t['status'] ?? 1)),
            priority: $this->mapPriority((int) ($t['priority'] ?? 3)),
            type: ((int) ($t['type'] ?? 1)) === 2 ? TicketType::Request : TicketType::Incident,
            // Solicitante/técnico vêm dos atores (Ticket_User). Ausência = sem técnico (null).
            requesterName: ($actors['requester'] ?? null)
                ?? $this->dropdownName($t['users_id_recipient'] ?? null) ?? '—',
            entity: $this->entityName($t['entities_id'] ?? null),
            createdAt: $this->date($t['date'] ?? null),
            technicianName: $actors['technician'] ?? null,
            category: $this->dropdownName($t['itilcategories_id'] ?? null),
            dueDate: ! empty($t['time_to_resolve']) ? $this->date($t['time_to_resolve']) : null,
            updatedAt: ! empty($t['date_mod']) ? $this->date($t['date_mod']) : null,
            requesterGlpiId: $actors['requester_id'] ?? null,
            technicianGlpiId: $actors['technician_id'] ?? null,
            solvedAt: $this->validDate($t['solvedate'] ?? null) ? $this->date($t['solvedate'])
                : ($this->validDate($t['closedate'] ?? null) ? $this->date($t['closedate']) : null),
        );
    }

    private function validDate(mixed $d): bool
    {
        return is_string($d) && $d !== '' && ! str_starts_with($d, '0000-00-00') && strtolower($d) !== 'null';
    }

    /**
     * Resolve os atores (solicitante e técnico) de todos os chamados em lote.
     * Retorna mapa: ticket_id => ['requester' => name, 'technician' => name, 'requester_id' => id]
     */
    private function allTicketActors(): array
    {
        $links = GlpiCache::fetchAll($this->client(), '/Ticket_User');
        if ($links === []) {
            return [];
        }

        $userMap = $this->userMap();
        $actorsByTicket = [];

        foreach ($links as $link) {
            $ticketId = (int) ($link['tickets_id'] ?? 0);
            $uid = (int) ($link['users_id'] ?? 0);
            $type = (int) ($link['type'] ?? 0);

            if ($ticketId <= 0) {
                continue;
            }

            if ($type === 1 && $uid > 0) {
                $actorsByTicket[$ticketId]['requester_id'] = $uid;
            }
            if ($type === 2 && $uid > 0) {
                $actorsByTicket[$ticketId]['technician_id'] = $uid;
            }

            $name = null;
            if (is_numeric($link['users_id'] ?? null)) {
                $name = $userMap[(int) $link['users_id']] ?? null;
            } elseif (! empty($link['users_id'])) {
                $name = $this->dropdownName($link['users_id']);
            }

            if ($name === null) {
                continue;
            }

            if ($type === 1) {
                $actorsByTicket[$ticketId]['requester'] = $name;
            } elseif ($type === 2) {
                $actorsByTicket[$ticketId]['technician'] = $name;
            }
        }

        return $actorsByTicket;
    }

    /**
     * Resolve os atores de um chamado para nomes de exibição.
     * type 1 = solicitante, 2 = técnico atribuído (3 = observador, ignorado).
     */
    private function ticketActors(int $id): array
    {
        $resp = $this->client()->get("/Ticket/{$id}/Ticket_User");
        if (! $resp->successful() || ! is_array($resp->json())) {
            return [];
        }

        $actors = [];
        foreach ($resp->json() as $link) {
            $uid = (int) ($link['users_id'] ?? 0);
            $type = (int) ($link['type'] ?? 0);

            // O ID do solicitante vem direto do vínculo — capturamos ANTES de
            // resolver o nome, pois o cliente (Self-Service) pode não ter
            // direito de listar /User (userMap vazio). O controle de acesso
            // depende deste ID, então ele não pode ficar de fora.
            if ($type === 1 && $uid > 0) {
                $actors['requester_id'] = $uid;
            }
            if ($type === 2 && $uid > 0) {
                $actors['technician_id'] = $uid;
            }

            $name = $this->userMap()[$uid] ?? null;
            if ($name === null) {
                continue;
            }
            if ($type === 1) {
                $actors['requester'] = $name;
            } elseif ($type === 2) {
                $actors['technician'] = $name;
            }
        }

        return $actors;
    }

    /** id -> nome de exibição (realname, senão login) dos usuários do GLPI. */
    private function userMap(): array
    {
        if ($this->userMap !== null) {
            return $this->userMap;
        }

        // Lista de usuários muda pouco: cache de 10 min por escopo (invalidado
        // pelas escritas do diretório).
        return $this->userMap = GlpiCache::remember('directory', GlpiCache::scope().':usermap', 600, function () {
            $map = [];
            foreach (GlpiCache::fetchAll($this->client(), '/User') as $u) {
                $name = trim((string) ($u['realname'] ?? '')) ?: (string) ($u['name'] ?? '');
                if ($name !== '') {
                    $map[(int) ($u['id'] ?? 0)] = $name;
                }
            }

            return $map;
        }) ?? [];
    }

    /** Com expand_dropdowns, FKs viram nomes; 0/"" significam "nenhum". */
    private function dropdownName(mixed $value): ?string
    {
        if ($value === null || $value === 0 || $value === '0' || $value === '') {
            return null;
        }

        // O GLPI devolve nomes com entidades HTML (ex.: "&#62;" = ">"); decodifica.
        return html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Nome do cliente a partir do caminho da entidade. O GLPI devolve o caminho
     * completo (ex.: "Entidade raiz > CLIENTES > Drogacei > FL 02"); exibimos só
     * o trecho a partir do cliente (depois de "CLIENTES"). Sem "CLIENTES" no
     * caminho, mostra o último nível.
     */
    private function entityName(mixed $value): string
    {
        $name = $this->dropdownName($value);
        if ($name === null) {
            return '—';
        }

        $parts = array_map('trim', explode('>', $name));
        $idx = array_search('CLIENTES', $parts, true);
        if ($idx !== false && isset($parts[$idx + 1])) {
            return implode(' › ', array_slice($parts, $idx + 1));
        }

        return end($parts) ?: $name;
    }

    private function mapStatus(int $s): TicketStatus
    {
        return match ($s) {
            1 => TicketStatus::New,
            2 => TicketStatus::Assigned,
            3 => TicketStatus::InProgress,
            4 => TicketStatus::Pending,
            5 => TicketStatus::Solved,
            6 => TicketStatus::Closed,
            default => TicketStatus::New,
        };
    }

    private function statusToGlpi(string $value): int
    {
        return match (TicketStatus::tryFrom($value)) {
            TicketStatus::New => 1,
            TicketStatus::Assigned => 2,
            TicketStatus::InProgress => 3,
            TicketStatus::Pending => 4,
            TicketStatus::Solved => 5,
            TicketStatus::Closed => 6,
            default => 1,
        };
    }

    private function mapPriority(int $p): TicketPriority
    {
        return match (true) {
            $p <= 2 => TicketPriority::Low,
            $p === 3 => TicketPriority::Medium,
            $p === 4 => TicketPriority::High,
            default => TicketPriority::Urgent,
        };
    }

    private function priorityToGlpi(string $value): int
    {
        return match (TicketPriority::tryFrom($value)) {
            TicketPriority::Low => 2,
            TicketPriority::Medium => 3,
            TicketPriority::High => 4,
            TicketPriority::Urgent => 5,
            default => 3,
        };
    }

    private function date(?string $d): CarbonImmutable
    {
        if (empty($d) || $d === 'NULL') {
            return CarbonImmutable::now();
        }

        try {
            $glpiTz = config('glpi.timezone', 'UTC');
            $appTz = config('app.timezone', 'America/Sao_Paulo');

            return CarbonImmutable::parse($d, $glpiTz)->setTimezone($appTz);
        } catch (\Throwable) {
            return CarbonImmutable::now();
        }
    }
}
