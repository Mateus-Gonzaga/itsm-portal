<?php

namespace Tests\Feature;

use App\Models\AppSetting;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\AssistenteConfig;
use App\Services\Whatsapp\AutoChamado;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Abertura automática: fora do expediente, só com sugestão, sem resposta da equipe e uma vez por atendimento. */
class AutoChamadoTest extends TestCase
{
    use RefreshDatabase;

    private array $sug = ['precisa_chamado' => true, 'sugerir' => true, 'confianca' => 95, 'motivo' => 'Caixa parado.',
        'titulo' => 'Caixa 3 sem TEF', 'descricao' => 'Loja Asa Norte.', 'tipo' => 'incident', 'prioridade' => 'urgent', 'categoria_id' => 0];

    private function conversa(): WhatsappConversation
    {
        $c = WhatsappConversation::create(['phone' => '5561991623612', 'contact_name' => 'Ana', 'glpi_user_id' => 5, 'glpi_user_name' => 'Ana', 'status' => 'aguardando', 'last_message_at' => now()]);
        WhatsappMessage::create(['whatsapp_conversation_id' => $c->id, 'direction' => 'in', 'author' => 'cliente', 'body' => 'O caixa 3 não passa cartão']);

        return $c;
    }

    public function test_regras_de_quando_abrir(): void
    {
        $cfg = array_merge(AssistenteConfig::padrao(), ['auto_abrir' => 'fora_expediente']);
        $a = app(AutoChamado::class);
        $c = $this->conversa();
        $segunda10h = new \DateTime('2026-12-07 10:00');
        $sabado = new \DateTime('2026-12-05 10:00');
        $segunda22h = new \DateTime('2026-12-07 22:00');

        $this->assertSame('dentro do expediente', $a->impedimento($c, $this->sug, $cfg, $segunda10h));
        $this->assertNull($a->impedimento($c, $this->sug, $cfg, $sabado));
        $this->assertNull($a->impedimento($c, $this->sug, $cfg, $segunda22h));
        $this->assertSame('sem sugestão de chamado', $a->impedimento($c, ['sugerir' => false] + $this->sug, $cfg, $sabado));
        $this->assertSame('abertura automática desligada', $a->impedimento($c, $this->sug, ['auto_abrir' => 'nunca'] + $cfg));
        $this->assertNull($a->impedimento($c, $this->sug, ['auto_abrir' => 'sempre'] + $cfg, $segunda10h));

        // contato não vinculado
        $c->update(['glpi_user_id' => null]);
        $this->assertSame('contato não vinculado a cliente', $a->impedimento($c->fresh(), $this->sug, $cfg, $sabado));
        $this->assertNull($a->impedimento($c->fresh(), $this->sug, ['auto_so_vinculados' => false] + $cfg, $sabado));

        // equipe já respondeu
        WhatsappMessage::create(['whatsapp_conversation_id' => $c->id, 'direction' => 'out', 'author' => 'equipe', 'body' => 'Verificando']);
        $this->assertSame('a equipe já respondeu', $a->impedimento($c->fresh(), $this->sug, ['auto_so_vinculados' => false] + $cfg, $sabado));
    }

    public function test_abre_uma_vez_e_libera_ao_encerrar(): void
    {
        $a = app(AutoChamado::class);
        $c = $this->conversa();
        $id = $a->abrir($c, $this->sug);

        $this->assertNotNull($id);
        $c = $c->fresh();
        $this->assertNotNull($c->auto_ticket_at);
        $this->assertSame($id, (int) $c->last_ticket_id);
        $this->assertTrue($c->messages()->where('author', 'sistema')->where('body', 'like', "%#{$id}%")->exists());
        $cfg = array_merge(AssistenteConfig::padrao(), ['auto_abrir' => 'sempre']);
        $this->assertSame('já abriu chamado neste atendimento', $a->impedimento($c, $this->sug, $cfg));

        $g = \App\Models\User::factory()->create(['role' => \App\Enums\UserRole::Gestor]);
        $this->actingAs($g)->post("/whatsapp/{$c->id}/encerrar");
        $this->assertNull($c->fresh()->auto_ticket_at);
    }
}
