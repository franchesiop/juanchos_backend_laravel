<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pago extends Model
{
    protected $fillable = [
        'pedido_id',
        'metodo_pago_id',
        'monto_recibido',
        'monto_usd',
        'vuelto_monto',
        'vuelto_moneda',
        'vuelto_usd',
        'referencia',
        'emisor',
        'estado',
        'revisado_por',
        'revisado_at',
    ];

    protected function casts(): array
    {
        return [
            'monto_recibido' => 'decimal:2',
            'monto_usd' => 'decimal:2',
            'vuelto_monto' => 'decimal:2',
            'vuelto_usd' => 'decimal:2',
            'revisado_at' => 'datetime',
        ];
    }

    public function pedido(): BelongsTo
    {
        return $this->belongsTo(Pedido::class);
    }

    public function metodoPago(): BelongsTo
    {
        return $this->belongsTo(MetodoPago::class);
    }

    public function revisadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'revisado_por');
    }
}