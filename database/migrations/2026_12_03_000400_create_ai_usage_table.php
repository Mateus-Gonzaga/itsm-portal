<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Consumo da IA contado pelo próprio portal (a Anthropic não expõe o saldo por API).
        Schema::create('ai_usage', function (Blueprint $t) {
            $t->id();
            $t->string('origem', 40);              // analise | simulacao
            $t->string('fonte', 10)->default('ia'); // ia | regras (filtro grátis, custo zero)
            $t->string('modelo', 60)->nullable();
            $t->unsignedInteger('input_tokens')->default(0);
            $t->unsignedInteger('output_tokens')->default(0);
            $t->decimal('custo_usd', 12, 6)->default(0);
            $t->timestamp('created_at')->useCurrent()->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage');
    }
};
