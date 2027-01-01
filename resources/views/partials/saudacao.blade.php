{{-- Saudação de data especial no topo do portal. Fechou, não volta (guardado no navegador). --}}
@if ($saudacao = \App\Support\Saudacao::atual())
    <div class="saudacao" id="saudacao" role="status" hidden>
        <i class="bi {{ $saudacao['icone'] }} saudacao-ic" aria-hidden="true"></i>
        <div class="flex-grow-1"><strong>{{ $saudacao['titulo'] }}</strong> <span>{{ $saudacao['texto'] }}</span></div>
        <button type="button" class="btn-close btn-close-white" aria-label="Fechar aviso"></button>
    </div>
    <style>
        .saudacao { display: flex; align-items: center; gap: 14px; margin-bottom: 1.25rem; padding: 14px 18px; border-radius: 14px;
            color: #fff; background: linear-gradient(100deg, #033d22, #0a7a45); }
        .saudacao[hidden] { display: none; }
        .saudacao strong { font-size: 1.05rem; margin-right: 4px; }
        .saudacao span { font-size: .93rem; }
        .saudacao-ic { font-size: 1.4rem; color: #c5d92d; }
    </style>
    <script>
    (function () {
        var el = document.getElementById('saudacao'), chave = 'saudacao:{{ auth()->id() }}', id = @json($saudacao['id']), visto = null;
        try { visto = localStorage.getItem(chave); } catch (e) {}
        if (visto === id) return;
        el.hidden = false;
        el.querySelector('button').addEventListener('click', function () {
            el.hidden = true;
            try { localStorage.setItem(chave, id); } catch (e) {}
        });
    })();
    </script>
@endif
