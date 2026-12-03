<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AppSetting;
use App\Models\User;
use App\Services\Whatsapp\AssistenteConfig;
use App\Services\Whatsapp\ConsumoIa;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Saldo estimado da IA: conta tokens, desconta do crédito informado e avisa saldo baixo. */
class ConsumoIaTest extends TestCase
{
    use RefreshDatabase;

    public function test_custo_e_saldo_estimado(): void
    {
        // Haiku 5.5: US$ 0,10 / 0,50 por milhão
        $this->assertEqualsWithDelta(0.00035, ConsumoIa::custo('claude-haiku-5-5', 1000, 500), 1e-9);

        ConsumoIa::registrar('analise', 'ia', 'claude-haiku-5-5', 2_000_000, 1_000_000); // US$ 0,70
        ConsumoIa::registrar('analise', 'regras');

        AppSetting::put(AssistenteConfig::CHAVE, array_merge(AssistenteConfig::padrao(), ['credito_usd' => 1.5, 'alerta_usd' => 1.0]));
        $r = ConsumoIa::resumo(AssistenteConfig::atual());
        $this->assertEqualsWithDelta(0.80, $r['saldo'], 1e-6);
        $this->assertTrue($r['baixo']);
        $this->assertSame(1, $r['mes_ia']);
        $this->assertSame(1, $r['mes_regras']);
        $this->assertSame(1, $r['analises_restantes']);

        // recarga: conta a partir da nova data
        AppSetting::put(AssistenteConfig::CHAVE, array_merge(AssistenteConfig::atual(), ['credito_usd' => 10, 'credito_desde' => now()->addDay()->format('Y-m-d')]));
        $this->assertEqualsWithDelta(10.0, ConsumoIa::resumo(AssistenteConfig::atual())['saldo'], 1e-6);

        $g = User::factory()->create(['role' => UserRole::Gestor]);
        $this->actingAs($g)->get('/configuracoes/assistente')->assertOk()->assertSee('Saldo estimado')->assertSee('US$ 10,00');
    }
}
