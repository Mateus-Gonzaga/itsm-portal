<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposConfig;
use App\Services\Whatsapp\GruposNovos;
use App\Services\Whatsapp\Lembrete;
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
            if ($evolution->configured()) {
                $disponiveis = $evolution->grupos();
                GruposNovos::atualizar($disponiveis);
            }
        } catch (\Throwable) {
            $erro = 'Não foi possível listar os grupos agora (WhatsApp desconectado?). Os já cadastrados continuam valendo.';
        }

        return view('settings.whatsapp-grupos', [
            'cfg' => GruposConfig::atual(), 'disponiveis' => $disponiveis, 'erro' => $erro,
            'lembrete' => Lembrete::config(), 'lembreteGrupo' => Lembrete::grupo(),
        ]);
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
        // Grupo retirado de propósito não volta como "novo".
        GruposNovos::ignorar(array_values(array_diff(array_column(GruposConfig::atual()['grupos'], 'jid'), array_column($cfg['grupos'], 'jid'))));
        AppSetting::put(GruposConfig::CHAVE, $cfg, $request->user()->id);
        AuditLog::record('whatsapp.grupos', 'Alterou equipe e grupos do WhatsApp ('.count($cfg['equipe']).' número(s) da equipe, '.count($cfg['grupos']).' grupo(s))');

        return redirect()->route('settings.whatsapp-grupos')->with('status', 'Equipe e grupos salvos.');
    }

    /** Aviso de grupo novo: ativar como grupo de cliente ou ignorar. */
    public function novo(Request $request): RedirectResponse
    {
        $d = $request->validate(['jid' => ['required', 'string', 'max:40'], 'acao' => ['required', 'in:ativar,ignorar']]);
        $grupo = GruposNovos::pendente($d['jid']);
        if ($grupo === null) {
            return back()->withErrors(['grupos' => 'Esse grupo já foi tratado ou não está mais na lista.']);
        }
        $nome = $grupo['nome'] ?: $grupo['jid'];
        if ($d['acao'] === 'ativar') {
            GruposNovos::ativar($grupo, $request->user()->id);
            AuditLog::record('whatsapp.grupos', "Ativou o grupo de cliente \"{$nome}\"");

            return back()->with('status', "Grupo {$nome} ativado. As próximas mensagens já entram no portal.");
        }
        GruposNovos::ignorar([$grupo['jid']]);
        AuditLog::record('whatsapp.grupos', "Ignorou o grupo \"{$nome}\"");

        return back()->with('status', "Grupo {$nome} ignorado.");
    }

    /** Salva horários, dias, grupo e texto do lembrete automático. */
    public function lembrete(Request $request): RedirectResponse
    {
        $request->merge(['horarios' => array_values(array_filter((array) $request->input('horarios', [])))]);
        $d = $request->validate([
            'ligado' => ['nullable', 'boolean'],
            'jid' => ['nullable', 'string', 'max:32'],
            'horarios' => ['required', 'array', 'max:3'],
            'horarios.*' => ['date_format:H:i'],
            'dias' => ['required', 'array'],
            'dias.*' => ['integer', 'between:1,7'],
            'texto' => ['required', 'string', 'max:1000'],
            'resumo' => ['nullable', 'boolean'],
        ], [
            'horarios.required' => 'Informe pelo menos um horário.',
            'dias.required' => 'Marque pelo menos um dia.',
            'texto.required' => 'Escreva a mensagem do lembrete.',
        ]);
        $jid = (string) ($d['jid'] ?? '');
        if ($jid !== '' && (GruposConfig::grupo($jid)['tipo'] ?? '') !== 'interno') {
            return back()->withInput()->withErrors(['jid' => 'O lembrete só pode ir para um grupo interno já salvo.']);
        }

        $cfg = [
            'ligado' => $request->boolean('ligado'),
            'jid' => $jid,
            'horarios' => collect($d['horarios'])->unique()->sort()->values()->all(),
            'dias' => array_values(array_unique(array_map('intval', $d['dias']))),
            'texto' => trim(str_replace("\r\n", "\n", $d['texto'])),
            'resumo' => $request->boolean('resumo'),
        ];
        AppSetting::put(Lembrete::CHAVE, $cfg, $request->user()->id);
        AuditLog::record('whatsapp.lembrete', 'Alterou o lembrete do WhatsApp ('.($cfg['ligado'] ? 'ligado' : 'desligado').', '.implode(' e ', $cfg['horarios']).')');

        return redirect()->route('settings.whatsapp-grupos')->with('status', 'Lembrete salvo.');
    }

    public function enviarLembrete(Lembrete $lembrete): RedirectResponse
    {
        $grupo = Lembrete::grupo();
        if ($grupo === null || ! config('whatsapp.connected')) {
            return back()->withErrors(['lembrete' => $grupo ? 'O WhatsApp não está conectado.' : 'Cadastre um grupo interno primeiro.']);
        }
        try {
            $lembrete->enviar($grupo, $lembrete->mensagem(), 'manual');
        } catch (\Throwable $e) {
            report($e);

            return back()->withErrors(['lembrete' => 'O WhatsApp não aceitou o envio. Confira a conexão em WhatsApp > Conexão.']);
        }

        return redirect()->route('settings.whatsapp-grupos')->with('status', "Lembrete enviado ao grupo {$grupo['nome']}.");
    }
}
