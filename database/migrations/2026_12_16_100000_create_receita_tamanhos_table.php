<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Só acrescenta: uma coluna nullable em receitas e uma tabela nova.
 * Fichas antigas ficam sem peso e produzem exatamente como antes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('receitas', function (Blueprint $table) {
            // gramas de massa em cada unidade do rendimento (ex.: cookie de 60 g)
            $table->decimal('peso_unidade', 12, 3)->nullable();
        });

        // mesma massa, outro tamanho: parte da fornada sai como outro produto
        Schema::create('receita_tamanhos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('receita_id')->constrained('receitas')->cascadeOnDelete();
            $table->foreignId('produto_id')->constrained('produtos')->restrictOnDelete();
            // gramas de massa em cada unidade deste tamanho
            $table->decimal('peso', 12, 3);
            // recheio opcional deste tamanho, na unidade_base do insumo, por unidade
            $table->foreignId('insumo_id')->nullable()->constrained('insumos')->restrictOnDelete();
            $table->decimal('quantidade_recheio', 12, 3)->nullable();
            $table->timestamps();

            $table->unique(['receita_id', 'produto_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('receita_tamanhos');

        Schema::table('receitas', function (Blueprint $table) {
            $table->dropColumn('peso_unidade');
        });
    }
};
