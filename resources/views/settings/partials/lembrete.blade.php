@php
    $internos = collect($cfg['grupos'])->where('tipo', 'interno');
    $lbDias = array_map('intval', (array) old('dias', $lembrete['dias']));
    $lbHoras = (array) old('horarios', $lembrete['horarios']);
@endphp
<form method="POST" action="{{ route('settings.whatsapp-grupos.lembrete') }}" class="card mt-4" id="lembrete">
    @csrf @method('PUT')
    <div class="card-header"><i class="bi bi-bell me-1"></i> Lembrete para atualizar os chamados</div>
    <div class="card-body">
        <p class="small text-secondary">O portal manda esta mensagem sozinho no grupo interno, nos horários abaixo.</p>
        @if ($errors->hasAny(['horarios', 'horarios.*', 'dias', 'texto', 'jid', 'lembrete']))
            <div class="alert alert-danger small">{{ $errors->first() }}</div>
        @endif

        <div class="row g-3">
            <div class="col-md-6">
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="ligado" value="0">
                    <input class="form-check-input" type="checkbox" id="lbLigado" name="ligado" value="1" @checked(old('ligado', $lembrete['ligado']))>
                    <label class="form-check-label" for="lbLigado">Enviar automaticamente</label>
                </div>
                <label class="form-label small mb-1" for="lbGrupo">Grupo</label>
                <select name="jid" id="lbGrupo" class="form-select form-select-sm mb-3">
                    @forelse ($internos as $g)
                        <option value="{{ $g['jid'] }}" @selected(old('jid', $lembreteGrupo['jid'] ?? '') === $g['jid'])>{{ $g['nome'] ?: $g['jid'] }}</option>
                    @empty
                        <option value="">Cadastre e salve um grupo interno acima</option>
                    @endforelse
                </select>

                <label class="form-label small mb-1">Horários</label>
                <div class="d-flex gap-2 mb-3">
                    @foreach ([0, 1, 2] as $i)
                        <input type="time" name="horarios[]" class="form-control form-control-sm" value="{{ $lbHoras[$i] ?? '' }}" aria-label="Horário {{ $i + 1 }}">
                    @endforeach
                </div>

                <label class="form-label small mb-1">Dias</label>
                <div class="d-flex flex-wrap gap-3 small">
                    @foreach ([1 => 'Seg', 2 => 'Ter', 3 => 'Qua', 4 => 'Qui', 5 => 'Sex', 6 => 'Sáb', 7 => 'Dom'] as $n => $d)
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="lbDia{{ $n }}" name="dias[]" value="{{ $n }}" @checked(in_array($n, $lbDias, true))>
                            <label class="form-check-label" for="lbDia{{ $n }}">{{ $d }}</label>
                        </div>
                    @endforeach
                </div>
            </div>
            <div class="col-md-6">
                <label class="form-label small mb-1" for="lbTexto">Mensagem (use *asteriscos* para negrito)</label>
                <textarea name="texto" id="lbTexto" rows="6" maxlength="1000" class="form-control form-control-sm">{{ old('texto', $lembrete['texto']) }}</textarea>
                <div class="form-check mt-2 small">
                    <input type="hidden" name="resumo" value="0">
                    <input class="form-check-input" type="checkbox" id="lbResumo" name="resumo" value="1" @checked(old('resumo', $lembrete['resumo']))>
                    <label class="form-check-label" for="lbResumo">Incluir quantos chamados estão em aberto, atrasados e sem técnico</label>
                </div>
            </div>
        </div>
    </div>
    <div class="card-footer d-flex justify-content-end gap-2">
        <button class="btn btn-sm btn-outline-secondary" form="lembreteAgora" @disabled(! $lembreteGrupo)><i class="bi bi-send me-1"></i>Enviar agora</button>
        <button class="btn btn-sm btn-primary"><i class="bi bi-check-lg me-1"></i>Salvar lembrete</button>
    </div>
</form>
<form method="POST" action="{{ route('settings.whatsapp-grupos.lembrete.enviar') }}" id="lembreteAgora"
      onsubmit="return confirm('Enviar o lembrete salvo agora no grupo?')">@csrf</form>
