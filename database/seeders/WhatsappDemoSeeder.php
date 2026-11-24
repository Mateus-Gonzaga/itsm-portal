<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Repositories\Glpi\GlpiDirectoryRepositoryInterface;
use Illuminate\Database\Seeder;

/**
 * Conversas de DEMONSTRAÇÃO para ver o CRM do WhatsApp sem conexão.
 * Só para ambiente local: php artisan db:seed --class=WhatsappDemoSeeder
 * (apaga e recria apenas as conversas de demonstração, números 5561900000xxx).
 */
class WhatsappDemoSeeder extends Seeder
{
    public function run(GlpiDirectoryRepositoryInterface $dir): void
    {
        if (app()->isProduction()) {
            $this->command?->warn('Seeder de demonstração não roda em produção.');

            return;
        }

        WhatsappConversation::where('phone', 'like', '5561900000%')->delete();

        // Clientes reais do GLPI local para vincular (se houver).
        try {
            $clientes = $dir->users()
                ->reject(fn (array $u) => UserRole::fromGlpiProfile((string) ($u['profile'] ?? ''))->isStaff())
                ->values();
        } catch (\Throwable) {
            $clientes = collect();
        }
        $cli = fn (int $i) => $clientes->get($i);
        $tecnico = User::query()->orderBy('id')->first();

        $conversas = [
            [
                'phone' => '5561900000101', 'contact_name' => 'Ana - Farmácia', 'cliente' => $cli(0),
                'status' => 'aguardando', 'unread' => 2, 'handoff' => 'Cliente relata caixa parado e pediu para falar com um técnico.',
                'msgs' => [
                    [-40, 'in', 'cliente', 'Bom dia! O caixa 2 parou de imprimir o cupom.'],
                    [-39, 'out', 'assistente', "Bom dia, Ana! Sinto muito pelo transtorno. A impressora está ligada e com papel? Aparece alguma luz piscando?"],
                    [-35, 'in', 'cliente', 'Está ligada, a luz vermelha fica piscando.', 'image'],
                    [-34, 'out', 'assistente', "Obrigado pela foto. Abri o chamado #241 para a equipe verificar a impressora do caixa 2.", null, ['ticket' => 241]],
                    [-12, 'in', 'cliente', 'O caixa está parado e a fila está grande, consegue alguém agora?'],
                    [-11, 'out', 'assistente', 'Entendi a urgência. Vou chamar um técnico da equipe para falar com você agora mesmo.'],
                ],
            ],
            [
                'phone' => '5561900000102', 'contact_name' => 'Carlos', 'cliente' => $cli(1),
                'status' => 'assistente', 'unread' => 0,
                'msgs' => [
                    [-180, 'in', 'cliente', 'Oi, como está o chamado da internet da loja?'],
                    [-179, 'out', 'assistente', "Olá, Carlos! O chamado #237 (internet lenta) está em andamento com o técnico João. Assim que houver novidade, você recebe aqui."],
                    [-178, 'in', 'cliente', 'Perfeito, obrigado!'],
                ],
            ],
            [
                'phone' => '5561900000103', 'contact_name' => 'Marcos Silva', 'cliente' => null,
                'status' => 'aguardando', 'unread' => 1, 'handoff' => 'Número não cadastrado; não foi possível identificar a loja.',
                'msgs' => [
                    [-25, 'in', 'cliente', 'Boa tarde, sou o novo gerente da loja do Guará. Preciso de acesso ao sistema.'],
                    [-24, 'out', 'assistente', 'Boa tarde, Marcos! Não encontrei este número no cadastro. Vou passar para a equipe confirmar seus dados e liberar o acesso.'],
                ],
            ],
            [
                'phone' => '5561900000104', 'contact_name' => 'Juliana', 'cliente' => $cli(2),
                'status' => 'equipe', 'unread' => 0, 'tecnico' => true,
                'msgs' => [
                    [-300, 'in', 'cliente', 'O computador do balcão não liga.'],
                    [-299, 'out', 'assistente', 'Abri o chamado #239 e já passei para a equipe.', null, ['ticket' => 239]],
                    [-280, 'int', 'sistema', 'Técnico assumiu a conversa.'],
                    [-279, 'out', 'equipe', 'Oi Juliana, aqui é da equipe FOURLINE. Consegue verificar se o cabo de energia está bem encaixado na fonte?'],
                    [-270, 'in', 'cliente', 'Estava solto! Ligou agora. Obrigada!'],
                    [-268, 'int', 'nota', 'Cabo de energia solto. Orientar a loja a não usar a régua embaixo do balcão.'],
                ],
            ],
            [
                'phone' => '5561900000105', 'contact_name' => 'Patrícia', 'cliente' => $cli(3),
                'status' => 'encerrada', 'unread' => 0,
                'msgs' => [
                    [-2880, 'in', 'cliente', 'Vocês atendem sábado?'],
                    [-2879, 'out', 'assistente', 'Olá, Patrícia! O atendimento da equipe é de segunda a sexta, das 8h às 18h. Fora desse horário eu registro o chamado e a equipe responde no próximo dia útil.'],
                    [-2870, 'int', 'sistema', 'Conversa encerrada.'],
                ],
            ],
        ];

        foreach ($conversas as $c) {
            $ultimo = now()->addMinutes(max(array_map(fn ($m) => $m[0], $c['msgs'])));
            $conv = WhatsappConversation::create([
                'phone' => $c['phone'],
                'contact_name' => $c['contact_name'],
                'glpi_user_id' => $c['cliente']['id'] ?? null,
                'glpi_user_name' => $c['cliente']['name'] ?? null,
                'glpi_entity' => $c['cliente']['entity'] ?? null,
                'status' => $c['status'],
                'assigned_user_id' => ! empty($c['tecnico']) ? $tecnico?->id : null,
                'handoff_reason' => $c['handoff'] ?? null,
                'unread' => $c['unread'],
                'last_message_at' => $ultimo,
            ]);
            $conv->forceFill(['created_at' => now()->addMinutes($c['msgs'][0][0])])->save();

            foreach ($c['msgs'] as $m) {
                [$min, $dir2, $autor, $texto] = $m;
                $msg = WhatsappMessage::create([
                    'whatsapp_conversation_id' => $conv->id,
                    'direction' => $dir2,
                    'author' => $autor,
                    'user_id' => in_array($autor, ['equipe', 'nota'], true) ? $tecnico?->id : null,
                    'body' => $texto,
                    'media_type' => $m[4] ?? null,
                    'delivery' => $dir2 === 'out' ? 'lida' : 'local',
                    'meta' => $m[5] ?? null,
                ]);
                $msg->forceFill(['created_at' => now()->addMinutes($min), 'updated_at' => now()->addMinutes($min)])->save();
            }
        }

        $this->command?->info(count($conversas).' conversas de demonstração criadas.');
    }
}
