<?php

namespace App\Http\Controllers;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Services\Whatsapp\AssistenteConfig;
use App\Services\Whatsapp\Triagem;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Configurações > Assistente do WhatsApp (só gestor). */
class AssistenteController extends Controller
{
    public function edit(Triagem $triagem): View
    {
        $salvo = AppSetting::where('key', AssistenteConfig::CHAVE)->with([])->first();

        return view('settings.assistente', [
            'cfg' => $cfg = AssistenteConfig::atual(),
            'consumo' => \App\Services\Whatsapp\ConsumoIa::resumo($cfg),
            'chaveNoEnv' => (string) config('whatsapp.triagem.api_key') !== '',
            'temChave' => AssistenteConfig::chaveApi() !== '',
            'modelo' => config('whatsapp.triagem.modelo'),
            'alteradoEm' => $salvo?->updated_at,
            'alteradoPor' => $salvo?->updated_by ? \App\Models\User::find($salvo->updated_by)?->name : null,
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        $cfg = $this->validar($request);
        $antes = AssistenteConfig::atual();
        AppSetting::put(AssistenteConfig::CHAVE, $cfg, $request->user()->id);

        $mudou = collect($cfg)->filter(fn ($v, $k) => ($antes[$k] ?? null) != $v)->keys()->implode(', ');
        AuditLog::record('whatsapp.assistente', 'Alterou as condições do assistente do WhatsApp'.($mudou ? " ({$mudou})" : ''));

        return redirect()->route('settings.assistente')->with('status', 'Condições do assistente salvas.');
    }

    /** Guarda (criptografada) a chave da Anthropic colada na tela. Nunca é exibida de volta. */
    public function chave(Request $request): RedirectResponse
    {
        $d = $request->validate(['chave' => ['nullable', 'string', 'max:300', 'regex:/^sk-ant-[A-Za-z0-9_\-]+$/']],
            ['chave.regex' => 'A chave da Anthropic começa com sk-ant-.']);
        $nova = trim((string) ($d['chave'] ?? ''));
        AppSetting::put(AssistenteConfig::CHAVE_API, $nova === '' ? '' : \Illuminate\Support\Facades\Crypt::encryptString($nova), $request->user()->id);
        AuditLog::record('whatsapp.assistente', $nova === '' ? 'Removeu a chave da Anthropic' : 'Trocou a chave da Anthropic');

        return redirect()->route('settings.assistente')->with('status', $nova === '' ? 'Chave removida.' : 'Chave da Anthropic salva.');
    }

    /** Testa as condições do formulário (mesmo sem salvar) numa conversa colada. Não grava nada. */
    public function simular(Request $request, Triagem $triagem): JsonResponse
    {
        $cfg = $this->validar($request);
        $request->validate(['conversa' => ['required', 'string', 'max:4000']]);
        if (AssistenteConfig::chaveApi() === '') {
            return response()->json(['erro' => 'Falta a chave da Anthropic no .env.'], 422);
        }

        // Cada linha: "Cliente: ..." ou "Equipe: ..." (sem prefixo = cliente).
        $linhas = collect(preg_split('/\r?\n/', (string) $request->input('conversa')))->map('trim')->filter()
            ->map(function ($l) {
                if (preg_match('/^(cliente|equipe|fourline|t[eé]cnico)\s*:\s*(.*)$/iu', $l, $m)) {
                    return ['quem' => strtolower($m[1]) === 'cliente' ? 'cliente' : 'equipe', 'texto' => $m[2]];
                }

                return ['quem' => 'cliente', 'texto' => $l];
            })->values()->all();

        $r = $triagem->consultar($linhas, $cfg);

        return $r ? response()->json($r) : response()->json(['erro' => 'Não foi possível consultar o assistente agora.'], 502);
    }

    private function validar(Request $request): array
    {
        $d = $request->validate([
            'ligado' => ['nullable', 'boolean'],
            'confianca' => ['required', 'integer', 'between:50,100'],
            'regras' => ['nullable', 'string', 'max:3000'],
            'ignorar' => ['nullable', 'string', 'max:1000'],
            'so_horario' => ['nullable', 'boolean'],
            'hora_inicio' => ['required', 'date_format:H:i'],
            'hora_fim' => ['required', 'date_format:H:i', 'after:hora_inicio'],
            'dias' => ['nullable', 'array'],
            'dias.*' => ['integer', 'between:1,7'],
            'auto_abrir' => ['required', 'in:nunca,fora_expediente,sempre'],
            'auto_so_vinculados' => ['nullable', 'boolean'],
            'espera_min' => ['required', 'integer', 'between:0,240'],
            'credito_usd' => ['nullable', 'numeric', 'between:0,100000'],
            'credito_desde' => ['nullable', 'date_format:Y-m-d'],
            'alerta_usd' => ['nullable', 'numeric', 'between:0,10000'],
            'cotacao' => ['nullable', 'numeric', 'between:1,50'],
        ], [], ['espera_min' => 'tempo de espera', 'auto_abrir' => 'abertura automática', 'hora_fim' => 'fim do horário', 'confianca' => 'certeza mínima', 'credito_usd' => 'crédito', 'cotacao' => 'cotação']);

        return [
            'ligado' => $request->boolean('ligado'),
            'confianca' => (int) $d['confianca'],
            'regras' => trim((string) ($d['regras'] ?? '')),
            'ignorar' => trim((string) ($d['ignorar'] ?? '')),
            'so_horario' => $request->boolean('so_horario'),
            'hora_inicio' => $d['hora_inicio'],
            'hora_fim' => $d['hora_fim'],
            'dias' => array_values(array_map('intval', $d['dias'] ?? [])),
            'auto_abrir' => $d['auto_abrir'],
            'auto_so_vinculados' => $request->boolean('auto_so_vinculados'),
            'espera_min' => (int) $d['espera_min'],
            'credito_usd' => round((float) ($d['credito_usd'] ?? 0), 2),
            'credito_desde' => $d['credito_desde'] ?? null,
            'alerta_usd' => round((float) ($d['alerta_usd'] ?? 1), 2),
            'cotacao' => round((float) ($d['cotacao'] ?? 5.5), 2),
        ];
    }
}
