<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposConfig;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Configurações > WhatsApp: equipe e grupos (só gestor). */
class WhatsappGruposController extends Controller
{
    public function edit(EvolutionClient $evolution): View
    {
        $disponiveis = [];
        $erro = null;
        try {
            $disponiveis = $evolution->configured() ? $evolution->grupos() : [];
        } catch (\Throwable) {
            $erro = 'Não foi possível listar os grupos agora (WhatsApp desconectado?). Os já cadastrados continuam valendo.';
        }

        return view('settings.whatsapp-grupos', ['cfg' => GruposConfig::atual(), 'disponiveis' => $disponiveis, 'erro' => $erro]);
    }

    public function update(Request $request): RedirectResponse
    {
        $d = $request->validate([
            'equipe' => ['nullable', 'string', 'max:3000'],
            'grupos' => ['nullable', 'array', 'max:100'],
            'grupos.*.jid' => ['required', 'string', 'max:32', 'regex:/^[0-9-]+@g\.us$/'],
            'grupos.*.nome' => ['nullable', 'string', 'max:120'],
            'grupos.*.tipo' => ['required', 'in:cliente,interno'],
            'grupos.*.remetentes' => ['nullable', 'string', 'max:1000'],
        ], ['grupos.*.jid.regex' => 'Grupo inválido.']);

        $grupos = collect($d['grupos'] ?? [])->unique('jid')->map(fn ($g) => [
            'jid' => $g['jid'],
            'nome' => trim((string) ($g['nome'] ?? '')),
            'tipo' => $g['tipo'],
            'remetentes' => GruposConfig::lista($g['remetentes'] ?? ''),
        ])->values();
        if ($sem = $grupos->first(fn ($g) => $g['tipo'] === 'interno' && $g['remetentes'] === [])) {
            return back()->withInput()->withErrors(['grupos' => "O grupo interno \"{$sem['nome']}\" precisa de pelo menos um número autorizado."]);
        }

        $nomes = GruposConfig::nomesDe($d['equipe'] ?? '');
        foreach ($d['grupos'] ?? [] as $g) {
            $nomes += GruposConfig::nomesDe($g['remetentes'] ?? '');
        }
        $cfg = ['equipe' => GruposConfig::lista($d['equipe'] ?? ''), 'grupos' => $grupos->all(), 'nomes' => $nomes];
        AppSetting::put(GruposConfig::CHAVE, $cfg, $request->user()->id);
        AuditLog::record('whatsapp.grupos', 'Alterou equipe e grupos do WhatsApp ('.count($cfg['equipe']).' número(s) da equipe, '.count($cfg['grupos']).' grupo(s))');

        return redirect()->route('settings.whatsapp-grupos')->with('status', 'Equipe e grupos salvos.');
    }
}
