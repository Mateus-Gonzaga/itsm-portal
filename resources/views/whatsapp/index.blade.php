@extends('layouts.app')
@section('title', 'WhatsApp')
@section('content')
@php
    $filtros = [
        'todas' => ['Abertas', 'bi-inbox', $contagem->except('encerrada')->sum()],
        'aguardando' => ['Aguardando', 'bi-hourglass-split', $contagem['aguardando'] ?? 0],
        'minhas' => ['Minhas', 'bi-person-check', $minhas],
        'equipe' => ['Equipe', 'bi-headset', $contagem['equipe'] ?? 0],
        'encerrada' => ['Encerradas', 'bi-check2-circle', $contagem['encerrada'] ?? 0],
    ];
    $link = fn (array $extra = []) => route('whatsapp.index', array_filter(array_merge(['f' => $filtro !== 'todas' ? $filtro : null, 'q' => $q ?: null], $extra), fn ($v) => $v !== null && $v !== ''));
@endphp

@include('whatsapp.partials.topo', ['aba' => 'conversas'])
@include('settings.partials.grupos-novos')

<div class="wa {{ $atual ? 'wa-has-chat' : '' }}">
    {{-- ===================== Lista de conversas ===================== --}}
    <aside class="wa-list card">
        <form method="GET" class="wa-search">
            @if ($filtro !== 'todas')<input type="hidden" name="f" value="{{ $filtro }}">@endif
            <i class="bi bi-search"></i>
            <input type="search" name="q" value="{{ $q }}" placeholder="Nome, loja ou número" aria-label="Buscar conversa">
        </form>
        <nav class="wa-filters" aria-label="Filtrar conversas">
            @foreach ($filtros as $k => [$label, $icon, $n])
                <a href="{{ route('whatsapp.index', array_filter(['f' => $k !== 'todas' ? $k : null, 'q' => $q ?: null])) }}"
                   class="wa-filter {{ $filtro === $k ? 'active' : '' }}">
                    <i class="bi {{ $icon }}"></i>{{ $label }}@if ($n)<span>{{ $n }}</span>@endif
                </a>
            @endforeach
        </nav>
        <div class="wa-items">
            @forelse ($lista as $c)
                @php $st = $c->statusInfo(); $ult = $c->lastMessage; @endphp
                <a href="{{ $link(['c' => $c->id]) }}" class="wa-item {{ $atual?->id === $c->id ? 'active' : '' }}">
                    @include('whatsapp.partials.avatar', ['c' => $c])
                    <span class="wa-item-main">
                        <span class="wa-item-top">
                            <span class="wa-name">{{ $c->displayName() }}</span>
                            <span class="wa-time">{{ $c->last_message_at?->isToday() ? $c->last_message_at->format('H:i') : $c->last_message_at?->format('d/m') }}</span>
                        </span>
                        <span class="wa-item-sub">{{ $c->shortEntity() ?? $c->formattedPhone() }}</span>
                        <span class="wa-item-bottom">
                            <span class="wa-preview">
                                @if ($ult && $ult->author !== 'cliente')<i class="bi {{ $ult->author === 'assistente' ? 'bi-robot' : ($ult->author === 'equipe' ? 'bi-reply' : 'bi-sticky') }} me-1"></i>@endif{{ \Illuminate\Support\Str::limit((string) $ult?->body, 60) }}
                            </span>
                            @if ($c->unread)<span class="wa-unread">{{ $c->unread }}</span>@endif
                        </span>
                        <span class="badge rounded-pill text-bg-{{ $st['color'] }} wa-st"><i class="bi {{ $st['icon'] }} me-1"></i>{{ $st['label'] }}@if ($c->status === 'equipe' && $c->assignee) · {{ $c->assignee->name }}@endif</span>
                    </span>
                </a>
            @empty
                <x-empty-state icon="bi-chat-dots" title="Nenhuma conversa aqui"
                    :text="$q !== '' ? 'Nada encontrado para “'.$q.'”.' : 'As conversas do WhatsApp da FL aparecem aqui assim que o número for conectado.'" />
            @endforelse
        </div>
    </aside>

    {{-- ===================== Conversa ===================== --}}
    <section class="wa-chat card">
        @if (! $atual)
            <x-empty-state icon="bi-whatsapp" title="Escolha uma conversa"
                text="Selecione um contato à esquerda para ver a conversa, responder, deixar uma nota interna ou abrir um chamado." />
        @else
            @php $st = $atual->statusInfo(); @endphp
            <header class="wa-chat-head">
                <a href="{{ $link() }}" class="btn btn-sm btn-outline-secondary d-lg-none" aria-label="Voltar para a lista"><i class="bi bi-arrow-left"></i></a>
                @include('whatsapp.partials.avatar', ['c' => $atual])
                <div class="min-w-0 flex-grow-1">
                    <div class="fw-semibold text-truncate">{{ $atual->displayName() }}</div>
                    <div class="small text-secondary text-truncate">{{ $atual->formattedPhone() }}@if ($atual->shortEntity()) · {{ $atual->shortEntity() }}@endif</div>
                </div>
                <div class="d-flex gap-1">
                    @if (in_array($atual->status, ['assistente', 'aguardando'], true) || ($atual->status === 'equipe' && $atual->assigned_user_id !== auth()->id()))
                        <form method="POST" action="{{ route('whatsapp.assumir', $atual) }}">@csrf
                            <button class="btn btn-sm btn-primary"><i class="bi bi-headset me-1"></i>Assumir</button>
                        </form>
                    @endif
                    @if ($atual->status === 'equipe')
                        <form method="POST" action="{{ route('whatsapp.devolver', $atual) }}">@csrf
                            <button class="btn btn-sm btn-outline-secondary" title="Volta para a fila (Aguardando equipe)"><i class="bi bi-arrow-return-left me-1"></i>Devolver</button>
                        </form>
                    @endif
                    @if ($atual->status !== 'encerrada')
                        <form method="POST" action="{{ route('whatsapp.encerrar', $atual) }}">@csrf
                            <button class="btn btn-sm btn-outline-secondary" title="Encerrar conversa"><i class="bi bi-check2-circle"></i><span class="d-none d-xl-inline ms-1">Encerrar</span></button>
                        </form>
                    @else
                        <form method="POST" action="{{ route('whatsapp.reabrir', $atual) }}">@csrf
                            <button class="btn btn-sm btn-outline-secondary"><i class="bi bi-arrow-counterclockwise me-1"></i>Reabrir</button>
                        </form>
                    @endif
                </div>
            </header>

            @if ($atual->status === 'aguardando' && $atual->handoff_reason)
                <div class="wa-handoff"><i class="bi bi-exclamation-triangle-fill me-1"></i><strong>O assistente pediu ajuda:</strong> {{ $atual->handoff_reason }}</div>
            @endif

            <div class="wa-sug-slot">
            @php $tri = $atual->triagem; @endphp
            @if (is_array($tri) && ! empty($tri['sugerir']) && $atual->status !== 'encerrada')
                <div class="wa-sugestao">
                    <div class="d-flex align-items-start gap-2">
                        <i class="bi bi-stars fs-5 text-primary"></i>
                        <div class="flex-grow-1 min-w-0">
                            <div class="small text-secondary">Assistente sugere abrir chamado · {{ $tri['confianca'] }}% de certeza</div>
                            <div class="fw-semibold text-truncate">{{ $tri['titulo'] }}</div>
                            <div class="small text-secondary">{{ \Illuminate\Support\Str::limit($tri['motivo'] ?? '', 140) }}</div>
                        </div>
                        <div class="d-flex gap-1 flex-shrink-0">
                            <a href="{{ route('whatsapp.chamado', ['conversa' => $atual, 'sugestao' => 1]) }}" class="btn btn-sm btn-primary"><i class="bi bi-plus-circle me-1"></i>Abrir chamado</a>
                            <form method="POST" action="{{ route('whatsapp.sugestao.descartar', $atual) }}">@csrf
                                <button class="btn btn-sm btn-outline-secondary" title="Dispensar sugestão"><i class="bi bi-x-lg"></i></button>
                            </form>
                        </div>
                    </div>
                </div>
            @endif
            </div>

            <div class="wa-messages" id="waMessages">
                @php $dia = null; @endphp
                @foreach ($atual->messages as $m)
                    @php $d = $m->created_at->isToday() ? 'Hoje' : ($m->created_at->isYesterday() ? 'Ontem' : $m->created_at->format('d/m/Y')); @endphp
                    @if ($d !== $dia)<div class="wa-day"><span>{{ $d }}</span></div>@php $dia = $d; @endphp @endif

                    @if ($m->author === 'sistema')
                        <div class="wa-system">{{ $m->body }} · {{ $m->created_at->format('H:i') }}</div>
                    @elseif ($m->author === 'nota')
                        <div class="wa-note">
                            <div class="wa-note-head"><i class="bi bi-lock-fill me-1"></i>Nota interna · {{ $m->user?->name }} · {{ $m->created_at->format('H:i') }}</div>
                            <div class="wa-text">{{ $m->body }}</div>
                        </div>
                    @else
                        <div class="wa-msg {{ $m->direction === 'in' ? 'in' : 'out' }} {{ $m->author }}">
                            @if ($m->direction === 'in' && ! empty($m->meta['nome'] ?? $m->meta['fone'] ?? null))
                                <div class="wa-msg-author text-secondary"><i class="bi bi-person me-1"></i>{{ $m->meta['nome'] ?? '+'.$m->meta['fone'] }}</div>
                            @endif
                            @if ($m->direction !== 'in')
                                <div class="wa-msg-author">
                                    @if ($m->author === 'assistente')
                                        <i class="bi bi-robot me-1"></i>Assistente
                                    @else
                                        <i class="bi bi-person-badge me-1"></i>{{ $m->user?->name ?? ($m->meta['nome'] ?? 'Equipe') }}
                                    @endif
                                </div>
                            @endif
                            @if ($m->media_type)<div class="wa-media"><i class="bi {{ $m->media_type === 'image' ? 'bi-image' : ($m->media_type === 'audio' ? 'bi-mic' : 'bi-paperclip') }} me-1"></i>{{ ['image' => 'Imagem', 'audio' => 'Áudio', 'document' => 'Documento'][$m->media_type] ?? 'Anexo' }}</div>@endif
                            <div class="wa-text">{{ $m->body }}</div>
                            @if (! empty($m->meta['ticket']))
                                <a href="{{ route('tickets.show', $m->meta['ticket']) }}" class="wa-ticket-link"><i class="bi bi-ticket-detailed me-1"></i>Chamado #{{ $m->meta['ticket'] }}</a>
                            @endif
                            <div class="wa-meta">
                                {{ $m->created_at->format('H:i') }}
                                @if ($m->direction === 'out')
                                    @if ($m->delivery === 'local')<i class="bi bi-clock" title="Não enviada: WhatsApp não conectado"></i>
                                    @elseif ($m->delivery === 'falhou')
                                        <i class="bi bi-exclamation-circle text-danger" title="Falhou ao enviar"></i>
                                        <form method="POST" action="{{ route('whatsapp.reenviar', $m) }}" class="d-inline">@csrf<button class="btn btn-link btn-sm p-0 text-danger" style="font-size:.7rem">reenviar</button></form>
                                    @elseif ($m->delivery === 'lida')<i class="bi bi-check2-all text-info" title="Lida"></i>
                                    @elseif ($m->delivery === 'entregue')<i class="bi bi-check2-all" title="Entregue"></i>
                                    @else<i class="bi bi-check2" title="Enviada"></i>@endif
                                @endif
                            </div>
                        </div>
                    @endif
                @endforeach
            </div>

            {{-- Resposta / nota interna --}}
            <div class="wa-composer">
                <div class="wa-tabs" role="tablist">
                    <button type="button" class="wa-tab active" data-wa-tab="resp" role="tab" aria-selected="true"><i class="bi bi-reply me-1"></i>Responder</button>
                    <button type="button" class="wa-tab" data-wa-tab="nota" role="tab" aria-selected="false"><i class="bi bi-lock me-1"></i>Nota interna</button>
                </div>
                <form method="POST" action="{{ route('whatsapp.enviar', $atual) }}" class="wa-form" data-wa-pane="resp">
                    @csrf
                    @php $primeiro = \Illuminate\Support\Str::of($atual->contact_name ?: $atual->glpi_user_name ?: '')->trim()->explode(' ')->first(); @endphp
                    <textarea name="body" rows="2" required maxlength="4000" aria-label="Resposta ao cliente"
                              placeholder="Escreva para o cliente…"></textarea>
                    <div class="wa-form-bar">
                        <div class="dropup">
                            <button type="button" class="wa-tool" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-lightning-charge me-1"></i>Respostas rápidas</button>
                            <ul class="dropdown-menu wa-rapidas">
                                @foreach (config('whatsapp.respostas_rapidas', []) as $rotulo => $txt)
                                    @php $txt = trim(str_replace(['{nome}', ', !', ' ,'], [$primeiro, '!', ','], $txt)); @endphp
                                    <li><button type="button" class="dropdown-item" data-wa-rapida="{{ $txt }}"><span class="fw-semibold">{{ $rotulo }}</span><span class="d-block small text-secondary text-truncate">{{ $txt }}</span></button></li>
                                @endforeach
                            </ul>
                        </div>
                        <span class="wa-hint d-none d-xl-inline">Ctrl+Enter envia</span>
                        <button class="btn btn-primary btn-sm wa-send"><i class="bi bi-send me-1"></i>Enviar</button>
                    </div>
                </form>
                <form method="POST" action="{{ route('whatsapp.nota', $atual) }}" class="wa-form wa-form-nota d-none" data-wa-pane="nota">
                    @csrf
                    <textarea name="body" rows="2" required maxlength="2000" aria-label="Nota interna" placeholder="Só a equipe vê. O cliente não recebe."></textarea>
                    <div class="wa-form-bar">
                        <span class="wa-hint"><i class="bi bi-eye-slash me-1"></i>Visível só para a equipe</span>
                        <button class="btn btn-warning btn-sm wa-send"><i class="bi bi-lock me-1"></i>Salvar nota</button>
                    </div>
                </form>
                @unless ($conectado)
                    <div class="wa-offline"><i class="bi bi-info-circle me-1"></i>WhatsApp ainda não conectado: a resposta fica gravada aqui e sai quando o número for ligado.</div>
                @endunless
            </div>
        @endif
    </section>

    {{-- ===================== Contato ===================== --}}
    @if ($atual)
        <aside class="wa-contact card">
            <div class="wa-contact-head">
                @include('whatsapp.partials.avatar', ['c' => $atual, 'lg' => true])
                <div class="fw-semibold mt-2">{{ $atual->displayName() }}</div>
                <div class="small text-secondary">{{ $atual->formattedPhone() }}</div>
                @if ($atual->contact_name && $atual->contact_name !== $atual->displayName())
                    <div class="small text-secondary">No WhatsApp: {{ $atual->contact_name }}</div>
                @endif
            </div>

            <div class="wa-sec">
                <div class="wa-sec-t">Cliente no GLPI</div>
                @if ($atual->glpi_user_id)
                    <div class="small"><i class="bi bi-person-check text-success me-1"></i>{{ $atual->glpi_user_name }}</div>
                    @if ($atual->glpi_entity)<div class="small text-secondary" title="{{ html_entity_decode($atual->glpi_entity, ENT_QUOTES | ENT_HTML5, 'UTF-8') }}"><i class="bi bi-building me-1"></i>{{ $atual->shortEntity() }}</div>@endif
                @else
                    <div class="small text-warning-emphasis mb-2"><i class="bi bi-question-circle me-1"></i>Número não reconhecido.</div>
                    @if ($clientes->isNotEmpty())
                        <form method="POST" action="{{ route('whatsapp.vincular', $atual) }}">
                            @csrf
                            <div class="input-group input-group-sm">
                                <select name="glpi_user_id" class="form-select" required aria-label="Vincular a um cliente">
                                    <option value="">Vincular a um cliente…</option>
                                    @foreach ($clientes as $cl)
                                        <option value="{{ $cl['id'] }}">{{ $cl['name'] }}@if ($cl['entity']) · {{ \Illuminate\Support\Arr::last(preg_split('/\s*[>›]\s*/u', html_entity_decode($cl['entity'], ENT_QUOTES | ENT_HTML5, 'UTF-8'))) }}@endif</option>
                                    @endforeach
                                </select>
                                <button class="btn btn-outline-secondary">Vincular</button>
                            </div>
                        </form>
                    @endif
                @endif
            </div>

            <div class="wa-sec">
                <div class="wa-sec-t">Atendimento</div>
                <dl class="wa-dl">
                    <dt>Situação</dt><dd>{{ $atual->statusInfo()['label'] }}</dd>
                    <dt>Responsável</dt><dd>{{ $atual->assignee?->name ?? '—' }}</dd>
                    <dt>Primeiro contato</dt><dd>{{ $atual->created_at->format('d/m/Y H:i') }}</dd>
                </dl>
                <a href="{{ route('whatsapp.chamado', $atual) }}" class="btn btn-sm btn-outline-primary w-100 mt-2"><i class="bi bi-plus-circle me-1"></i>Abrir chamado desta conversa</a>
                <form method="POST" action="{{ route('whatsapp.analisar', $atual) }}" class="mt-2">@csrf
                    <button class="btn btn-sm btn-outline-secondary w-100"><i class="bi bi-stars me-1"></i>Analisar com o assistente</button>
                </form>
                @if ($atual->triagem_em)
                    <div class="small text-secondary mt-1">Última análise: {{ $atual->triagem_em->format('d/m H:i') }}@if (! empty($atual->triagem['motivo'])) · {{ \Illuminate\Support\Str::limit($atual->triagem['motivo'], 90) }}@endif</div>
                @endif
            </div>

            <div class="wa-sec">
                <div class="wa-sec-t">Chamados recentes</div>
                @forelse ($chamados as $t)
                    <a href="{{ route('tickets.show', $t->id) }}" class="wa-tk">
                        <span class="text-truncate"><span class="text-secondary">#{{ $t->id }}</span> {{ $t->title }}</span>
                        <span class="badge bg-{{ $t->status->color() }}">{{ $t->status->label() }}</span>
                    </a>
                @empty
                    <div class="small text-secondary">{{ $atual->glpi_user_id ? 'Nenhum chamado deste cliente.' : 'Vincule o contato a um cliente para ver os chamados.' }}</div>
                @endforelse
            </div>
        </aside>
    @endif
</div>

<style>
    .wa { display:grid; grid-template-columns:340px minmax(0,1fr) 300px; gap:16px; height:calc(100vh - var(--topbar-h) - 195px); min-height:520px; }
    .wa > .card { display:flex; flex-direction:column; min-height:0; overflow:hidden; }
    .wa.wa-loading { cursor:progress; }
    @media (max-width:1399.98px) { .wa { grid-template-columns:320px minmax(0,1fr); } .wa-contact { display:none !important; } }
    @media (max-width:991.98px) {
        .wa { grid-template-columns:1fr; height:auto; }
        .wa-chat { height:calc(100vh - var(--topbar-h) - 140px); }
        .wa.wa-has-chat .wa-list { display:none; }
        .wa:not(.wa-has-chat) .wa-chat { display:none; }
    }

    /* Lista */
    .wa-search { display:flex; align-items:center; gap:8px; padding:12px 14px; border-bottom:1px solid var(--border-c); }
    .wa-search i { color:var(--muted-c); }
    .wa-search input { flex:1; border:0; outline:0; background:transparent; color:var(--text-c); font-size:.9rem; }
    .wa-filters { display:flex; gap:6px; padding:10px 12px; overflow-x:auto; border-bottom:1px solid var(--border-c); scrollbar-width:none; }
    .wa-filter { display:inline-flex; align-items:center; gap:5px; white-space:nowrap; font-size:.78rem; font-weight:600; color:var(--muted-c); padding:4px 10px; border-radius:999px; border:1px solid var(--border-c); text-decoration:none; }
    .wa-filter span { background:var(--surface-2); color:var(--text-c); border-radius:999px; padding:0 6px; font-size:.7rem; }
    .wa-filter:hover { color:var(--fl-green); border-color:rgba(6,138,79,.4); }
    .wa-filter.active { background:var(--fl-green); border-color:var(--fl-green); color:#fff; }
    .wa-filter.active span { background:rgba(255,255,255,.25); color:#fff; }
    .wa-items { overflow-y:auto; flex:1; }
    .wa-item { display:flex; gap:10px; padding:12px 14px; border-bottom:1px solid var(--border-c); text-decoration:none; color:var(--text-c); }
    .wa-item:hover { background:var(--surface-2); color:var(--text-c); }
    .wa-item.active { background:rgba(6,138,79,.09); box-shadow:inset 3px 0 0 var(--fl-green); }
    .wa-item-main { flex:1; min-width:0; display:flex; flex-direction:column; gap:2px; }
    .wa-item-top, .wa-item-bottom { display:flex; justify-content:space-between; gap:8px; align-items:center; }
    .wa-name { font-weight:600; font-size:.9rem; white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .wa-time { font-size:.72rem; color:var(--muted-c); flex:0 0 auto; }
    .wa-item-sub { font-size:.75rem; color:var(--muted-c); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .wa-preview { font-size:.82rem; color:var(--muted-c); white-space:nowrap; overflow:hidden; text-overflow:ellipsis; }
    .wa-unread { background:#22c55e; color:#fff; font-size:.7rem; font-weight:700; border-radius:999px; min-width:20px; height:20px; display:inline-flex; align-items:center; justify-content:center; padding:0 6px; flex:0 0 auto; }
    .wa-st { align-self:flex-start; margin-top:4px; font-size:.68rem; font-weight:600; }
    .wa-avatar { width:40px; height:40px; border-radius:50%; flex:0 0 auto; display:inline-flex; align-items:center; justify-content:center; background:#e2e8f0; color:#64748b; font-size:1.05rem; }
    .wa-avatar.known { background:rgba(6,138,79,.12); color:var(--fl-green); }
    .wa-avatar.lg { width:64px; height:64px; font-size:1.6rem; }
    .wa-avatar { position:relative; overflow:hidden; }
    .wa-avatar img { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
    .wa-avatar.has-photo i { visibility:hidden; }
    .wa-msg.pending { opacity:.75; }

    /* Conversa */
    .wa-rapidas { width:320px; max-height:360px; overflow:auto; }
    .wa-rapidas .dropdown-item { white-space:normal; }
    .wa-sugestao { margin:8px 14px 0; padding:10px 12px; border:1px solid rgba(37,99,235,.25); background:rgba(37,99,235,.06); border-radius:10px; }
    .wa-chat-head { display:flex; align-items:center; gap:10px; padding:10px 14px; border-bottom:1px solid var(--border-c); }
    .wa-handoff { background:#fffbeb; color:#92400e; border-bottom:1px solid #fde68a; font-size:.85rem; padding:8px 14px; }
    [data-bs-theme="dark"] .wa-handoff { background:rgba(245,158,11,.12); color:#fcd34d; border-color:rgba(245,158,11,.3); }
    .wa-messages { flex:1; overflow-y:auto; padding:16px 18px; display:flex; flex-direction:column; gap:6px;
        background:radial-gradient(circle at 1px 1px, rgba(6,138,79,.06) 1px, transparent 0) 0 0/18px 18px, var(--surface-2); }
    .wa-day { text-align:center; margin:8px 0; }
    .wa-day span { font-size:.72rem; font-weight:600; color:var(--muted-c); background:var(--surface); border:1px solid var(--border-c); border-radius:999px; padding:2px 10px; }
    .wa-system { align-self:center; font-size:.75rem; color:var(--muted-c); background:var(--surface); border-radius:8px; padding:3px 10px; }
    .wa-msg { max-width:72%; padding:8px 12px 6px; border-radius:14px; box-shadow:0 1px 1px rgba(0,0,0,.06); font-size:.9rem; }
    .wa-msg.in { align-self:flex-start; background:var(--surface); border-top-left-radius:4px; }
    .wa-msg.out { align-self:flex-end; background:#dcf5e3; border-top-right-radius:4px; }
    .wa-msg.out.assistente { background:#e8f1fd; }
    [data-bs-theme="dark"] .wa-msg.out { background:#14432a; }
    [data-bs-theme="dark"] .wa-msg.out.assistente { background:#1d3557; }
    .wa-msg-author { font-size:.72rem; font-weight:700; color:var(--fl-green); margin-bottom:2px; }
    .wa-msg.assistente .wa-msg-author { color:#2563eb; }
    .wa-text { white-space:pre-line; overflow-wrap:anywhere; }
    .wa-media { font-size:.78rem; color:var(--muted-c); margin-bottom:2px; }
    .wa-meta { font-size:.68rem; color:var(--muted-c); text-align:right; margin-top:2px; display:flex; gap:4px; justify-content:flex-end; align-items:center; }
    .wa-ticket-link { display:inline-flex; align-items:center; margin-top:6px; font-size:.78rem; font-weight:600; background:rgba(6,138,79,.1); color:var(--fl-green); border-radius:8px; padding:3px 8px; text-decoration:none; }
    .wa-note { align-self:center; width:min(80%, 560px); background:#fef9c3; border:1px dashed #eab308; border-radius:10px; padding:6px 12px; font-size:.85rem; }
    [data-bs-theme="dark"] .wa-note { background:rgba(234,179,8,.12); }
    .wa-note-head { font-size:.72rem; font-weight:700; color:#a16207; margin-bottom:2px; }

    /* Resposta */
    .wa-composer { border-top:1px solid var(--border-c); padding:8px 12px 10px; background:var(--surface); }
    .wa-tabs { display:flex; gap:4px; margin-bottom:6px; }
    .wa-tab { border:0; background:transparent; font-size:.78rem; font-weight:600; color:var(--muted-c); padding:3px 10px; border-radius:999px; }
    .wa-tab.active { background:var(--surface-2); color:var(--text-c); }
    .wa-form { border:1px solid var(--border-c); border-radius:12px; background:var(--surface); transition:border-color .15s, box-shadow .15s; }
    .wa-form:focus-within { border-color:var(--fl-green); box-shadow:0 0 0 3px rgba(6,138,79,.12); }
    .wa-form textarea { display:block; width:100%; border:0; outline:0; resize:none; background:transparent; color:inherit; padding:10px 12px 4px; font-size:.92rem; max-height:180px; }
    .wa-form-bar { display:flex; align-items:center; gap:8px; padding:4px 6px 6px 6px; }
    .wa-form-bar .wa-send { margin-left:auto; border-radius:8px; padding:4px 14px; }
    .wa-tool { border:0; background:transparent; color:var(--muted-c); font-size:.8rem; font-weight:600; padding:4px 8px; border-radius:8px; }
    .wa-tool:hover, .wa-tool[aria-expanded="true"] { background:var(--surface-2); color:var(--text-c); }
    .wa-hint { font-size:.75rem; color:var(--muted-c); }
    .wa-tool, .wa-hint, .wa-send { white-space:nowrap; }
    .wa-form-nota { background:#fefce8; border-color:#fde68a; }
    .wa-form-nota:focus-within { border-color:#f59e0b; box-shadow:0 0 0 3px rgba(245,158,11,.15); }
    [data-bs-theme="dark"] .wa-form-nota { background:rgba(245,158,11,.08); border-color:rgba(245,158,11,.35); }
    [data-bs-theme="dark"] .wa-note-input { background:rgba(234,179,8,.08); }
    .wa-offline { font-size:.72rem; color:var(--muted-c); margin-top:6px; }

    /* Contato */
    .wa-contact { overflow-y:auto; }
    .wa-contact-head { text-align:center; padding:18px 14px 14px; border-bottom:1px solid var(--border-c); }
    .wa-sec { padding:14px; border-bottom:1px solid var(--border-c); }
    .wa-sec-t { font-size:.7rem; font-weight:700; text-transform:uppercase; letter-spacing:.05em; color:var(--muted-c); margin-bottom:8px; }
    .wa-dl { display:grid; grid-template-columns:auto 1fr; gap:4px 10px; font-size:.82rem; margin:0; }
    .wa-dl dt { color:var(--muted-c); font-weight:500; }
    .wa-dl dd { margin:0; text-align:right; }
    .wa-tk { display:flex; justify-content:space-between; gap:8px; align-items:center; font-size:.82rem; padding:6px 0; border-bottom:1px dashed var(--border-c); text-decoration:none; color:var(--text-c); }
    .wa-tk:last-child { border-bottom:0; }
    .wa-tk:hover { color:var(--fl-green); }
</style>
<script>
(function () {
    // ===== Tela fluida: busca a página no fundo e troca só as partes que mudaram =====
    var PARTES = ['.wa-filters', '.wa-items', '.wa-chat-head', '.wa-sug-slot', '#waMessages', '.wa-contact'];
    var ocupado = false, marca = null;

    function rolarFim(forcar) {
        var box = document.getElementById('waMessages');
        if (!box) return;
        if (forcar || box.scrollHeight - box.scrollTop - box.clientHeight < 140) box.scrollTop = box.scrollHeight;
    }
    function mostrarToasts(doc) {
        var novo = doc.getElementById('flToasts'), atual = document.getElementById('flToasts');
        if (!novo || !atual) return;
        novo.querySelectorAll('.toast').forEach(function (t) {
            atual.appendChild(t);
            if (window.bootstrap) bootstrap.Toast.getOrCreateInstance(t).show();
        });
    }
    // Atualização "cirúrgica": compara nó a nó e só mexe no que mudou.
    // Imagens, campos de texto e foco ficam intactos (nada é recriado, então nada pisca).
    function chave(n) { return n.nodeType === 1 ? (n.id || n.getAttribute('data-key') || n.getAttribute('href') || '') : ''; }
    function morph(a, b) {
        if (a.nodeType !== b.nodeType || a.nodeName !== b.nodeName) { a.replaceWith(document.importNode(b, true)); return; }
        if (a.nodeType !== 1) { if (a.nodeValue !== b.nodeValue) a.nodeValue = b.nodeValue; return; }
        var tag = a.nodeName;
        for (var i = b.attributes.length - 1; i >= 0; i--) {
            var at = b.attributes[i];
            if (tag === 'INPUT' && at.name === 'value' && a === document.activeElement) continue;
            if (a.getAttribute(at.name) !== at.value) a.setAttribute(at.name, at.value);
        }
        for (var j = a.attributes.length - 1; j >= 0; j--) {
            var nm = a.attributes[j].name;
            if (!b.hasAttribute(nm) && nm !== 'aria-expanded' && nm !== 'style') a.removeAttribute(nm);
        }
        if (tag === 'TEXTAREA' || tag === 'SELECT' && a === document.activeElement) return; // não apaga o que está sendo digitado
        if (a.classList.contains('dropdown-menu') && a.classList.contains('show')) return; // menu aberto fica como está
        var ka = Array.prototype.slice.call(a.childNodes), kb = Array.prototype.slice.call(b.childNodes);
        for (var k = 0; k < kb.length; k++) {
            var novo = kb[k], velho = ka[k];
            if (!velho) { a.appendChild(document.importNode(novo, true)); continue; }
            if (chave(velho) !== chave(novo)) {
                // item da lista mudou de posição: procura o mesmo item mais adiante e o reaproveita
                var achou = null;
                for (var m = k + 1; m < ka.length; m++) { if (chave(ka[m]) && chave(ka[m]) === chave(novo)) { achou = ka[m]; break; } }
                if (achou) { a.insertBefore(achou, velho); ka.splice(ka.indexOf(achou), 1); ka.splice(k, 0, achou); velho = achou; }
            }
            morph(velho, novo);
        }
        for (var r = ka.length - 1; r >= kb.length; r--) { if (ka[r].parentNode === a) a.removeChild(ka[r]); }
    }
    function trocarPartes(doc) {
        var box = document.getElementById('waMessages');
        var noFim = box ? (box.scrollHeight - box.scrollTop - box.clientHeight < 140) : true;
        PARTES.forEach(function (sel) {
            var velho = document.querySelector(sel), novo = doc.querySelector(sel);
            if (velho && novo && velho.innerHTML !== novo.innerHTML) morph(velho, novo);
        });
        if (noFim) rolarFim(true);
    }
    function trocarTudo(doc) {
        var velho = document.querySelector('.wa'), novo = doc.querySelector('.wa');
        if (velho && novo) morph(velho, novo);
        document.title = doc.title;
        rolarFim(true);
    }
    function buscar(url, opcoes) {
        return fetch(url, Object.assign({ headers: { 'X-Requested-With': 'fetch' }, credentials: 'same-origin' }, opcoes || {}))
            .then(function (r) {
                if (r.redirected && new URL(r.url).pathname === '/login') { location.href = r.url; throw new Error('sessao'); }
                return r.text().then(function (html) { return { url: r.url, doc: new DOMParser().parseFromString(html, 'text/html') }; });
            });
    }
    function navegar(url, empilhar) {
        if (ocupado) return;
        ocupado = true;
        document.querySelector('.wa')?.classList.add('wa-loading');
        var antes = new URL(location.href).searchParams.get('c');
        buscar(url).then(function (res) {
            // Trocou de conversa: o rascunho não vai junto.
            if (new URL(res.url).searchParams.get('c') !== antes) document.querySelectorAll('.wa-form textarea').forEach(function (t) { t.value = ''; });
            trocarTudo(res.doc);
            mostrarToasts(res.doc);
            if (empilhar) history.pushState({ wa: 1 }, '', res.url);
        }).catch(function (e) { if (e.message !== 'sessao') location.href = url; })
          .finally(function () { ocupado = false; document.querySelector('.wa')?.classList.remove('wa-loading'); });
    }
    function bolhaOtimista(texto) {
        var box = document.getElementById('waMessages');
        if (!box) return;
        var d = document.createElement('div');
        d.className = 'wa-msg out equipe pending';
        var t = document.createElement('div'); t.className = 'wa-text'; t.textContent = texto;
        var m = document.createElement('div'); m.className = 'wa-meta';
        m.innerHTML = new Date().toTimeString().slice(0, 5) + ' <i class="bi bi-clock"></i>';
        d.appendChild(t); d.appendChild(m); box.appendChild(d);
        rolarFim(true);
    }

    // Cliques: conversas, filtros e "voltar" trocam o conteúdo sem recarregar
    document.addEventListener('click', function (e) {
        var a = e.target.closest('.wa a[href]');
        if (!a || e.ctrlKey || e.metaKey || e.shiftKey || a.target === '_blank') return;
        var u = new URL(a.href, location.href);
        if (u.origin !== location.origin || u.pathname !== '/whatsapp') return; // chamados, perfis etc. abrem normal
        e.preventDefault();
        navegar(u.href, true);
    });

    // Formulários da tela (busca, ações, resposta, nota) sem recarregar
    document.addEventListener('submit', function (e) {
        var f = e.target.closest('.wa form');
        if (!f) return;
        e.preventDefault();
        if (f.method.toLowerCase() === 'get') {
            navegar(f.action.split('?')[0] + '?' + new URLSearchParams(new FormData(f)).toString(), true);
            return;
        }
        var ta = f.querySelector('textarea');
        var texto = ta ? ta.value.trim() : '';
        if (ta && !texto) return;
        var dados = new FormData(f);
        var resposta = f.matches('[data-wa-pane="resp"]');
        if (ta) { ta.value = ''; ta.focus(); }
        if (resposta) bolhaOtimista(texto);
        f.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        buscar(f.action, { method: 'POST', body: dados })
            .then(function (res) {
                // Resposta e nota: atualiza só as partes (o campo de texto fica como está).
                // Assumir/encerrar/vincular etc.: troca a conversa inteira (os botões mudam).
                if (ta) trocarPartes(res.doc); else trocarTudo(res.doc);
                mostrarToasts(res.doc);
                if (res.url && res.url !== location.href) history.replaceState({ wa: 1 }, '', res.url);
            })
            .catch(function (er) { if (er.message !== 'sessao' && ta) { ta.value = texto; } })
            .finally(function () { f.querySelectorAll('button').forEach(function (b) { b.disabled = false; }); });
    });

    // Respostas rápidas: coloca o texto no campo (o técnico revisa e envia)
    document.addEventListener('click', function (e) {
        var b = e.target.closest('[data-wa-rapida]');
        if (!b) return;
        var ta = b.closest('form').querySelector('textarea');
        ta.value = ta.value.trim() ? ta.value.trim() + String.fromCharCode(10) + b.dataset.waRapida : b.dataset.waRapida;
        ta.focus(); ta.setSelectionRange(ta.value.length, ta.value.length);
    });

    // Abas Responder / Nota interna e Ctrl+Enter (delegados: valem após cada troca)
    document.addEventListener('click', function (e) {
        var t = e.target.closest('[data-wa-tab]');
        if (!t) return;
        document.querySelectorAll('[data-wa-tab]').forEach(function (x) { x.classList.toggle('active', x === t); x.setAttribute('aria-selected', x === t ? 'true' : 'false'); });
        document.querySelectorAll('[data-wa-pane]').forEach(function (p) { p.classList.toggle('d-none', p.dataset.waPane !== t.dataset.waTab); });
        var ta = document.querySelector('[data-wa-pane="' + t.dataset.waTab + '"] textarea');
        if (ta) ta.focus();
    });
    document.addEventListener('keydown', function (e) {
        if (!e.target.matches('.wa-form textarea')) return;
        if ((e.ctrlKey || e.metaKey) && e.key === 'Enter') { e.preventDefault(); e.target.form.requestSubmit(); }
    });
    window.addEventListener('popstate', function () { navegar(location.href, false); });

    // Mensagens novas: confere a cada 4 s e troca só a lista e a conversa
    setInterval(function () {
        if (document.hidden || ocupado) return;
        fetch("{{ route('whatsapp.atualizacoes') }}", { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.ok ? r.json() : null; })
            .then(function (d) {
                if (!d) return;
                if (marca !== null && d.marca !== marca && !ocupado) {
                    buscar(location.href).then(function (res) { trocarPartes(res.doc); }).catch(function () {});
                }
                marca = d.marca;
            }).catch(function () {});
    }, 4000);

    rolarFim(true);
})();
</script>
@endsection
