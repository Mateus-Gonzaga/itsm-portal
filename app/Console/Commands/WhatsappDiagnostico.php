<?php

namespace App\Console\Commands;

use App\Models\AppSetting;
use App\Models\AuditLog;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\EvolutionClient;
use App\Services\Whatsapp\GruposConfig;
use App\Services\Whatsapp\Lembrete;
use App\Services\Whatsapp\Recebimento;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Por que uma mensagem de grupo não apareceu no portal? Não mostra o texto das mensagens. */
class WhatsappDiagnostico extends Command
{
    protected $signature = 'whatsapp:diagnostico {--recuperar : Reprocessa as mensagens de grupos cadastrados das últimas 24 h}';

    protected $description = 'Mostra conexão, grupos cadastrados e as últimas mensagens de grupo recebidas pela Evolution';

    public function handle(EvolutionClient $evolution, Recebimento $recebimento): int
    {
        $this->line('Envio ligado: '.(config('whatsapp.connected') ? 'sim' : 'NÃO').' | Conexão: '.$evolution->state());
        $cfg = GruposConfig::atual();
        foreach ($cfg['grupos'] as $g) {
            $this->line("Grupo: {$g['nome']} | {$g['tipo']} | autorizados: ".(implode(', ', $g['remetentes'] ?? []) ?: '-'));
        }
        if ($cfg['grupos'] === []) {
            $this->warn('Nenhum grupo cadastrado em Configurações > WhatsApp: equipe e grupos.');
        }

        // A Evolution guarda as mensagens no banco "evolution", no mesmo servidor do portal.
        $con = config('database.default');
        config(['database.connections.evolution' => ['database' => 'evolution', 'url' => null] + config("database.connections.{$con}")]);
        $hora = fn ($ts) => $ts ? Carbon::createFromTimestamp((int) $ts, config('app.timezone'))->format('d/m H:i') : 'nenhuma';
        foreach (['grupo' => 'like', 'privado' => 'not like'] as $tipo => $op) {
            foreach (['recebida' => 'false', 'enviada' => 'true'] as $sentido => $deMim) {
                $ts = DB::connection('evolution')->table('Message')->whereRaw("key->>'remoteJid' {$op} '%@g.us'")
                    ->whereRaw("key->>'fromMe' = '{$deMim}'")->max('messageTimestamp');
                $this->line("Última {$sentido} ({$tipo}): ".$hora($ts));
            }
        }
        $this->line('Lembretes enviados: '.(collect((array) AppSetting::get(Lembrete::ENVIADOS, []))->map(fn ($d, $h) => "{$h} em {$d}")->implode(', ') ?: 'nenhum'));
        $lb = Lembrete::config();
        $this->line('Lembrete: '.($lb['ligado'] ? 'ligado' : 'DESLIGADO').' | '.implode(', ', $lb['horarios']).' | dias (1=seg): '.implode(',', $lb['dias']).' | grupo: '.(Lembrete::grupo($lb)['nome'] ?? 'nenhum'));
        foreach (AuditLog::where('action', 'whatsapp.lembrete')->latest('id')->limit(4)->get() as $log) {
            $this->line('  '.$log->created_at->format('d/m H:i').' | '.($log->user_name ?: 'automático').' | '.$log->description);
        }
        $linhas = DB::connection('evolution')->table('Message')
            ->whereRaw("key->>'remoteJid' like '%@g.us'")
            ->where('messageTimestamp', '>=', now()->subDay()->getTimestamp())
            ->orderByDesc('messageTimestamp')->limit($this->option('recuperar') ? 200 : 8)->get();
        $this->line('Mensagens de grupo na Evolution (24 h): '.$linhas->count().($linhas->count() === 8 ? '+' : ''));

        $novas = 0;
        foreach ($linhas->reverse() as $l) {
            $key = json_decode($l->key, true);
            $grupo = GruposConfig::grupo((string) $key['remoteJid'], $cfg);
            $noPortal = WhatsappMessage::where('wa_message_id', $key['id'])->exists();
            if ($this->option('recuperar')) {
                if ($grupo && ! $noPortal) {
                    $recebimento->processar(['event' => 'messages.upsert', 'data' => [
                        'key' => $key, 'pushName' => $l->pushName, 'messageType' => $l->messageType,
                        'message' => json_decode($l->message, true), 'messageTimestamp' => $l->messageTimestamp,
                    ]]);
                    $novas += (int) WhatsappMessage::where('wa_message_id', $key['id'])->exists();
                }

                continue;
            }
            $this->line(Carbon::createFromTimestamp($l->messageTimestamp, config('app.timezone'))->format('d/m H:i').' | '
                .($grupo['nome'] ?? 'grupo não cadastrado').' | '.($l->pushName ?: '?').' | '
                .($key['participantAlt'] ?? $key['participant'] ?? ($key['fromMe'] ? 'FL' : '?')).' | no portal: '.($noPortal ? 'sim' : 'não'));
        }
        if ($this->option('recuperar')) {
            $this->info("{$novas} mensagem(ns) recuperada(s).");
        }

        return self::SUCCESS;
    }
}
