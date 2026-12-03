<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Models\WhatsappConversation;
use App\Services\Whatsapp\AssistenteConfig;
use App\Services\Whatsapp\Triagem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Configurações > Assistente do WhatsApp: acesso, salvar condições e efeito na triagem (sem chamar a API). */
class AssistenteConfigTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.connected' => false, 'whatsapp.triagem.api_key' => 'teste', 'whatsapp.triagem.modo' => 'sugerir']);
    }

    private function dados(array $extra = []): array
    {
        return array_merge(['ligado' => '1', 'confianca' => 90, 'regras' => "Caixa parado é urgente.\n- Impressora vai para Hardware.",
            'ignorar' => 'orçamento, boleto', 'so_horario' => '1', 'hora_inicio' => '08:00', 'hora_fim' => '18:00', 'dias' => [1, 2, 3, 4, 5],
            'auto_abrir' => 'nunca', 'auto_so_vinculados' => '1', 'espera_min' => 2], $extra);
    }

    public function test_so_gestor_acessa_e_salva_com_auditoria(): void
    {
        $tec = User::factory()->create(['role' => UserRole::Tecnico]);
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);

        $this->actingAs($tec)->get('/configuracoes/assistente')->assertForbidden();
        $this->actingAs($gestor)->get('/configuracoes/assistente')->assertOk()->assertSee('Regras da FOURLINE');

        $this->actingAs($gestor)->put('/configuracoes/assistente', $this->dados())->assertRedirect('/configuracoes/assistente');
        $cfg = AssistenteConfig::atual();
        $this->assertSame(90, $cfg['confianca']);
        $this->assertSame(['Caixa parado é urgente.', 'Impressora vai para Hardware.'], AssistenteConfig::regras($cfg));
        $this->assertSame(['orçamento', 'boleto'], AssistenteConfig::palavrasIgnorar($cfg));
        $this->assertTrue(AuditLog::where('action', 'whatsapp.assistente')->exists());

        $this->actingAs($gestor)->get('/configuracoes')->assertSee('Assistente do WhatsApp')->assertSee('Certeza mínima 90%');
    }

    public function test_condicoes_mudam_o_comportamento(): void
    {
        $gestor = User::factory()->create(['role' => UserRole::Gestor]);
        $this->actingAs($gestor)->put('/configuracoes/assistente', $this->dados(['ligado' => '0']));
        $t = app(Triagem::class);
        $this->assertFalse($t->ligada());

        // palavras ignoradas: resolvidas pelo filtro grátis
        $cfg = AssistenteConfig::atual();
        $r = $t->consultar([['quem' => 'cliente', 'texto' => 'Bom dia'], ['quem' => 'cliente', 'texto' => 'Pode mandar o boleto de novembro?']], $cfg);
        $this->assertSame('regras', $r['fonte']);
        $this->assertFalse($r['precisa_chamado']);

        // horário: segunda 10h dentro, domingo fora, 19h fora
        $this->assertTrue(AssistenteConfig::dentroDoHorario($cfg, new \DateTime('2026-12-07 10:00')));
        $this->assertFalse(AssistenteConfig::dentroDoHorario($cfg, new \DateTime('2026-12-06 10:00')));
        $this->assertFalse(AssistenteConfig::dentroDoHorario($cfg, new \DateTime('2026-12-07 19:00')));

        // validação: fim antes do início
        $this->actingAs($gestor)->put('/configuracoes/assistente', $this->dados(['hora_fim' => '07:00']))->assertSessionHasErrors('hora_fim');
    }

    public function test_chamado_leva_nome_ou_numero_do_contato(): void
    {
        $u = User::factory()->create(['role' => UserRole::Tecnico]);
        $sem = WhatsappConversation::create(['phone' => '5561991623612', 'status' => 'aguardando', 'last_message_at' => now()]);
        $com = WhatsappConversation::create(['phone' => '5561999990000', 'contact_name' => 'Ana Loja 12', 'status' => 'aguardando', 'last_message_at' => now()]);

        $loc = urldecode((string) $this->actingAs($u)->get("/whatsapp/{$sem->id}/abrir-chamado")->headers->get('Location'));
        $this->assertStringContainsString('Recebido pelo WhatsApp de +55 (61) 99162-3612', $loc);

        $loc = urldecode((string) $this->actingAs($u)->get("/whatsapp/{$com->id}/abrir-chamado")->headers->get('Location'));
        $this->assertStringContainsString('Recebido pelo WhatsApp de Ana Loja 12 (+55 (61) 99999-0000)', $loc);
    }
}
