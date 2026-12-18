{{-- Aviso ao gestor: o número da FL entrou em grupos que ainda não são monitorados. --}}
@if (auth()->user()?->role === \App\Enums\UserRole::Gestor && ($novos = \App\Services\Whatsapp\GruposNovos::pendentes()))
    <div class="card mb-3 border-success" id="gruposNovos">
        <div class="card-header"><i class="bi bi-people me-1"></i> {{ count($novos) === 1 ? 'Grupo novo encontrado' : count($novos).' grupos novos encontrados' }}</div>
        <div class="card-body py-2">
            <p class="small text-secondary mb-2">O número da FOURLINE está nestes grupos, mas o portal ainda não lê as mensagens deles. Ative se for grupo de cliente.</p>
            <ul class="list-unstyled mb-0" style="max-height: 16rem; overflow-y: auto">
                @foreach ($novos as $g)
                    <li class="d-flex flex-wrap align-items-center gap-2 py-2 border-top">
                        <span class="me-auto text-break">{{ $g['nome'] ?: $g['jid'] }}</span>
                        <form method="POST" action="{{ route('settings.whatsapp-grupos.novo') }}" class="d-flex gap-2">
                            @csrf
                            <input type="hidden" name="jid" value="{{ $g['jid'] }}">
                            <button name="acao" value="ignorar" class="btn btn-sm btn-outline-secondary">Ignorar</button>
                            <button name="acao" value="ativar" class="btn btn-sm btn-primary">Ativar como grupo de cliente</button>
                        </form>
                    </li>
                @endforeach
            </ul>
        </div>
    </div>
@endif
