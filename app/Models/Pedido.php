<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Pedido extends Model
{
    protected $fillable = [
        'codigo_seguimiento',
        'cliente_id',
        'origen',
        'creado_por',
        'tipo_entrega',
        'direccion_entrega',
        'notas',
        'estado',
        'tasa_cambio',
        'subtotal_usd',
        'costo_delivery_usd',
        'total_usd',
        'total_bs',
        'cancelado_por',
        'cancelado_at',
        'motivo_cancelacion',
    ];

    protected function casts(): array
    {
        return [
            'tasa_cambio' => 'decimal:4',
            'subtotal_usd' => 'decimal:2',
            'costo_delivery_usd' => 'decimal:2',
            'total_usd' => 'decimal:2',
            'total_bs' => 'decimal:2',
            'cancelado_at' => 'datetime',
        ];
    }

    public function cliente(): BelongsTo
    {
        return $this->belongsTo(Cliente::class);
    }

    public function creadoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'creado_por');
    }

    public function canceladoPor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelado_por');
    }

    public function detalles(): HasMany
    {
        return $this->hasMany(DetallePedido::class);
    }

    public function pagos(): HasMany
    {
        return $this->hasMany(Pago::class);
    }
}