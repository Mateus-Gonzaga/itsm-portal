<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Models\WhatsappMessage;
use App\Services\Whatsapp\Triagem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Assistente de triagem: filtro de regras, sugestão na tela e chamado pré-preenchido (sem chamar a API). */
class WhatsappTriagemTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.connected' => false, 'whatsapp.triagem.api_key' => 'teste', 'whatsapp.triagem.modo' => 'sugerir']);
    }

    public function test_filtro_de_regras_descarta_conversa_trivial_sem_chamar_a_ia(): void
    {
        $t = app(Triagem::class);
        $this->assertTrue($t->trivial(['Oi', 'bom dia!', 'obrigado 🙏', 'ok']));
        $this->assertFalse($t->trivial(['bom dia', 'a impressora fiscal do caixa 2 parou']));

        $c = WhatsappConversation::create(['phone' => '5561999990000', 'status' => 'aguardando', 'last_message_at' => now()]);
        WhatsappMessage::create(['whatsapp_conversation_id' => $c->id, 'direction' => 'in', 'author' => 'cliente', 'body' => 'obrigado!']);

        $r = $t->analisar($c);
        $this->assertSame('regras', $r['fonte']);
        $this->assertFalse($r['sugerir']);
        $this->assertNotNull($c->fresh()->triagem_em);
        $this->assertFalse($t->pendente($c->fresh()));
    }

    public function test_sugestao_aparece_e_abre_chamado_preenchido(): void
    {
        $c = WhatsappConversation::create([
            'phone' => '5561999990000', 'status' => 'aguardando', 'glpi_user_id' => 7, 'last_message_at' => now(),
            'triagem' => ['precisa_chamado' => true, 'sugerir' => true, 'confianca' => 92, 'motivo' => 'Caixa parado.',
                'titulo' => 'Impressora fiscal do caixa 2 sem imprimir', 'descricao' => 'Loja 12, caixa 2.',
                'tipo' => 'incident', 'prioridade' => 'urgent', 'categoria_id' => 1],
            'triagem_em' => now(),
        ]);
        $u = User::factory()->create(['role' => UserRole::Tecnico]);

        $this->actingAs($u)->get('/whatsapp?c='.$c->id)->assertOk()
            ->assertSee('Assistente sugere abrir chamado')->assertSee('Impressora fiscal do caixa 2 sem imprimir');

        $loc = $this->actingAs($u)->get('/whatsapp/'.$c->id.'/abrir-chamado?sugestao=1')->assertRedirect()->headers->get('Location');
        $this->assertStringContainsString('prioridade=urgent', $loc);
        $this->assertStringContainsString('tipo=incident', $loc);
        $this->assertStringContainsString('categoria=1', $loc);
        $this->assertStringContainsString('solicitante=7', $loc);

        $this->actingAs($u)->post('/whatsapp/'.$c->id.'/sugestao/descartar')->assertRedirect();
        $this->assertFalse($c->fresh()->triagem['sugerir']);
        $this->actingAs($u)->get('/whatsapp?c='.$c->id)->assertDontSee('Assistente sugere abrir chamado');
    }

    public function test_sem_chave_a_triagem_fica_desligada(): void
    {
        config(['whatsapp.triagem.api_key' => '']);
        $this->assertFalse(app(Triagem::class)->ligada());
        $this->artisan('whatsapp:triagem')->assertSuccessful();
    }
}
