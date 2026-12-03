<?php

namespace App\Console\Commands;

use App\Models\WhatsappConversation;
use App\Services\Whatsapp\Avatar;
use Illuminate\Console\Command;

/**
 * Busca/atualiza as fotos de perfil do WhatsApp dos contatos.
 *   php artisan whatsapp:fotos           → só as vencidas (mais de 7 dias)
 *   php artisan whatsapp:fotos --todas   → força todas
 */
class WhatsappFotos extends Command
{
    protected $signature = 'whatsapp:fotos {--todas : Atualiza todas, mesmo as recentes}';

    protected $description = 'Atualiza as fotos de perfil do WhatsApp dos contatos';

    public function handle(Avatar $avatar): int
    {
        $com = 0;
        $total = 0;
        WhatsappConversation::orderByDesc('last_message_at')->each(function (WhatsappConversation $c) use ($avatar, &$com, &$total) {
            $avatar->atualizarSeVencida($c, (bool) $this->option('todas'));
            $total++;
            $com += $c->fresh()->avatar_path ? 1 : 0;
        });
        $this->info("{$total} contato(s) verificados; {$com} com foto.");

        return self::SUCCESS;
    }
}
