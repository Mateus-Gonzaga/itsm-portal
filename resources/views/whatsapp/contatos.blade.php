@extends('layouts.app')
@section('title', 'Contatos do WhatsApp')
@section('content')
@include('whatsapp.partials.topo', ['aba' => 'contatos'])
@php
    $curto = fn (?string $e) => $e ? trim((string) \Illuminate\Support\Arr::last(preg_split('/\s*[>›]\s*/u', html_entity_decode($e, ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: [''])) : null;
@endphp

<div class="card">
    <div class="card-body">
        <div class="d-flex flex-wrap justify-content-between align-items-center gap-3 mb-3">
            <form method="GET" class="d-flex gap-2" style="max-width:380px; flex:1 1 260px">
                @if ($vinculo)<input type="hidden" name="v" value="{{ $vinculo }}">@endif
                <div class="input-group input-group-sm">
                    <span class="input-group-text"><i class="bi bi-search"></i></span>
                    <input type="search" name="q" value="{{ $q }}" class="form-control" placeholder="Nome, loja ou número">
                </div>
                <button class="btn btn-sm btn-outline-secondary">Buscar</button>
            </form>
            <div class="d-flex gap-2 flex-wrap">
                <a href="{{ route('whatsapp.contatos', array_filter(['q' => $q ?: null])) }}" class="filter-chip {{ $vinculo === '' ? 'active' : '' }}">Todos ({{ $total }})</a>
                <a href="{{ route('whatsapp.contatos', array_filter(['q' => $q ?: null, 'v' => 'sim'])) }}" class="filter-chip {{ $vinculo === 'sim' ? 'active' : '' }}"><i class="bi bi-building me-1"></i>Clientes ({{ $total - $semVinculo }})</a>
                <a href="{{ route('whatsapp.contatos', array_filter(['q' => $q ?: null, 'v' => 'nao'])) }}" class="filter-chip {{ $vinculo === 'nao' ? 'active' : '' }}"><i class="bi bi-question-circle me-1"></i>Não reconhecidos ({{ $semVinculo }})</a>
            </div>
        </div>

        @if ($contatos->isEmpty())
            <x-empty-state icon="bi-person-lines-fill" title="Nenhum contato"
                :text="$q !== '' ? 'Nada encontrado para “'.$q.'”.' : 'Os números que conversarem com a FL pelo WhatsApp aparecem aqui.'" />
        @else
            <div class="table-wrap">
                <table class="table table-hover align-middle mb-0 table-cards">
                    <thead>
                        <tr><th>Contato</th><th>Telefone</th><th>Cliente (GLPI)</th><th>Loja</th><th>Situação</th><th>Mensagens</th><th>Último contato</th><th></th></tr>
                    </thead>
                    <tbody>
                        @foreach ($contatos as $c)
                            @php $st = $c->statusInfo(); @endphp
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center gap-2">
                                        @include('whatsapp.partials.avatar', ['c' => $c])
                                        <span class="fw-semibold">{{ $c->contact_name ?: '—' }}</span>
                                    </div>
                                </td>
                                <td class="text-nowrap">{{ $c->formattedPhone() }}</td>
                                <td>{!! $c->glpi_user_name ? e($c->glpi_user_name) : '<span class="badge bg-warning-subtle text-warning-emphasis">Não vinculado</span>' !!}</td>
                                <td class="small text-secondary" title="{{ $c->glpi_entity ? html_entity_decode($c->glpi_entity, ENT_QUOTES | ENT_HTML5, 'UTF-8') : '' }}">{{ $curto($c->glpi_entity) ?: '—' }}</td>
                                <td><span class="badge rounded-pill text-bg-{{ $st['color'] }}"><i class="bi {{ $st['icon'] }} me-1"></i>{{ $st['label'] }}</span></td>
                                <td>{{ $c->mensagens_count }}</td>
                                <td class="small text-secondary text-nowrap">{{ $c->last_message_at?->format('d/m/Y H:i') ?? '—' }}</td>
                                <td class="text-nowrap text-end">
                                    <a href="{{ route('whatsapp.index', ['c' => $c->id]) }}" class="btn btn-sm btn-outline-secondary" title="Abrir conversa"><i class="bi bi-chat-dots"></i></a>
                                    <button type="button" class="btn btn-sm btn-outline-primary js-edit-contato" title="Editar contato"
                                            data-action="{{ route('whatsapp.contatos.update', ['conversa' => $c->id] + request()->only('q', 'v', 'page')) }}"
                                            data-nome="{{ $c->contact_name }}" data-telefone="{{ $c->formattedPhone() }}" data-cliente="{{ $c->glpi_user_id }}">
                                        <i class="bi bi-pencil"></i>
                                    </button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($contatos->hasPages())
                <div class="mt-3 d-flex justify-content-center">{{ $contatos->onEachSide(1)->links() }}</div>
            @endif
        @endif
    </div>
</div>

{{-- Editar contato --}}
<div class="modal fade" id="contatoModal" tabindex="-1" aria-labelledby="contatoTitulo" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="contatoForm">
            @csrf @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title" id="contatoTitulo">Editar contato</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Fechar"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label">Telefone</label>
                    <input type="text" class="form-control" id="contatoTelefone" disabled>
                </div>
                <div class="mb-3">
                    <label class="form-label" for="contatoNome">Nome do contato</label>
                    <input type="text" name="contact_name" id="contatoNome" class="form-control" maxlength="120" placeholder="Ex.: Ana - gerente da loja">
                </div>
                <div>
                    <label class="form-label" for="contatoCliente">Cliente no GLPI</label>
                    <select name="glpi_user_id" id="contatoCliente" class="form-select">
                        <option value="">Não vinculado</option>
                        @foreach ($clientes as $cl)
                            <option value="{{ $cl['id'] }}">{{ $cl['name'] }}@if ($cl['entity']) · {{ $curto($cl['entity']) }}@endif</option>
                        @endforeach
                    </select>
                    <div class="form-text">Vinculado, a conversa mostra os chamados desse cliente e os chamados abertos pelo WhatsApp saem em nome dele.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancelar</button>
                <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Salvar</button>
            </div>
        </form>
    </div>
</div>

<style>
    .wa-avatar { position:relative; overflow:hidden; width:34px; height:34px; border-radius:50%; flex:0 0 auto; display:inline-flex; align-items:center; justify-content:center; background:#e2e8f0; color:#64748b; }
    .wa-avatar.known { background:rgba(6,138,79,.12); color:var(--fl-green); }
    .wa-avatar img { position:absolute; inset:0; width:100%; height:100%; object-fit:cover; }
    .wa-avatar.has-photo i { visibility:hidden; }
</style>
@push('scripts')
<script>
(function () {
    var modalEl = document.getElementById('contatoModal');
    var modal = bootstrap.Modal.getOrCreateInstance(modalEl);
    document.querySelectorAll('.js-edit-contato').forEach(function (b) {
        b.addEventListener('click', function () {
            document.getElementById('contatoForm').action = b.dataset.action;
            document.getElementById('contatoTelefone').value = b.dataset.telefone || '';
            document.getElementById('contatoNome').value = b.dataset.nome || '';
            document.getElementById('contatoCliente').value = b.dataset.cliente || '';
            modal.show();
        });
    });
    modalEl.addEventListener('shown.bs.modal', function () { document.getElementById('contatoNome').focus(); });
})();
</script>
@endpush
@endsection
