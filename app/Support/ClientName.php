<?php

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Regra única de "qual é o cliente" de um chamado (Painel, Relatórios…):
 * a empresa = primeiro nível depois de CLIENTES ("Drogacei › FL 08" → "Drogacei").
 * Chamados presos na raiz/pasta CLIENTES viram "Sem cliente definido".
 */
final class ClientName
{
    public const SEM_CLIENTE = 'Sem cliente definido';

    public static function company(?string $entity): string
    {
        $name = trim(Str::before(html_entity_decode((string) $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8'), '›'));

        return in_array(mb_strtolower($name), ['', '—', 'entidade raiz', 'root entity', 'clientes'], true)
            ? self::SEM_CLIENTE
            : $name;
    }

    /**
     * Nome da entidade pronto para nome de arquivo (PDF/CSV):
     * "Drogacei › FL 08" → "Drogacei - FL 08", sem caracteres proibidos no Windows.
     */
    public static function arquivo(?string $entity, string $padrao = 'Relatorio'): string
    {
        $n = html_entity_decode((string) $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $n = str_replace(['›', '>'], ' - ', $n);
        $n = preg_replace('/[\\\\\/:*?"<>|\x00-\x1F]+/u', ' ', $n);
        $n = trim(preg_replace('/\s+/u', ' ', $n), " .-");

        return $n !== '' ? Str::limit($n, 120, '') : $padrao;
    }

    /** Filial/unidade ("Drogacei › FL 08" → "FL 08"); vazio se não houver. */
    public static function branch(?string $entity): string
    {
        $entity = html_entity_decode((string) $entity, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        return str_contains($entity, '›') ? trim(Str::after($entity, '›')) : '';
    }
}
