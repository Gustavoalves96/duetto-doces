<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mesma massa da ficha em outro peso (ex.: cookie de 30 g), saindo como outro
 * produto. Pode levar recheio próprio daquele tamanho.
 */
class ReceitaTamanho extends Model
{
    protected $table = 'receita_tamanhos';

    protected $fillable = ['receita_id', 'produto_id', 'peso', 'insumo_id', 'quantidade_recheio'];

    protected function casts(): array
    {
        return [
            'peso' => 'decimal:3',
            'quantidade_recheio' => 'decimal:3',
        ];
    }

    public function receita(): BelongsTo
    {
        return $this->belongsTo(Receita::class);
    }

    public function produto(): BelongsTo
    {
        return $this->belongsTo(Produto::class);
    }

    public function insumo(): BelongsTo
    {
        return $this->belongsTo(Insumo::class);
    }

    public function temRecheio(): bool
    {
        return $this->insumo_id !== null
            && $this->quantidade_recheio !== null
            && bccomp((string) $this->quantidade_recheio, '0', 3) === 1;
    }
}
