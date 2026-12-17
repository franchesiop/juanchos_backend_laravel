<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TasaMoneda extends Model
{
    protected $table = 'tasas_monedas';

    protected $fillable = [
        'fecha',
        'valor_bs',
        'fuente',
        'activa',
        'registrada_por',
    ];

    protected function casts(): array
    {
        return [
            'fecha' => 'date',
            'valor_bs' => 'decimal:4',
            'activa' => 'boolean',
        ];
    }

    public function registradaPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'registrada_por');
    }
}
