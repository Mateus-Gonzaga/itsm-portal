{{-- Cabeçalho e abas do módulo WhatsApp (Conversas | Contatos). Espera $aba e $conectado. --}}
<x-page-header icon="bi-whatsapp" title="WhatsApp"
    subtitle="Conversas com clientes: o assistente atende e a equipe assume quando precisa.">
    @php
        // Estado real do número (consulta a Evolution no máximo a cada 20 s).
        $evo = app(\App\Services\Whatsapp\EvolutionClient::class);
        $estadoTopo = ! $conectado ? 'desligado'
            : ($evo->configured() ? \Illuminate\Support\Facades\Cache::remember('whatsapp:estado_topo', 20, fn () => $evo->state()) : 'erro');
    @endphp
    @if ($estadoTopo === 'open')
        <a href="{{ route('whatsapp.conexao') }}" class="wa-conn ok text-decoration-none"><i class="bi bi-circle-fill"></i> Conectado</a>
    @elseif ($estadoTopo === 'desligado')
        <span class="wa-conn" title="As respostas ficam gravadas no portal e serão enviadas quando o envio for ligado."><i class="bi bi-circle"></i> Envio desligado</span>
    @else
        <a href="{{ route('whatsapp.conexao') }}" class="wa-conn off text-decoration-none" title="Clique para conectar o número"><i class="bi bi-circle-fill"></i> WhatsApp desconectado</a>
    @endif
</x-page-header>

<nav class="wa-tabs-top" aria-label="Seções do WhatsApp">
    <a href="{{ route('whatsapp.index') }}" class="{{ $aba === 'conversas' ? 'active' : '' }}" @if ($aba === 'conversas') aria-current="page" @endif>
        <i class="bi bi-chat-dots me-1"></i>Conversas
    </a>
    <a href="{{ route('whatsapp.contatos') }}" class="{{ $aba === 'contatos' ? 'active' : '' }}" @if ($aba === 'contatos') aria-current="page" @endif>
        <i class="bi bi-person-lines-fill me-1"></i>Contatos
    </a>
    <a href="{{ route('whatsapp.conexao') }}" class="{{ $aba === 'conexao' ? 'active' : '' }}" @if ($aba === 'conexao') aria-current="page" @endif>
        <i class="bi bi-qr-code me-1"></i>Conexão
    </a>
</nav>

<style>
    .wa-conn { display:inline-flex; align-items:center; gap:6px; font-size:.82rem; font-weight:600; color:var(--muted-c); background:var(--surface); border:1px solid var(--border-c); border-radius:999px; padding:5px 12px; }
    .wa-conn i { font-size:.6rem; color:#94a3b8; }
    .wa-conn.ok i { color:#22c55e; }
    .wa-conn.off i { color:#ef4444; }
    .wa-tabs-top { display:flex; gap:4px; margin:-8px 0 16px; border-bottom:1px solid var(--border-c); }
    .wa-tabs-top a { padding:8px 14px; font-weight:600; font-size:.9rem; color:var(--muted-c); text-decoration:none; border-bottom:2px solid transparent; margin-bottom:-1px; }
    .wa-tabs-top a:hover { color:var(--fl-green); }
    .wa-tabs-top a.active { color:var(--fl-green); border-bottom-color:var(--fl-green); }
</style>
