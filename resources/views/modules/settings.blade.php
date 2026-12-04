@extends('layouts.app')
@section('title', 'Configurações')
@section('content')
@php $u = auth()->user(); $glpiDriver = config('glpi.driver'); @endphp

<x-page-header icon="bi-gear" title="Configurações" subtitle="Preferências e parâmetros do portal." />

<div class="row g-4">
    <div class="col-lg-6">
        {{-- Aparência --}}
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-palette me-1"></i> Aparência</div>
            <div class="card-body">
                <p class="text-muted small mb-2">Tema da interface (salvo neste navegador).</p>
                <div class="btn-group" role="group" aria-label="Tema">
                    <button type="button" class="btn btn-outline-secondary" onclick="setTheme('light')"><i class="bi bi-sun me-1"></i> Claro</button>
                    <button type="button" class="btn btn-outline-secondary" onclick="setTheme('dark')"><i class="bi bi-moon-stars me-1"></i> Escuro</button>
                </div>
            </div>
        </div>

        {{-- Conta --}}
        <div class="card">
            <div class="card-header"><i class="bi bi-person-circle me-1"></i> Conta</div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-4">Nome</dt><dd class="col-8">{{ $u->name }}</dd>
                    <dt class="col-4">E-mail</dt><dd class="col-8">{{ $u->email }}</dd>
                    <dt class="col-4">Perfil</dt><dd class="col-8">{{ $u->role->label() }}</dd>
                </dl>
                <p class="text-muted small mt-3 mb-0">
                    Editar dados e trocar senha:
                    <span class="badge rounded-pill" style="background:var(--fl-green-light);color:var(--fl-green-xdark)">em breve</span>
                </p>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        {{-- Integração GLPI --}}
        <div class="card mb-4">
            <div class="card-header"><i class="bi bi-plug me-1"></i> Integração GLPI</div>
            <div class="card-body">
                <dl class="row mb-0 small">
                    <dt class="col-4">Modo</dt>
                    <dd class="col-8">
                        @if ($glpiDriver === 'api')
                            <span class="badge bg-success">API (GLPI real)</span>
                        @else
                            <span class="badge bg-secondary">Fake (dados de teste)</span>
                        @endif
                    </dd>
                    <dt class="col-4">URL da API</dt><dd class="col-8">{{ config('glpi.api.url') ?: '—' }}</dd>
                </dl>
                <p class="text-muted small mt-3 mb-0">A troca Fake/API é feita por <code>GLPI_DRIVER</code> no <code>.env</code> (Fase 2).</p>
            </div>
        </div>

        @if ($u->role === \App\Enums\UserRole::Gestor)
            {{-- Assistente do WhatsApp --}}
            @php $ac = \App\Services\Whatsapp\AssistenteConfig::atual(); $acOn = app(\App\Services\Whatsapp\Triagem::class)->ligada($ac); @endphp
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-stars me-1"></i> Assistente do WhatsApp</div>
                <div class="card-body d-flex justify-content-between align-items-center gap-3">
                    <div class="small">
                        <span class="badge {{ $acOn ? 'bg-success' : 'bg-secondary' }} mb-1">{{ $acOn ? 'Ligado' : 'Desligado' }}</span>
                        <div class="text-muted">Certeza mínima {{ $ac['confianca'] }}% · {{ count(\App\Services\Whatsapp\AssistenteConfig::regras($ac)) }} regra(s) da FOURLINE</div>
                        @php $acC = \App\Services\Whatsapp\ConsumoIa::resumo($ac); @endphp
                        <div class="{{ $acC['baixo'] ? 'text-warning fw-semibold' : 'text-muted' }}">Saldo estimado: US$ {{ number_format($acC['saldo'], 2, ',', '.') }}{{ $acC['baixo'] ? ' · saldo baixo' : '' }}</div>
                    </div>
                    <a href="{{ route('settings.assistente') }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-sliders me-1"></i>Configurar</a>
                </div>
            </div>

            {{-- WhatsApp: equipe e grupos --}}
            @php $wg = \App\Services\Whatsapp\GruposConfig::atual(); @endphp
            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-people me-1"></i> WhatsApp: equipe e grupos</div>
                <div class="card-body d-flex justify-content-between align-items-center gap-3">
                    <div class="small text-muted">{{ count($wg['equipe']) }} número(s) da equipe · {{ count($wg['grupos']) }} grupo(s) monitorado(s)</div>
                    <a href="{{ route('settings.whatsapp-grupos') }}" class="btn btn-sm btn-outline-primary text-nowrap"><i class="bi bi-sliders me-1"></i>Configurar</a>
                </div>
            </div>
        @endif

        {{-- Notificações --}}
        <div class="card">
            <div class="card-header"><i class="bi bi-bell me-1"></i> Notificações</div>
            <div class="card-body">
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="n1" checked disabled>
                    <label class="form-check-label" for="n1">Notificação imediata por e-mail na abertura de chamados (ativo)</label>
                </div>
                <div class="form-check form-switch mb-2">
                    <input class="form-check-input" type="checkbox" id="n2" checked disabled>
                    <label class="form-check-label" for="n2">Notificações no sino do portal (ativo)</label>
                </div>
                <p class="text-muted small mt-3 mb-0">
                    <i class="bi bi-check-circle-fill text-success me-1"></i>
                    E-mails enviados via SMTP da Fourline para o cliente e suporte técnico.
                </p>
            </div>
        </div>
    </div>
</div>

<script>
    function setTheme(t) {
        document.documentElement.setAttribute('data-bs-theme', t);
        localStorage.setItem('theme', t);
    }
</script>
@endsection
