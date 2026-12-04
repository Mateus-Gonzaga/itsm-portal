@extends('layouts.app')
@section('title', 'Assistente do WhatsApp')
@section('content')
@php
    $diasNomes = [1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'];
    $v = fn ($k) => old($k, $cfg[$k]);
@endphp

<x-page-header icon="bi-stars" title="Assistente do WhatsApp"
    subtitle="Condições que o assistente segue para sugerir chamados. Ele só sugere: nunca escreve ao cliente." />

<div class="mb-3"><a href="{{ route('modules.settings') }}" class="small text-decoration-none"><i class="bi bi-arrow-left me-1"></i>Configurações</a></div>

@if ($chaveNoEnv)
    <div class="small text-secondary mb-3"><i class="bi bi-key me-1"></i>Chave da Anthropic definida no <code>.env</code> do servidor.</div>
@else
    <form method="POST" action="{{ route('settings.assistente.chave') }}" class="card mb-4 {{ $temChave ? '' : 'border-warning' }}">
        @csrf @method('PUT')
        <div class="card-body">
            <div class="fw-semibold mb-1"><i class="bi bi-key me-1"></i>Chave da Anthropic</div>
            <div class="small text-secondary mb-2">
                {{ $temChave ? 'Chave salva (guardada criptografada, não é exibida). Cole outra para trocar.' : 'Sem a chave o assistente não roda. Crie em platform.claude.com → API keys e cole aqui.' }}
            </div>
            <div class="input-group">
                <input type="password" name="chave" class="form-control @error('chave') is-invalid @enderror" placeholder="sk-ant-..." autocomplete="off">
                <button class="btn btn-primary">Salvar chave</button>
                @error('chave')<div class="invalid-feedback">{{ $message }}</div>@enderror
            </div>
        </div>
    </form>
@endif

<form method="POST" action="{{ route('settings.assistente.update') }}" id="formAssistente">
    @csrf @method('PUT')
    <div class="row g-4">
        <div class="col-xl-7">
            <div class="card mb-4">
                <div class="card-body">
                    <div class="d-flex justify-content-between align-items-start gap-3">
                        <div>
                            <div class="fw-semibold">Assistente ligado</div>
                            <div class="small text-secondary">Desligado, ele não analisa nenhuma conversa (nem pelo botão).</div>
                        </div>
                        <div class="form-check form-switch fs-4 m-0">
                            <input type="hidden" name="ligado" value="0">
                            <input class="form-check-input" type="checkbox" role="switch" name="ligado" value="1" id="ligado" @checked($v('ligado')) aria-label="Assistente ligado">
                        </div>
                    </div>
                    <hr>
                    <label for="confianca" class="form-label fw-semibold mb-0">Certeza mínima para sugerir: <span id="confiancaTxt">{{ $v('confianca') }}</span>%</label>
                    <div class="small text-secondary mb-2">Abaixo disso a análise fica registrada, mas o aviso de "abrir chamado" não aparece.</div>
                    <input type="range" class="form-range" min="50" max="100" step="5" id="confianca" name="confianca" value="{{ $v('confianca') }}">
                    <div class="d-flex justify-content-between small text-secondary"><span>50% · sugere mais</span><span>100% · só quando tiver certeza</span></div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-list-check me-1"></i>Regras da FOURLINE</div>
                <div class="card-body">
                    <p class="small text-secondary">Uma regra por linha, em português normal. Elas valem por cima das orientações padrão do assistente.</p>
                    <textarea name="regras" id="regras" rows="8" class="form-control @error('regras') is-invalid @enderror" maxlength="3000"
                              placeholder="Se mencionar PDV, caixa ou TEF parado, a prioridade é urgente.&#10;Problemas de impressora vão para a categoria Hardware.&#10;Pedido de orçamento ou dúvida financeira não é chamado.&#10;Loja Asa Norte é sempre prioridade alta.">{{ $v('regras') }}</textarea>
                    @error('regras')<div class="invalid-feedback">{{ $message }}</div>@enderror
                    <div class="d-flex flex-wrap gap-2 mt-2">
                        <span class="small text-secondary me-1">Exemplos:</span>
                        @foreach (['Se mencionar PDV, caixa ou TEF parado, a prioridade é urgente.', 'Problemas de impressora vão para a categoria Hardware.', 'Pedido de orçamento ou dúvida financeira não é chamado.', 'Troca de senha ou desbloqueio de usuário é pedido (request) com prioridade alta.'] as $ex)
                            <button type="button" class="btn btn-sm btn-outline-secondary js-exemplo" data-texto="{{ $ex }}"><i class="bi bi-plus me-1"></i>{{ \Illuminate\Support\Str::limit($ex, 42) }}</button>
                        @endforeach
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-funnel me-1"></i>Assuntos que nunca viram chamado</div>
                <div class="card-body">
                    <p class="small text-secondary">Palavras ou expressões separadas por vírgula. Se o cliente só falar disso, o filtro grátis descarta sem usar a IA (não gasta crédito).</p>
                    <input type="text" name="ignorar" class="form-control @error('ignorar') is-invalid @enderror" maxlength="1000" value="{{ $v('ignorar') }}" placeholder="orçamento, boleto, nota fiscal, cobrança, proposta">
                    @error('ignorar')<div class="invalid-feedback">{{ $message }}</div>@enderror
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-lightning me-1"></i>Abertura automática de chamado</div>
                <div class="card-body">
                    <p class="small text-secondary">Quando a sugestão passa da certeza mínima, o assistente pode abrir o chamado sozinho no GLPI. Ele nunca escreve ao cliente: o chamado aparece na conversa e na lista de chamados.</p>
                    @foreach (['nunca' => ['Nunca', 'Só sugere; um técnico confirma.'], 'fora_expediente' => ['Fora do expediente', 'À noite, fins de semana e fora dos dias marcados abaixo, abre sozinho. No expediente, só sugere.'], 'sempre' => ['Sempre', 'Abre sozinho a qualquer hora.']] as $val => [$rot, $desc])
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="auto_abrir" id="auto_{{ $val }}" value="{{ $val }}" @checked($v('auto_abrir') === $val)>
                            <label class="form-check-label" for="auto_{{ $val }}"><span class="fw-semibold">{{ $rot }}</span> <span class="small text-secondary">· {{ $desc }}</span></label>
                        </div>
                    @endforeach
                    <hr>
                    <div class="row g-3 align-items-end">
                        <div class="col-sm-6">
                            <label class="form-label small mb-1" for="espera">Analisar depois de o cliente ficar sem escrever por</label>
                            <div class="input-group input-group-sm" style="max-width:200px">
                                <input type="number" min="0" max="240" class="form-control @error('espera_min') is-invalid @enderror" id="espera" name="espera_min" value="{{ $v('espera_min') }}">
                                <span class="input-group-text">minutos</span>
                            </div>
                            <div class="form-text">Junta as mensagens seguidas numa análise só. Ex.: 2 a 5 minutos.</div>
                        </div>
                        <div class="col-sm-6">
                            <div class="form-check form-switch">
                                <input type="hidden" name="auto_so_vinculados" value="0">
                                <input class="form-check-input" type="checkbox" role="switch" name="auto_so_vinculados" value="1" id="soVinc" @checked($v('auto_so_vinculados'))>
                                <label class="form-check-label small" for="soVinc">Abrir sozinho só para contatos vinculados a um cliente do GLPI</label>
                            </div>
                            <div class="form-text">Números desconhecidos ficam só com a sugestão (evita chamado de spam ou engano).</div>
                        </div>
                    </div>
                    <div class="small text-secondary mt-3"><i class="bi bi-info-circle me-1"></i>Não abre se alguém da equipe já respondeu depois da última mensagem do cliente, nem abre dois chamados no mesmo atendimento (libera de novo quando a conversa é encerrada).</div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-clock me-1"></i>Expediente da equipe</div>
                <div class="card-body">
                    <p class="small text-secondary">Usado pela abertura automática "fora do expediente".</p>
                    <div class="form-check form-switch mb-3">
                        <input type="hidden" name="so_horario" value="0">
                        <input class="form-check-input" type="checkbox" role="switch" name="so_horario" value="1" id="soHorario" @checked($v('so_horario'))>
                        <label class="form-check-label" for="soHorario">Só analisar sozinho durante o expediente <span class="text-secondary small">(não vale se a abertura automática estiver ligada; o botão "Analisar" funciona sempre)</span></label>
                    </div>
                    <div class="row g-3 align-items-end" id="blocoHorario">
                        <div class="col-sm-6">
                            <div class="form-label small mb-1">Dias</div>
                            <div class="d-flex flex-wrap gap-1">
                                @foreach ($diasNomes as $n => $nome)
                                    <input type="checkbox" class="btn-check" name="dias[]" value="{{ $n }}" id="dia{{ $n }}" @checked(in_array($n, (array) $v('dias')))>
                                    <label class="btn btn-sm btn-outline-secondary" for="dia{{ $n }}">{{ $nome }}</label>
                                @endforeach
                            </div>
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small mb-1" for="hIni">Das</label>
                            <input type="time" class="form-control form-control-sm" id="hIni" name="hora_inicio" value="{{ $v('hora_inicio') }}">
                        </div>
                        <div class="col-6 col-sm-3">
                            <label class="form-label small mb-1" for="hFim">Até</label>
                            <input type="time" class="form-control form-control-sm @error('hora_fim') is-invalid @enderror" id="hFim" name="hora_fim" value="{{ $v('hora_fim') }}">
                            @error('hora_fim')<div class="invalid-feedback">{{ $message }}</div>@enderror
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header"><i class="bi bi-cash-coin me-1"></i>Créditos (para o saldo estimado)</div>
                <div class="card-body">
                    <p class="small text-secondary">Ao recarregar na Anthropic, atualize aqui o valor e a data: o saldo passa a contar a partir dela.</p>
                    <div class="row g-3">
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label small mb-1" for="credUsd">Crédito (US$)</label>
                            <input type="number" step="0.01" min="0" class="form-control form-control-sm @error('credito_usd') is-invalid @enderror" id="credUsd" name="credito_usd" value="{{ $v('credito_usd') }}">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label small mb-1" for="credDesde">Desde</label>
                            <input type="date" class="form-control form-control-sm @error('credito_desde') is-invalid @enderror" id="credDesde" name="credito_desde" value="{{ $v('credito_desde') }}">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label small mb-1" for="alerta">Avisar abaixo de (US$)</label>
                            <input type="number" step="0.5" min="0" class="form-control form-control-sm" id="alerta" name="alerta_usd" value="{{ $v('alerta_usd') }}">
                        </div>
                        <div class="col-sm-6 col-lg-3">
                            <label class="form-label small mb-1" for="cotacao">Cotação US$ → R$</label>
                            <input type="number" step="0.01" min="1" class="form-control form-control-sm" id="cotacao" name="cotacao" value="{{ $v('cotacao') }}">
                        </div>
                    </div>
                </div>
            </div>

            <div class="d-flex align-items-center gap-3">
                <button class="btn btn-primary"><i class="bi bi-check2 me-1"></i>Salvar condições</button>
                @if ($alteradoEm)
                    <span class="small text-secondary">Última alteração: {{ $alteradoEm->format('d/m/Y H:i') }}@if ($alteradoPor) por {{ $alteradoPor }}@endif</span>
                @endif
            </div>
        </div>

        {{-- Consumo e simulador --}}
        <div class="col-xl-5">
            @php
                $usd = fn ($v, $c = 2) => 'US$ '.number_format($v, $c, ',', '.');
                $brl = fn ($v) => 'R$ '.number_format($v * $consumo['cotacao'], 2, ',', '.');
                $num = fn ($v) => number_format($v, 0, ',', '.');
            @endphp
            <div class="card mb-4">
                <div class="card-header d-flex justify-content-between align-items-center">
                    <span><i class="bi bi-wallet2 me-1"></i>Créditos da IA</span>
                    <a href="https://platform.claude.com/settings/billing" target="_blank" rel="noopener" class="small text-decoration-none">Ver no painel da Anthropic <i class="bi bi-box-arrow-up-right"></i></a>
                </div>
                <div class="card-body">
                    @if ($consumo['baixo'])
                        <div class="alert alert-warning small py-2"><i class="bi bi-exclamation-triangle me-1"></i>Saldo baixo. Quando acabar, o assistente para de sugerir (o resto do portal segue normal).</div>
                    @endif
                    <div class="d-flex align-items-end justify-content-between gap-3">
                        <div>
                            <div class="small text-secondary">Saldo estimado</div>
                            <div class="fs-3 fw-bold {{ $consumo['baixo'] ? 'text-warning' : '' }}">{{ $usd($consumo['saldo']) }}</div>
                            <div class="small text-secondary">≈ {{ $brl($consumo['saldo']) }} · de {{ $usd($consumo['credito']) }} de crédito</div>
                        </div>
                        @if ($consumo['analises_restantes'] !== null)
                            <div class="text-end">
                                <div class="small text-secondary">Dá para cerca de</div>
                                <div class="fw-semibold">{{ $num($consumo['analises_restantes']) }} análises</div>
                            </div>
                        @endif
                    </div>
                    @php $pct = $consumo['credito'] > 0 ? max(0, min(100, $consumo['saldo'] / $consumo['credito'] * 100)) : 0; @endphp
                    <div class="progress my-3" style="height:6px" role="progressbar" aria-label="Saldo restante" aria-valuenow="{{ round($pct) }}" aria-valuemin="0" aria-valuemax="100">
                        <div class="progress-bar {{ $consumo['baixo'] ? 'bg-warning' : 'bg-success' }}" style="width: {{ $pct }}%"></div>
                    </div>
                    <dl class="consumo-dl">
                        <dt>Gasto este mês</dt><dd>{{ $usd($consumo['mes_custo'], 4) }} <span class="text-secondary">(≈ {{ $brl($consumo['mes_custo']) }})</span></dd>
                        <dt>Tokens este mês</dt><dd>{{ $num($consumo['mes_entrada']) }} lidos · {{ $num($consumo['mes_saida']) }} escritos</dd>
                        <dt>Análises este mês</dt><dd>{{ $num($consumo['mes_ia']) }} pela IA · {{ $num($consumo['mes_regras']) }} pelo filtro grátis</dd>
                        @if ($consumo['por_analise'] !== null)
                            <dt>Custo médio</dt><dd>{{ $usd($consumo['por_analise'], 5) }} por análise</dd>
                        @endif
                    </dl>
                    <div class="small text-secondary mt-2">Estimativa feita pelo portal com os tokens de cada análise. O valor oficial está no painel da Anthropic.</div>
                </div>
            </div>

            <div class="card">
                <div class="card-header"><i class="bi bi-play-circle me-1"></i>Simular</div>
                <div class="card-body">
                    <p class="small text-secondary">Cole uma conversa de exemplo e veja o que o assistente sugeriria <strong>com as regras do formulário</strong>, mesmo antes de salvar. Não grava nada e não envia nada.</p>
                    <textarea id="simConversa" rows="6" class="form-control mb-2" maxlength="4000"
                              placeholder="Cliente: Bom dia&#10;Cliente: O caixa 3 da loja Asa Norte não passa cartão&#10;Equipe: Já reiniciou o TEF?&#10;Cliente: Sim, continua igual">Cliente: Bom dia
Cliente: O caixa 3 da loja Asa Norte não passa cartão, aparece erro no TEF
Cliente: Já reiniciei e continua</textarea>
                    <div class="small text-secondary mb-2">Uma fala por linha. Comece com <code>Cliente:</code> ou <code>Equipe:</code>.</div>
                    <button type="button" class="btn btn-outline-primary w-100" id="btnSimular" @disabled(! $temChave)><i class="bi bi-stars me-1"></i>Simular</button>
                    <div id="simResultado" class="mt-3" aria-live="polite"></div>
                    <div class="small text-secondary mt-2">Cada simulação usa a IA (custa frações de centavo), exceto quando o filtro grátis resolve.</div>
                </div>
            </div>
            <div class="small text-secondary mt-3">Modelo: <code>{{ $modelo }}</code>. Alterações ficam registradas na Auditoria.</div>
        </div>
    </div>
</form>

<style>
    @media (min-width: 1200px) { .sim-card { position: sticky; top: 80px; } }
    .sim-res { border:1px solid var(--border-c); border-radius:10px; padding:12px; }
    .sim-res dl { display:grid; grid-template-columns: 96px 1fr; gap:4px 10px; margin:8px 0 0; font-size:.85rem; }
    .sim-res dt { color:var(--muted-c); font-weight:500; }
    .consumo-dl { display:grid; grid-template-columns: 130px 1fr; gap:6px 12px; margin:0; font-size:.85rem; }
    .consumo-dl dt { color:var(--muted-c); font-weight:500; }
    .consumo-dl dd { margin:0; }
    .sim-res dd { margin:0; }
</style>
@push('scripts')
<script>
(function () {
    var faixa = document.getElementById('confianca'), txt = document.getElementById('confiancaTxt');
    faixa.addEventListener('input', function () { txt.textContent = faixa.value; });

    var so = document.getElementById('soHorario'), bloco = document.getElementById('blocoHorario');


    var regras = document.getElementById('regras');
    document.querySelectorAll('.js-exemplo').forEach(function (b) {
        b.addEventListener('click', function () {
            var t = b.dataset.texto;
            if (regras.value.indexOf(t) !== -1) return;
            regras.value = (regras.value.trim() ? regras.value.trim() + String.fromCharCode(10) : '') + t;
            regras.focus();
        });
    });

    var prio = { low: 'Baixa', medium: 'Média', high: 'Alta', urgent: 'Urgente' };
    var tipo = { incident: 'Incidente', request: 'Requisição' };
    function esc(s) { var d = document.createElement('div'); d.textContent = s == null ? '' : String(s); return d.innerHTML; }
    var btn = document.getElementById('btnSimular'), out = document.getElementById('simResultado');
    btn.addEventListener('click', function () {
        var dados = new FormData(document.getElementById('formAssistente'));
        dados.set('_method', 'POST');
        dados.set('conversa', document.getElementById('simConversa').value);
        btn.disabled = true;
        out.innerHTML = '<div class="skeleton" style="height:90px;border-radius:10px"></div>';
        fetch(@json(route('settings.assistente.simular')), { method: 'POST', body: dados, headers: { 'Accept': 'application/json' }, credentials: 'same-origin' })
            .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
            .then(function (res) {
                var j = res.j;
                if (!res.ok) {
                    var msg = j.erro || (j.errors ? Object.values(j.errors)[0][0] : 'Erro ao simular.');
                    out.innerHTML = '<div class="alert alert-danger small mb-0">' + esc(msg) + '</div>';
                    return;
                }
                var cab = j.sugerir
                    ? '<span class="badge text-bg-primary"><i class="bi bi-plus-circle me-1"></i>Sugere abrir chamado</span>'
                    : (j.precisa_chamado ? '<span class="badge text-bg-warning">Seria chamado, mas abaixo da certeza mínima</span>'
                                         : '<span class="badge text-bg-secondary">Não é chamado</span>');
                var html = '<div class="sim-res">' + cab + ' <span class="small text-secondary ms-1">' + esc(j.confianca) + '% de certeza' + (j.fonte === 'regras' ? ' · filtro grátis' : '') + '</span>'
                    + '<div class="small mt-2">' + esc(j.motivo) + '</div>';
                if (j.precisa_chamado) {
                    html += '<dl><dt>Título</dt><dd class="fw-semibold">' + esc(j.titulo) + '</dd>'
                        + '<dt>Descrição</dt><dd>' + esc(j.descricao) + '</dd>'
                        + '<dt>Tipo</dt><dd>' + esc(tipo[j.tipo] || j.tipo) + '</dd>'
                        + '<dt>Prioridade</dt><dd>' + esc(prio[j.prioridade] || j.prioridade) + '</dd>'
                        + '<dt>Categoria</dt><dd>' + (j.categoria_id ? '#' + esc(j.categoria_id) : '—') + '</dd></dl>';
                }
                out.innerHTML = html + '</div>';
            })
            .catch(function () { out.innerHTML = '<div class="alert alert-danger small mb-0">Erro ao simular.</div>'; })
            .finally(function () { btn.disabled = false; });
    });
})();
</script>
@endpush
@endsection
