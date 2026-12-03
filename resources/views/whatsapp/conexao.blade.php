@extends('layouts.app')
@section('title', 'Conexão do WhatsApp')
@section('content')
@include('whatsapp.partials.topo', ['aba' => 'conexao'])
@php
    $fmt = function (string $n): string {
        $d = preg_replace('/\D/', '', $n);
        return match (strlen($d)) {
            13 => '+55 ('.substr($d, 2, 2).') '.substr($d, 4, 5).'-'.substr($d, 9),
            12 => '+55 ('.substr($d, 2, 2).') '.substr($d, 4, 4).'-'.substr($d, 8),
            default => $d ? '+'.$d : '—',
        };
    };
    $rotulos = [
        'open' => ['Conectado', 'success', 'bi-check-circle-fill'],
        'connecting' => ['Aguardando leitura do QR Code', 'warning', 'bi-qr-code'],
        'close' => ['Desconectado', 'secondary', 'bi-x-circle'],
        'inexistente' => ['Ainda não configurado', 'secondary', 'bi-plug'],
        'erro' => ['Evolution API sem resposta', 'danger', 'bi-exclamation-octagon'],
        'nao-configurada' => ['Evolution API não configurada no .env', 'danger', 'bi-gear'],
    ];
    [$rot, $cor, $ico] = $rotulos[$estado] ?? [$estado, 'secondary', 'bi-question-circle'];
    $gestor = auth()->user()->role === \App\Enums\UserRole::Gestor;
@endphp

<div class="row g-4">
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-phone me-1 text-success"></i> Número da FL</div>
            <div class="card-body">
                <div class="d-flex align-items-center gap-3 mb-3">
                    <span class="wa-conn-ic {{ $estado === 'open' ? 'ok' : '' }}"><i class="bi bi-whatsapp"></i></span>
                    <div>
                        <div class="fs-5 fw-semibold">{{ $fmt($numero) }}</div>
                        <span class="badge text-bg-{{ $cor }}" id="waEstado"><i class="bi {{ $ico }} me-1"></i>{{ $rot }}</span>
                    </div>
                </div>

                @if (! $conectado)
                    <div class="alert alert-warning small mb-3">
                        <i class="bi bi-info-circle me-1"></i><strong>Envio desligado</strong> (<code>WHATSAPP_CONNECTED=false</code>): mesmo conectado, as respostas da equipe ficam só gravadas no portal.
                    </div>
                @endif

                @if ($configurada && $gestor)
                    <div class="d-flex flex-wrap gap-2">
                        @if ($estado !== 'open')
                            <button type="button" class="btn btn-primary" id="btnQr"><i class="bi bi-qr-code me-1"></i>Conectar (gerar QR Code)</button>
                        @else
                            <form method="POST" action="{{ route('whatsapp.conexao.sair') }}" onsubmit="return confirm('Desconectar o WhatsApp do portal? As mensagens deixam de chegar até conectar de novo.')">
                                @csrf
                                <button class="btn btn-outline-danger"><i class="bi bi-box-arrow-right me-1"></i>Desconectar</button>
                            </form>
                        @endif
                    </div>
                @elseif (! $gestor)
                    <p class="small text-secondary mb-0">Somente gestores conectam ou desconectam o número.</p>
                @endif
            </div>
        </div>
    </div>

    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header"><i class="bi bi-qr-code-scan me-1 text-success"></i> Como conectar</div>
            <div class="card-body">
                <div class="row g-4 align-items-center">
                    <div class="col-md-6">
                        <ol class="wa-steps">
                            <li>No celular com o chip da FL, abra o <strong>WhatsApp Business</strong>.</li>
                            <li>Toque em <strong>⋮ › Aparelhos conectados › Conectar um aparelho</strong>.</li>
                            <li>Clique em <strong>Conectar (gerar QR Code)</strong> aqui ao lado e aponte o celular para o código.</li>
                            <li>Pronto: o celular continua funcionando normalmente e as conversas passam a aparecer no portal.</li>
                        </ol>
                    </div>
                    <div class="col-md-6 text-center">
                        <div id="qrBox" class="wa-qr">
                            @if ($estado === 'open')
                                <i class="bi bi-check-circle-fill text-success" style="font-size:3rem"></i>
                                <div class="small text-secondary mt-2">Número conectado.</div>
                            @else
                                <i class="bi bi-qr-code text-secondary" style="font-size:3rem"></i>
                                <div class="small text-secondary mt-2">O QR Code aparece aqui.</div>
                            @endif
                        </div>
                        <div class="small text-secondary mt-2" id="qrDica"></div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<style>
    .wa-conn-ic { width:54px; height:54px; border-radius:14px; display:inline-flex; align-items:center; justify-content:center; font-size:1.7rem; background:#e2e8f0; color:#64748b; }
    .wa-conn-ic.ok { background:rgba(34,197,94,.15); color:#16a34a; }
    .wa-steps { padding-left:1.2rem; margin:0; font-size:.9rem; }
    .wa-steps li { margin-bottom:.6rem; }
    .wa-qr { width:260px; height:260px; margin:0 auto; border:1px dashed var(--border-c); border-radius:16px; display:flex; flex-direction:column; align-items:center; justify-content:center; background:#fff; }
    .wa-qr img { width:240px; height:240px; image-rendering:pixelated; }
</style>
@push('scripts')
<script>
(function () {
    var btn = document.getElementById('btnQr');
    if (!btn) return;
    var box = document.getElementById('qrBox'), dica = document.getElementById('qrDica'), badge = document.getElementById('waEstado');
    var CSRF = document.querySelector('meta[name="csrf-token"]').content;
    var timer = null, renovar = null;

    function gerar() {
        btn.disabled = true;
        dica.textContent = 'Gerando QR Code…';
        fetch("{{ route('whatsapp.conexao.qr') }}", { method: 'POST', headers: { 'X-CSRF-TOKEN': CSRF, 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                btn.disabled = false;
                if (!d.ok) { dica.textContent = d.erro || 'Falhou.'; return; }
                if (d.estado === 'open') { location.reload(); return; }
                box.innerHTML = d.qr ? '<img alt="QR Code para conectar o WhatsApp" src="' + d.qr + '">' : '<div class="small">QR indisponível, tente de novo.</div>';
                dica.textContent = 'O código renova sozinho a cada 40 segundos.';
                badge.className = 'badge text-bg-warning'; badge.textContent = 'Aguardando leitura do QR Code';
                clearTimeout(renovar); renovar = setTimeout(gerar, 40000);
                if (!timer) timer = setInterval(verificar, 3000);
            })
            .catch(function () { btn.disabled = false; dica.textContent = 'Não foi possível gerar o QR Code.'; });
    }
    function verificar() {
        fetch("{{ route('whatsapp.conexao.estado') }}", { headers: { 'Accept': 'application/json' } })
            .then(function (r) { return r.json(); })
            .then(function (d) { if (d.estado === 'open') { clearInterval(timer); clearTimeout(renovar); location.reload(); } })
            .catch(function () {});
    }
    btn.addEventListener('click', gerar);
})();
</script>
@endpush
@endsection
