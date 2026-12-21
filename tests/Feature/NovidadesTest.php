<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Pop-up de novidades: cada perfil só vê o que usa. */
class NovidadesTest extends TestCase
{
    use RefreshDatabase;

    public function test_itens_por_perfil_e_ids_ineditos(): void
    {
        $ids = array_column(config('novidades'), 'id');
        $this->assertSame($ids, array_unique($ids));
        $titulo = config('novidades.0.titulo');
        $itens = collect(config('novidades.0.itens'));

        foreach (UserRole::cases() as $papel) {
            $r = $this->actingAs(User::factory()->create(['role' => $papel, 'glpi_id' => 21]))->get('/tickets')->assertOk()->assertSee($titulo);
            foreach ($itens as $i) {
                empty($i['perfis']) || in_array($papel->value, $i['perfis'], true) ? $r->assertSee($i['texto']) : $r->assertDontSee($i['texto']);
            }
        }
    }
}
