<?php

namespace Tests\Unit;

use App\Support\ClientName;
use PHPUnit\Framework\TestCase;

/** Relatórios de entidade saem com o nome da entidade (título do PDF / nome do CSV). */
class ClientNameArquivoTest extends TestCase
{
    public function test_nome_de_arquivo_da_entidade(): void
    {
        $this->assertSame('Drogacei - FL 08', ClientName::arquivo('Drogacei › FL 08'));
        $this->assertSame('ADAL', ClientName::arquivo('ADAL'));
        $this->assertSame('Loja A B', ClientName::arquivo('Loja A/B'));
        $this->assertSame('Drogaria São João', ClientName::arquivo('Drogaria S&atilde;o Jo&atilde;o'));
        $this->assertSame('Relatorio', ClientName::arquivo(''));
    }
}
