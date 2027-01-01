@extends('layouts.app')
@section('title', 'WhatsApp: equipe e grupos')
@section('content')
@php
    $gruposForm = old('grupos', collect($cfg['grupos'])->map(fn ($g) => ['remetentes' => \App\Services\Whatsapp\GruposConfig::texto($g['remetentes'] ?? [], $cfg)] + $g)->all());
    $nomes = collect($disponiveis)->pluck('nome', 'jid');
@endphp

<x-page-header icon="bi-people" title="WhatsApp: equipe e grupos"
    subtitle="Quem vira demanda no portal. Grupos que não estão aqui são ignorados." />

<div class="mb-3"><a href="{{ route('modules.settings') }}" class="small text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Configurações</a></div>

@if ($erro)<div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>{{ $erro }}</div>@endif
@error('grupos')<div class="alert alert-danger small">{{ $message }}</div>@enderror

@include('settings.partials.grupos-novos')

<form method="POST" action="{{ route('settings.whatsapp-grupos.update') }}">
    @csrf @method('PUT')
    <div class="row g-4">
        <div class="col-xl-4">
            <div class="card">
                <div class="card-header"><i class="bi bi-person-badge me-1"></i> Números da equipe</div>
                <div class="card-body">
                    <p class="small text-secondary">Um por linha, com DDD e, se quiser, o nome (ex.: <code>61 9458-3192 João Fourline</code>). No privado, mensagens desses números <strong>não</strong> viram demanda. Nos grupos de cliente, aparecem como fala da equipe.</p>
                    <textarea name="equipe" rows="10" class="form-control font-monospace @error('equipe') is-invalid @enderror" placeholder="61 9458-3192 João Fourline">{{ old('equipe', \App\Services\Whatsapp\GruposConfig::texto($cfg['equipe'], $cfg)) }}</textarea>
                </div>
            </div>
        </div>

        <div class="col-xl-8">
            <div class="card">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-people me-1"></i> Grupos monitorados</span>
                    <span class="small text-secondary">{{ count($disponiveis) }} grupo(s) no WhatsApp</span>
                </div>
                <div class="card-body">
                    <ul class="small text-secondary mb-3 ps-3">
                        <li><strong>Grupo de cliente</strong> (TI das empresas): capta quem <strong>não</strong> é da equipe.</li>
                        <li><strong>Grupo interno</strong> (demandas da equipe): capta <strong>só</strong> os números autorizados (ex.: o chefe).</li>
                    </ul>

                    <div id="listaGrupos">
                        @foreach ($gruposForm as $i => $g)
                            @include('settings.partials.grupo-linha', ['i' => $i, 'g' => $g, 'disponiveis' => $disponiveis])
                        @endforeach
                    </div>

                    <button type="button" class="btn btn-sm btn-outline-primary" id="addGrupo" @disabled(! count($disponiveis))>
                        <i class="bi bi-plus-lg me-1"></i>Adicionar grupo
                    </button>
                    @unless (count($disponiveis))<span class="small text-secondary ms-2">Conecte o WhatsApp para escolher os grupos.</span>@endunless
                </div>
            </div>
            @php $ignoradas = (array) cache(\App\Services\Whatsapp\Recebimento::CACHE_IGNORADAS, []); @endphp
            @if ($ignoradas)
                <details class="small text-secondary mt-3">
                    <summary>Últimas falas ignoradas no grupo interno ({{ count($ignoradas) }})</summary>
                    <ul class="mb-0 mt-2">
                        @foreach ($ignoradas as $ig)
                            <li>{{ $ig['quando'] }} · {{ $ig['nome'] ?: 'sem nome' }} · {{ $ig['fone'] ? '+'.$ig['fone'] : 'número oculto' }}</li>
                        @endforeach
                    </ul>
                    <div class="mt-1">Se alguém aqui deveria ser captado, inclua o número em "Números autorizados".</div>
                </details>
            @endif
            <div class="text-end mt-3"><button class="btn btn-primary"><i class="bi bi-check-lg me-1"></i>Salvar</button></div>
        </div>
    </div>
</form>

@include('settings.partials.lembrete')
@include('settings.partials.envio')

<template id="tplGrupo">
    @include('settings.partials.grupo-linha', ['i' => '__I__', 'g' => ['jid' => '', 'nome' => '', 'tipo' => 'cliente', 'remetentes' => ''], 'disponiveis' => $disponiveis])
</template>

@push('scripts')
<script>
(function () {
    var lista = document.getElementById('listaGrupos'), tpl = document.getElementById('tplGrupo'), n = {{ count($gruposForm) + 1000 }};
    function ajustar(linha) {
        var tipo = linha.querySelector('.g-tipo').value;
        linha.querySelector('.g-remetentes').classList.toggle('d-none', tipo !== 'interno');
        var sel = linha.querySelector('.g-jid'), nome = linha.querySelector('.g-nome');
        var op = sel.options[sel.selectedIndex];
        if (op && op.value && op.dataset.nome) nome.value = op.dataset.nome;
    }
    document.getElementById('addGrupo')?.addEventListener('click', function () {
        lista.insertAdjacentHTML('beforeend', tpl.innerHTML.replaceAll('__I__', n++));
        ajustar(lista.lastElementChild);
    });
    lista.addEventListener('change', function (e) {
        var linha = e.target.closest('.g-linha');
        if (linha) ajustar(linha);
    });
    lista.addEventListener('click', function (e) {
        if (e.target.closest('.g-remover')) e.target.closest('.g-linha').remove();
    });
    lista.querySelectorAll('.g-linha').forEach(ajustar);
})();
</script>
@endpush
@endsection
