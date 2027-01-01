@extends('layouts.app')
@section('title', 'Entrar')
@section('auth-width', '952px')
@section('content')
<div class="login-split">
    {{-- Painel da imagem: logo, saudação e texto sobre a foto --}}
    <div class="login-hero" style="background-image:url('{{ asset('img/login-bg.jpg') }}')">
        {{-- Vídeo em loop (sem som). Só é baixado no computador; no celular ou em economia de dados
             fica a imagem parada do fundo (primeiro quadro do vídeo). --}}
        <video class="login-hero-video" id="loginVideo" muted loop playsinline preload="none" aria-hidden="true"
               data-src="{{ asset('img/login-bg.mp4') }}"></video>
        <span class="login-deco-ring" aria-hidden="true"></span>
        <div class="login-hero-txt">
            {{-- Cópia do logo só com "FOURLINE" colorido (o "CONNECT" preto some no fundo escuro) --}}
            <img src="{{ asset('logo-fourline-cortada.png') }}" alt="FOURLINE" class="login-hero-logo">
            @if ($saudacao = \App\Support\Saudacao::atual())
                <h2><i class="bi {{ $saudacao['icone'] }} me-2" style="color:#c5d92d" aria-hidden="true"></i>{{ $saudacao['titulo'] }}</h2>
                <p>{{ $saudacao['texto'] }}</p>
            @else
                <h2>Bem-vindo de volta!</h2>
                <p>Central de chamados</p>
            @endif
        </div>
    </div>

    <div class="login-form">
        <h1 class="login-title">Entrar</h1>
        <p class="login-sub">Acesse com o usuário e a senha FOURLINE.</p>

        @if ($errors->any())
            <div class="alert alert-danger py-2 small d-flex align-items-center gap-2"><i class="bi bi-exclamation-circle"></i>{{ $errors->first() }}</div>
        @endif

        <form method="POST" action="{{ route('login') }}">
            @csrf
            <div class="login-field mb-3">
                <i class="bi bi-person"></i>
                <input type="text" id="login" name="login" value="{{ old('login') }}" required autofocus
                       autocapitalize="none" autocomplete="username" placeholder="Usuário FOURLINE" aria-label="Usuário">
            </div>
            <div class="login-field mb-3">
                <i class="bi bi-lock"></i>
                <input type="password" id="password" name="password" required autocomplete="current-password" placeholder="Senha" aria-label="Senha">
                <button type="button" id="toggleSenha" aria-label="Mostrar senha" title="Mostrar senha"><i class="bi bi-eye"></i></button>
            </div>
            <div class="d-flex justify-content-between align-items-center gap-2 mb-4">
                <div class="form-check mb-0">
                    <input type="checkbox" name="remember" id="remember" class="form-check-input">
                    <label for="remember" class="form-check-label">Lembrar de mim</label>
                </div>
            </div>
            <button class="btn btn-primary login-btn w-100">Entrar</button>
        </form>
        <p class="login-help">Problemas para acessar? Fale com o administrador do sistema.</p>
    </div>
</div>

@push('scripts')
<script>
(function () {
    var v = document.getElementById('loginVideo');
    var economia = navigator.connection && navigator.connection.saveData;
    if (v && window.innerWidth >= 768 && !economia) {
        v.src = v.dataset.src;
        v.addEventListener('playing', function () { v.classList.add('on'); });
        var p = v.play();
        if (p && p.catch) p.catch(function () {});
    }
})();
(function () {
    var btn = document.getElementById('toggleSenha'), campo = document.getElementById('password');
    if (!btn || !campo) return;
    btn.addEventListener('click', function () {
        var mostrar = campo.type === 'password';
        campo.type = mostrar ? 'text' : 'password';
        btn.querySelector('i').className = mostrar ? 'bi bi-eye-slash' : 'bi bi-eye';
        btn.setAttribute('aria-label', mostrar ? 'Ocultar senha' : 'Mostrar senha');
        btn.title = btn.getAttribute('aria-label');
    });
})();
</script>
@endpush
@endsection
