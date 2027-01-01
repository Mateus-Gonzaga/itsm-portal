<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Saudação no login e no portal só dentro do período. */
class SaudacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_aparece_no_periodo_e_some_depois(): void
    {
        config(['saudacao.de' => '2026-12-28', 'saudacao.ate' => '2027-01-10', 'saudacao.titulo' => 'Feliz 2027!']);
        $u = User::factory()->create(['role' => UserRole::Cliente, 'glpi_id' => 21]);

        $this->travelTo('2027-01-10 23:00:00');
        $this->get('/login')->assertOk()->assertSee('Feliz 2027!')->assertDontSee('Bem-vindo de volta!');
        $this->actingAs($u)->get('/tickets')->assertOk()->assertSee('Feliz 2027!');

        auth()->logout();
        $this->travelTo('2027-01-11 00:05:00');
        $this->get('/login')->assertOk()->assertDontSee('Feliz 2027!')->assertSee('Bem-vindo de volta!');
        $this->actingAs($u)->get('/tickets')->assertOk()->assertDontSee('Feliz 2027!');
    }
}
