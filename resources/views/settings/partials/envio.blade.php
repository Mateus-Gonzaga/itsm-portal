@php
    $envioArte = \App\Services\Whatsapp\EnvioProgramado::arquivo($envio);
    $envioFeitos = collect(\App\Services\Whatsapp\EnvioProgramado::enviados($envio));
    $envioTotal = count($cfg['grupos']);
@endphp
<form method="POST" action="{{ route('settings.whatsapp-grupos.envio') }}" enctype="multipart/form-data" class="card mt-4" id="envio">
    @csrf @method('PUT')
    <div class="card-header"><i class="bi bi-image me-1"></i> Arte programada para os grupos</div>
    <div class="card-body">
        <p class="small text-secondary">O portal envia a arte com a mensagem uma única vez a <strong>todos os {{ $envioTotal }} grupos</strong> acima (clientes e interno), no dia e hora marcados.</p>
        @if ($errors->hasAny(['envio', 'envio_quando', 'envio_texto', 'envio_arte']))
            <div class="alert alert-danger small">{{ $errors->first() }}</div>
        @endif
        @if ($envioFeitos->isNotEmpty())
            <div class="alert alert-info small">Envio de {{ \App\Services\Whatsapp\EnvioProgramado::quando($envio)->format('d/m/Y H:i') }}: {{ $envioFeitos->filter(fn ($s) => $s === 'enviado')->count() }} de {{ $envioTotal }} grupos receberam. Para enviar de novo, escolha outra data.</div>
        @elseif ($envio['ligado'] && ! $envioArte)
            <div class="alert alert-warning small"><i class="bi bi-exclamation-triangle me-1"></i>Falta a arte. Sem ela nada será enviado.</div>
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="envio_ligado" value="0">
                    <input class="form-check-input" type="checkbox" id="evLigado" name="envio_ligado" value="1" @checked(old('envio_ligado', $envio['ligado']))>
                    <label class="form-check-label" for="evLigado">Enviar automaticamente</label>
                </div>
                <label class="form-label small mb-1" for="evQuando">Dia e hora (Brasília)</label>
                <input type="datetime-local" name="envio_quando" id="evQuando" class="form-control form-control-sm mb-3" required value="{{ old('envio_quando', str_replace(' ', 'T', $envio['quando'])) }}">
                <label class="form-label small mb-1" for="evTexto">Mensagem (use *asteriscos* para negrito)</label>
                <textarea name="envio_texto" id="evTexto" rows="6" maxlength="1000" required class="form-control form-control-sm">{{ old('envio_texto', $envio['texto']) }}</textarea>
            </div>
            <div class="col-md-6">
                <label class="form-label small mb-1" for="evArte">Arte (JPG ou PNG, até 10 MB)</label>
                <input type="file" name="envio_arte" id="evArte" accept="image/png,image/jpeg" class="form-control form-control-sm mb-2">
                <img id="evPreview" alt="Arte que será enviada" class="rounded border" style="max-width:100%;max-height:260px"
                     @if ($envioArte) src="{{ route('settings.whatsapp-grupos.envio.arte') }}" @else hidden @endif>
            </div>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-end gap-2">
        <button class="btn btn-sm btn-outline-secondary" form="envioTeste" @disabled(! $envioArte || ! $lembreteGrupo)><i class="bi bi-send me-1"></i>Testar no grupo interno</button>
        <button class="btn btn-sm btn-primary"><i class="bi bi-check-lg me-1"></i>Salvar envio</button>
    </div>
</form>
<form method="POST" action="{{ route('settings.whatsapp-grupos.envio.testar') }}" id="envioTeste"
      onsubmit="return confirm('Enviar agora a arte salva só no grupo interno?')">@csrf</form>
<script>
document.getElementById('evArte').addEventListener('change', function () {
    if (!this.files[0]) return;
    var img = document.getElementById('evPreview');
    img.src = URL.createObjectURL(this.files[0]);
    img.hidden = false;
});
</script>
