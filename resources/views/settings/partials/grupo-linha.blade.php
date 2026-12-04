<div class="g-linha border rounded p-3 mb-3">
    <div class="row g-2 align-items-end">
        <div class="col-md-6">
            <label class="form-label small mb-1">Grupo</label>
            <select name="grupos[{{ $i }}][jid]" class="form-select form-select-sm g-jid" required>
                @if ($g['jid'] && ! collect($disponiveis)->contains('jid', $g['jid']))
                    <option value="{{ $g['jid'] }}" selected>{{ $g['nome'] ?: $g['jid'] }} (fora da lista atual)</option>
                @endif
                <option value="" @selected(! $g['jid'])>Escolha…</option>
                @foreach ($disponiveis as $d)
                    <option value="{{ $d['jid'] }}" data-nome="{{ $d['nome'] }}" @selected($g['jid'] === $d['jid'])>{{ $d['nome'] ?: $d['jid'] }}</option>
                @endforeach
            </select>
            <input type="hidden" name="grupos[{{ $i }}][nome]" class="g-nome" value="{{ $g['nome'] }}">
        </div>
        <div class="col-md-4">
            <label class="form-label small mb-1">Tipo</label>
            <select name="grupos[{{ $i }}][tipo]" class="form-select form-select-sm g-tipo">
                <option value="cliente" @selected($g['tipo'] === 'cliente')>Grupo de cliente</option>
                <option value="interno" @selected($g['tipo'] === 'interno')>Grupo interno (só autorizados)</option>
            </select>
        </div>
        <div class="col-md-2 text-end">
            <button type="button" class="btn btn-sm btn-outline-danger g-remover" title="Remover"><i class="bi bi-trash"></i></button>
        </div>
        <div class="col-12 g-remetentes">
            <label class="form-label small mb-1">Números autorizados neste grupo (um por linha)</label>
            <textarea name="grupos[{{ $i }}][remetentes]" rows="2" class="form-control form-control-sm font-monospace" placeholder="61 9100-6014 Halley Santos">{{ is_array($g['remetentes']) ? implode("\n", $g['remetentes']) : $g['remetentes'] }}</textarea>
        </div>
    </div>
</div>
