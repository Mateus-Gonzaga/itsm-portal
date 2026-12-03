<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use App\Models\WhatsappConversation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** CRM do WhatsApp (sem conexão): acesso, resposta gravada localmente, nota interna e assumir/devolver. */
class WhatsappCrmTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.connected' => false]); // estes testes cobrem o modo sem envio
    }

    private function conversa(array $extra = []): WhatsappConversation
    {
        return WhatsappConversation::create(array_merge([
            'phone' => '5561999990000', 'contact_name' => 'Cliente Teste', 'status' => 'aguardando',
            'unread' => 2, 'last_message_at' => now(),
        ], $extra));
    }

    public function test_equipe_ve_a_tela_e_cliente_nao(): void
    {
        $c = $this->conversa();
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);
        $cliente = User::factory()->create(['role' => UserRole::Cliente]);

        $this->actingAs($gestor)->get('/whatsapp?c='.$c->id)->assertOk()->assertSee('Cliente Teste');
        $this->assertSame(0, $c->fresh()->unread);
        $this->actingAs($cliente)->get('/whatsapp')->assertForbidden();
    }

    public function test_resposta_da_equipe_fica_gravada_e_assume_a_conversa(): void
    {
        $c = $this->conversa();
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($gestor)->post('/whatsapp/'.$c->id.'/enviar', ['body' => 'Olá, já estamos vendo.'])->assertRedirect();

        $c->refresh();
        $this->assertSame('equipe', $c->status);
        $this->assertSame($gestor->id, $c->assigned_user_id);
        $msg = $c->messages()->where('author', 'equipe')->first();
        $this->assertSame('local', $msg->delivery); // sem conexão: não enviada
    }

    public function test_aba_contatos_lista_filtra_e_edita(): void
    {
        $c = $this->conversa(['contact_name' => 'Fulano da Loja']);
        $this->conversa(['phone' => '5561988887777', 'contact_name' => 'Outro', 'glpi_user_id' => 7, 'glpi_user_name' => 'Cliente Sete']);
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($gestor)->get('/whatsapp/contatos')->assertOk()->assertSee('Fulano da Loja')->assertSee('Cliente Sete');
        $this->actingAs($gestor)->get('/whatsapp/contatos?v=nao')->assertOk()->assertSee('Fulano da Loja')->assertDontSee('Cliente Sete');

        $this->actingAs($gestor)->put('/whatsapp/contatos/'.$c->id, ['contact_name' => 'Ana Gerente', 'glpi_user_id' => ''])
            ->assertRedirect();
        $this->assertSame('Ana Gerente', $c->fresh()->contact_name);
        $this->assertNull($c->fresh()->glpi_user_id);

        $cliente = User::factory()->create(['role' => UserRole::Cliente]);
        $this->actingAs($cliente)->get('/whatsapp/contatos')->assertForbidden();
    }

    public function test_nota_interna_e_devolver_ao_assistente(): void
    {
        $c = $this->conversa(['status' => 'equipe']);
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($gestor)->post('/whatsapp/'.$c->id.'/nota', ['body' => 'Cliente VIP'])->assertRedirect();
        $this->assertSame('int', $c->messages()->where('author', 'nota')->first()->direction);

        $this->actingAs($gestor)->post('/whatsapp/'.$c->id.'/devolver')->assertRedirect();
        $this->assertSame('aguardando', $c->fresh()->status); // volta para a fila
        $this->assertNull($c->fresh()->assigned_user_id);
    }
}
