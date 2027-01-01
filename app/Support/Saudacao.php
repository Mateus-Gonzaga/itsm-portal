<?php

namespace App\Support;

/** Saudação de data especial (config/saudacao.php): só existe dentro do período. */
class Saudacao
{
    /** @return array{id: string, icone: string, titulo: string, texto: string}|null */
    public static function atual(): ?array
    {
        $s = (array) config('saudacao');
        $hoje = now()->toDateString();

        return ! empty($s['titulo']) && $hoje >= $s['de'] && $hoje <= $s['ate'] ? $s : null;
    }
}
