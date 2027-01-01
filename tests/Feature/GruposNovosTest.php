<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Whatsapp\GruposConfig;
use App\Services\Whatsapp\GruposNovos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Aviso de grupo novo (ativar/ignorar) e números da equipe pelo terminal. */
class GruposNovosTest extends TestCase
{
    use RefreshDatabase;

    private string $interno = '120363000000000002@g.us';

    private string $drogaria = '120363000000000003@g.us';

    private string $familia = '120363000000000004@g.us';

    protected function setUp(): void
    {
        parent::setUp();
        config(['whatsapp.connected' => true, 'whatsapp.evolution.url' => 'http://evolution:8080', 'whatsapp.evolution.api_key' => 'k']);
        AppSetting::put(GruposConfig::CHAVE, ['equipe' => ['6194583192'], 'nomes' => ['6194583192' => 'João Fourline', '6191006014' => 'Halley Santos'],
            'grupos' => [['jid' => $this->interno, 'nome' => 'Demandas', 'tipo' => 'interno', 'remetentes' => ['6191006014']]]]);
        Http::fake([
            '*/instance/connectionState/*' => Http::response(['instance' => ['state' => 'open']]),
            '*/group/fetchAllGroups/*' => Http::response([
                ['id' => $this->interno, 'subject' => 'Demandas'],
                ['id' => $this->drogaria, 'subject' => 'TI Drogaria X'],
                ['id' => $this->familia, 'subject' => 'Churrasco'],
            ]),
        ]);
    }

    public function test_avisa_ativa_e_ignora(): void
    {
        $this->artisan('whatsapp:grupos')->expectsOutputToContain('TI Drogaria X')->assertSuccessful();
        $this->assertCount(2, GruposNovos::pendentes());

        $tec = User::factory()->create(['role' => UserRole::Tecnico]);
        $this->actingAs($tec)->get('/whatsapp')->assertOk()->assertDontSee('grupos novos encontrados');
        $this->post('/configuracoes/whatsapp-grupos/novo', ['jid' => $this->drogaria, 'acao' => 'ativar'])->assertForbidden();

        $g = User::factory()->create(['role' => UserRole::Gestor]);
        $this->actingAs($g)->get('/whatsapp')->assertOk()->assertSee('2 grupos novos encontrados')->assertSee('TI Drogaria X');
        $this->get('/configuracoes/whatsapp-grupos')->assertOk()->assertSee('2 grupos novos encontrados');

        $this->post('/configuracoes/whatsapp-grupos/novo', ['jid' => $this->drogaria, 'acao' => 'ativar'])->assertSessionHasNoErrors();
        $this->post('/configuracoes/whatsapp-grupos/novo', ['jid' => $this->familia, 'acao' => 'ignorar'])->assertSessionHasNoErrors();
        $this->post('/configuracoes/whatsapp-grupos/novo', ['jid' => '999@g.us', 'acao' => 'ativar'])->assertSessionHasErrors('grupos');

        $this->assertSame([], GruposNovos::pendentes());
        $cfg = GruposConfig::atual();
        $this->assertSame(['interno', 'cliente'], array_column($cfg['grupos'], 'tipo'));
        $this->assertSame(['6194583192'], $cfg['equipe']);
        $this->assertSame('Halley Santos', GruposConfig::nome('556191006014', $cfg));
    }

    public function test_grupo_removido_na_tela_nao_volta_como_novo(): void
    {
        $this->artisan('whatsapp:grupos');
        GruposNovos::ativar(GruposNovos::pendente($this->drogaria));
        $g = User::factory()->create(['role' => UserRole::Gestor]);
        $this->actingAs($g)->put('/configuracoes/whatsapp-grupos', ['equipe' => '', 'grupos' => []])->assertSessionHasNoErrors();
        $this->assertSame([$this->familia], array_column(GruposNovos::pendentes(), 'jid'));
    }

    public function test_inclui_numero_da_equipe_pelo_terminal_sem_duplicar(): void
    {
        $this->artisan('whatsapp:equipe', ['numero' => '6182252737', 'nome' => ['four', 'line', 'connect']])->assertSuccessful();
        $this->artisan('whatsapp:equipe', ['numero' => '61982252737', 'nome' => ['four', 'line', 'connect']])->assertSuccessful();
        $cfg = GruposConfig::atual();
        $this->assertSame(['6194583192', '6182252737'], $cfg['equipe']);
        $this->assertSame("6194583192 João Fourline\n6182252737 Four Line Connect", GruposConfig::texto($cfg['equipe'], $cfg));
        $this->assertCount(1, $cfg['grupos']);
    }

    public function test_ativa_todos_pelo_terminal_sem_mexer_nos_ja_cadastrados(): void
    {
        $interno = ['jid' => '555@g.us', 'nome' => 'Demandas', 'tipo' => 'interno', 'remetentes' => ['6191006014']];
        \App\Models\AppSetting::put(GruposConfig::CHAVE, ['equipe' => ['61991623612'], 'grupos' => [$interno], 'nomes' => []]);
        $this->artisan('whatsapp:grupos', ['--ativar' => true])->expectsOutputToContain('Ativado: TI Drogaria X')->assertSuccessful();

        $cfg = GruposConfig::atual();
        $this->assertSame([], GruposNovos::pendentes());
        $this->assertSame($interno, $cfg['grupos'][0]);
        $this->assertSame(['61991623612'], $cfg['equipe']);
        $this->assertSame('cliente', GruposConfig::grupo($this->drogaria)['tipo']);

        $n = count($cfg['grupos']);
        $this->artisan('whatsapp:grupos', ['--ativar' => true])->assertSuccessful();
        $this->assertCount($n, GruposConfig::atual()['grupos']);
    }
}
