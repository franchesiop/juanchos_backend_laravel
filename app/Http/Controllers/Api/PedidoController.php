<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use App\Models\Configuracion;
use App\Models\DetallePedido;
use App\Models\MetodoPago;
use App\Models\Pago;
use App\Models\Pedido;
use App\Models\Producto;
use App\Models\TasaMoneda;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PedidoController extends Controller
{
    private const TOLERANCIA_USD = 0.05;

    private const TRANSICIONES_PERMITIDAS = [
        'pendiente' => ['preparando', 'cancelado'],
        'preparando' => ['listo', 'en_camino', 'entregado', 'cancelado'],
        'listo' => ['en_camino', 'entregado', 'cancelado'],
        'en_camino' => ['entregado', 'cancelado'],
        'entregado' => [],
        'cancelado' => [],
    ];

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'estado' => ['nullable', 'in:pendiente,preparando,listo,en_camino,entregado,cancelado'],
            'origen' => ['nullable', 'in:web,caja'],
            'fecha' => ['nullable', 'date'],
            'buscar' => ['nullable', 'string', 'max:100'],
        ]);

        $query = Pedido::with(['cliente', 'detalles.producto', 'pagos.metodoPago', 'creadoPor', 'canceladoPor'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('estado')) {
            $query->where('estado', $request->string('estado')->toString());
        }

        if ($request->filled('origen')) {
            $query->where('origen', $request->string('origen')->toString());
        }

        if ($request->filled('fecha')) {
            $query->whereDate('created_at', $request->string('fecha')->toString());
        }

        if ($request->filled('buscar')) {
            $buscar = trim($request->string('buscar')->toString());
            $query->where(function ($q) use ($buscar) {
                $q->where('codigo_seguimiento', 'like', "%{$buscar}%")
                    ->orWhereHas('cliente', function ($cq) use ($buscar) {
                        $cq->where('nombre', 'like', "%{$buscar}%")
                            ->orWhere('apellido', 'like', "%{$buscar}%")
                            ->orWhere('telefono', 'like', "%{$buscar}%");
                    });
            });
        }

        $pedidos = $query->get()->map(fn (Pedido $p) => $this->formatearPedido($p))->values();

        return response()->json(['data' => $pedidos]);
    }

    public function show(Pedido $pedido): JsonResponse
    {
        $pedido->load(['cliente', 'detalles.producto', 'pagos.metodoPago', 'creadoPor', 'canceladoPor']);

        return response()->json(['data' => $this->formatearPedido($pedido)]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cliente_id' => ['nullable', 'integer', 'exists:clientes,id'],
            'cliente' => ['required_without:cliente_id', 'array'],
            'cliente.nombre' => ['required_without:cliente_id', 'string', 'max:150'],
            'cliente.apellido' => ['nullable', 'string', 'max:150'],
            'cliente.telefono' => ['required_without:cliente_id', 'string', 'max:25'],
            'cliente.direccion' => ['nullable', 'string', 'max:1000'],
            'tipo_entrega' => ['required', 'in:retiro,delivery'],
            'direccion_entrega' => ['nullable', 'string', 'max:1000'],
            'notas' => ['nullable', 'string', 'max:1000'],
            'pago' => ['required', 'array'],
            'pago.metodo_pago_id' => ['required', 'integer', 'exists:metodos_pago,id'],
            'pago.referencia' => ['nullable', 'string', 'max:100'],
            'pago.emisor' => ['nullable', 'string', 'max:100'],
            'pago.estado' => ['nullable', 'in:pendiente,verificado'],
            'pago.monto_recibido' => ['nullable', 'numeric', 'gt:0'],
            'pago.vuelto_monto' => ['nullable', 'numeric', 'min:0'],
            'pago.vuelto_moneda' => ['nullable', 'in:USD,Bs'],
            'pago.vuelto_usd' => ['nullable', 'numeric', 'min:0'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.producto_id' => ['required', 'integer', 'exists:productos,id'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.precio_unitario' => ['nullable', 'numeric', 'min:0'],
            'items.*.notas' => ['nullable', 'string', 'max:255'],
        ]);

        $usuarioId = $request->user()->id;

        try {
            $pedido = DB::transaction(function () use ($validated, $usuarioId) {
                $tasa = TasaMoneda::where('activa', true)->orderByDesc('id')->first() ?? TasaMoneda::orderByDesc('fecha')->orderByDesc('id')->first();
                if (! $tasa) {
                    throw ValidationException::withMessages([
                        'tasa' => ['No hay una tasa de cambio registrada en el sistema.'],
                    ]);
                }

                $metodoPago = MetodoPago::findOrFail($validated['pago']['metodo_pago_id']);
                if (! $metodoPago->activo) {
                    throw ValidationException::withMessages([
                        'pago.metodo_pago_id' => ['El método de pago seleccionado no está activo.'],
                    ]);
                }

                $referencia = $this->limpiarTexto($validated['pago']['referencia'] ?? null);
                $emisor = $this->limpiarTexto($validated['pago']['emisor'] ?? null);

                if ($metodoPago->requiere_referencia && ($referencia === null || mb_strlen($referencia) < 4)) {
                    throw ValidationException::withMessages([
                        'pago.referencia' => ['La referencia bancaria es obligatoria y debe tener al menos 4 caracteres.'],
                    ]);
                }

                $esDelivery = $validated['tipo_entrega'] === 'delivery';
                $dirEntrega = null;
                $deliveryCents = 0;

                if ($esDelivery) {
                    $dirEntrega = $this->limpiarTexto($validated['direccion_entrega'] ?? null)
                        ?? $this->limpiarTexto($validated['cliente']['direccion'] ?? null);

                    if ($dirEntrega === null) {
                        throw ValidationException::withMessages([
                            'direccion_entrega' => ['La dirección de entrega es obligatoria para delivery.'],
                        ]);
                    }

                    $costoConfig = (float) (Configuracion::where('clave', 'costo_delivery_usd')->value('valor') ?? 0);
                    $deliveryCents = max(0, (int) round($costoConfig * 100));
                }

                $cliente = ! empty($validated['cliente_id'])
                    ? Cliente::findOrFail($validated['cliente_id'])
                    : $this->resolverCliente($validated['cliente'], $esDelivery ? $dirEntrega : null);

                $productoIds = collect($validated['items'])->pluck('producto_id')->unique()->values();
                $productos = Producto::whereIn('id', $productoIds)->get()->keyBy('id');

                $subtotalCents = 0;
                $detallesPayload = [];

                foreach ($validated['items'] as $idx => $item) {
                    $producto = $productos->get($item['producto_id']);
                    if (! $producto || ! $producto->disponible) {
                        throw ValidationException::withMessages([
                            "items.{$idx}.producto_id" => ['Uno de los productos seleccionados no está disponible.'],
                        ]);
                    }

                    // Siempre se congela el precio real de la BD
                    $cantidad = (int) $item['cantidad'];
                    $precioCents = (int) round(((float) $producto->precio_usd) * 100);
                    $subtotalCents += $precioCents * $cantidad;

                    $detallesPayload[] = [
                        'producto_id' => $producto->id,
                        'nombre_producto' => $producto->nombre,
                        'cantidad' => $cantidad,
                        'precio_unitario' => number_format($precioCents / 100, 2, '.', ''),
                        'notas' => $this->limpiarTexto($item['notas'] ?? null),
                    ];
                }

                $totalCents = $subtotalCents + $deliveryCents;
                if ($totalCents <= 0) {
                    throw ValidationException::withMessages([
                        'items' => ['El total del pedido debe ser mayor a 0.'],
                    ]);
                }

                $tasaValor = (float) $tasa->valor_bs;
                $totalUsd = $totalCents / 100;
                $totalBs = round($totalUsd * $tasaValor, 2);

                $pedido = Pedido::create([
                    'codigo_seguimiento' => $this->generarCodigoSeguimiento(),
                    'cliente_id' => $cliente->id,
                    'origen' => 'caja',
                    'creado_por' => $usuarioId,
                    'tipo_entrega' => $validated['tipo_entrega'],
                    'direccion_entrega' => $dirEntrega,
                    'notas' => $this->limpiarTexto($validated['notas'] ?? null),
                    'estado' => 'preparando',
                    'tasa_cambio' => number_format($tasaValor, 4, '.', ''),
                    'subtotal_usd' => number_format($subtotalCents / 100, 2, '.', ''),
                    'costo_delivery_usd' => number_format($deliveryCents / 100, 2, '.', ''),
                    'total_usd' => number_format($totalUsd, 2, '.', ''),
                    'total_bs' => number_format($totalBs, 2, '.', ''),
                ]);

                foreach ($detallesPayload as $detalle) {
                    DetallePedido::create(['pedido_id' => $pedido->id] + $detalle);
                }

                $estadoPago = $validated['pago']['estado'] ?? 'verificado';

                if (isset($validated['pago']['monto_recibido'])) {
                    $montoRecibido = round((float) $validated['pago']['monto_recibido'], 2);
                    $montoUsd = $metodoPago->moneda === 'Bs'
                        ? round($montoRecibido / $tasaValor, 2)
                        : $montoRecibido;
                } else {
                    $montoUsd = $totalUsd;
                    $montoRecibido = $metodoPago->moneda === 'Bs' ? $totalBs : $totalUsd;
                }

                $vueltoMonto = round((float) ($validated['pago']['vuelto_monto'] ?? 0), 2);
                if ($vueltoMonto > 0) {
                    $vueltoMoneda = $validated['pago']['vuelto_moneda'] ?? $metodoPago->moneda;
                    $vueltoUsd = isset($validated['pago']['vuelto_usd'])
                        ? round((float) $validated['pago']['vuelto_usd'], 2)
                        : ($vueltoMoneda === 'Bs' ? round($vueltoMonto / $tasaValor, 2) : $vueltoMonto);
                } else {
                    $vueltoMonto = 0.00;
                    $vueltoMoneda = null;
                    $vueltoUsd = 0.00;
                }

                Pago::create([
                    'pedido_id' => $pedido->id,
                    'metodo_pago_id' => $metodoPago->id,
                    'monto_recibido' => number_format($montoRecibido, 2, '.', ''),
                    'monto_usd' => number_format($montoUsd, 2, '.', ''),
                    'vuelto_monto' => number_format($vueltoMonto, 2, '.', ''),
                    'vuelto_moneda' => $vueltoMoneda,
                    'vuelto_usd' => number_format($vueltoUsd, 2, '.', ''),
                    'referencia' => $referencia,
                    'emisor' => $emisor,
                    'estado' => $estadoPago,
                    'revisado_por' => $estadoPago === 'pendiente' ? null : $usuarioId,
                    'revisado_at' => $estadoPago === 'pendiente' ? null : now(),
                ]);

                return $pedido->load(['cliente', 'detalles.producto', 'pagos.metodoPago', 'creadoPor', 'canceladoPor']);
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->errorReferenciaDuplicada();
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'referencia')) {
                return $this->errorReferenciaDuplicada();
            }
            throw $e;
        }

        return response()->json(['data' => $this->formatearPedido($pedido)], 201);
    }

    public function cambiarEstado(Request $request, Pedido $pedido): JsonResponse
    {
        $validated = $request->validate([
            'estado' => ['required', 'in:pendiente,preparando,listo,en_camino,entregado,cancelado'],
            'motivo_cancelacion' => ['nullable', 'string', 'max:255'],
        ]);

        $nuevoEstado = $validated['estado'];
        $usuarioId = $request->user()->id;

        $pedidoActualizado = DB::transaction(function () use ($pedido, $nuevoEstado, $validated, $usuarioId) {
            $locked = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

            if ($locked->estado === $nuevoEstado) {
                return $locked;
            }

            $permitidos = self::TRANSICIONES_PERMITIDAS[$locked->estado] ?? [];
            if (! in_array($nuevoEstado, $permitidos, true)) {
                throw ValidationException::withMessages([
                    'estado' => ["No se puede cambiar un pedido de '{$locked->estado}' a '{$nuevoEstado}'."],
                ]);
            }

            if ($nuevoEstado === 'en_camino' && $locked->tipo_entrega === 'retiro') {
                throw ValidationException::withMessages([
                    'estado' => ['Un pedido de retiro en local no puede pasar a en_camino.'],
                ]);
            }

            $locked->estado = $nuevoEstado;

            if ($nuevoEstado === 'cancelado') {
                $locked->motivo_cancelacion = $this->limpiarTexto($validated['motivo_cancelacion'] ?? null)
                    ?? 'Cancelado desde el panel';
                $locked->cancelado_por = $usuarioId;
                $locked->cancelado_at = now();
            }

            $locked->save();

            return $locked;
        });

        $pedidoActualizado->load(['cliente', 'detalles.producto', 'pagos.metodoPago', 'creadoPor', 'canceladoPor']);

        return response()->json(['data' => $this->formatearPedido($pedidoActualizado)]);
    }

    public function formatearPedido(Pedido $pedido): array
    {
        $pedido->loadMissing(['cliente', 'detalles.producto', 'pagos.metodoPago']);

        $pagosFormateados = $pedido->pagos->sortByDesc('id')->values()->map(function (Pago $pago) {
            return [
                'id' => $pago->id,
                'metodo_pago_id' => $pago->metodo_pago_id,
                'metodo_nombre' => $pago->metodoPago?->nombre,
                'requiere_referencia' => (bool) $pago->metodoPago?->requiere_referencia,
                'moneda' => $pago->metodoPago?->moneda,
                'moneda_pago' => $pago->metodoPago?->moneda,
                'monto_recibido' => (float) $pago->monto_recibido,
                'monto_usd' => (float) $pago->monto_usd,
                'vuelto_monto' => (float) $pago->vuelto_monto,
                'vuelto_moneda' => $pago->vuelto_moneda,
                'vuelto_usd' => (float) $pago->vuelto_usd,
                'referencia' => $pago->referencia,
                'emisor' => $pago->emisor,
                'estado' => $pago->estado,
                'revisado_por' => $pago->revisado_por,
                'revisado_at' => $pago->revisado_at?->toISOString(),
                'metodo_pago' => $pago->metodoPago ? [
                    'id' => $pago->metodoPago->id,
                    'nombre' => $pago->metodoPago->nombre,
                    'moneda' => $pago->metodoPago->moneda,
                    'requiere_referencia' => (bool) $pago->metodoPago->requiere_referencia,
                ] : null,
            ];
        });

        // Pago principal para el objeto singular 'pago' que lee adaptarPedido() en React
        $pagoPrincipal = $pagosFormateados->first(fn (array $p) => $p['estado'] !== 'rechazado')
            ?? $pagosFormateados->first();

        $pagadoUsd = round($pedido->pagos
            ->where('estado', 'verificado')
            ->sum(fn (Pago $p) => (float) $p->monto_usd - (float) $p->vuelto_usd), 2);

        $diferenciaUsd = round((float) $pedido->total_usd - $pagadoUsd, 2);

        return [
            'id' => $pedido->id,
            'codigo_seguimiento' => $pedido->codigo_seguimiento,
            'origen' => $pedido->origen,
            'tipo_entrega' => $pedido->tipo_entrega,
            'direccion_entrega' => $pedido->direccion_entrega,
            'notas' => $pedido->notas,
            'estado' => $pedido->estado,
            'tasa_cambio' => (float) $pedido->tasa_cambio,
            'subtotal_usd' => (float) $pedido->subtotal_usd,
            'costo_delivery_usd' => (float) $pedido->costo_delivery_usd,
            'total_usd' => (float) $pedido->total_usd,
            'total_bs' => (float) $pedido->total_bs,
            'pagado_usd' => $pagadoUsd,
            'saldo_pendiente_usd' => max(0.0, $diferenciaUsd),
            'pagado_completo' => $diferenciaUsd <= self::TOLERANCIA_USD,
            'creado_por' => $pedido->creado_por,
            'cancelado_por' => $pedido->cancelado_por,
            'cancelado_at' => $pedido->cancelado_at?->toISOString(),
            'motivo_cancelacion' => $pedido->motivo_cancelacion,
            'created_at' => $pedido->created_at?->toISOString(),
            'updated_at' => $pedido->updated_at?->toISOString(),
            'cliente_id' => $pedido->cliente_id,
            'cliente' => $pedido->cliente ? [
                'id' => $pedido->cliente->id,
                'nombre' => $pedido->cliente->nombre,
                'apellido' => $pedido->cliente->apellido,
                'telefono' => $pedido->cliente->telefono,
                'direccion' => $pedido->cliente->direccion,
            ] : null,
            'detalles' => $pedido->detalles->map(function (DetallePedido $det) {
                $precio = (float) $det->precio_unitario;

                return [
                    'id' => $det->id,
                    'producto_id' => $det->producto_id,
                    'nombre' => $det->nombre_producto,
                    'nombre_producto' => $det->nombre_producto,
                    'cantidad' => $det->cantidad,
                    'precio_unitario' => $precio,
                    'subtotal' => round($precio * $det->cantidad, 2),
                    'notas' => $det->notas,
                    'producto' => [
                        'id' => $det->producto_id,
                        'nombre' => $det->producto?->nombre ?? $det->nombre_producto,
                    ],
                ];
            })->values()->all(),
            'pago' => $pagoPrincipal,
            'pagos' => $pagosFormateados->all(),
        ];
    }

    private function resolverCliente(array $datos, ?string $direccionFallback): Cliente
    {
        $telefono = trim($datos['telefono']);
        $nombreCompleto = trim($datos['nombre']);
        $apellidoEnviado = $this->limpiarTexto($datos['apellido'] ?? null);
        $direccion = $this->limpiarTexto($datos['direccion'] ?? null) ?? $direccionFallback;

        if ($apellidoEnviado !== null) {
            $nombre = $nombreCompleto;
            $apellido = $apellidoEnviado;
        } else {
            $partes = preg_split('/\s+/', $nombreCompleto, 2);
            $nombre = $partes[0] ?? $nombreCompleto;
            $apellido = $partes[1] ?? '';
        }

        $cliente = Cliente::where('telefono', $telefono)->first();

        if (! $cliente) {
            return Cliente::create([
                'nombre' => $nombre,
                'apellido' => $apellido,
                'telefono' => $telefono,
                'direccion' => $direccion,
            ]);
        }

        $cliente->nombre = $nombre;
        if ($apellido !== '') {
            $cliente->apellido = $apellido;
        }
        if ($direccion !== null) {
            $cliente->direccion = $direccion;
        }
        $cliente->save();

        return $cliente;
    }

    private function generarCodigoSeguimiento(): string
    {
        $alfabeto = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $max = strlen($alfabeto) - 1;

        do {
            $sufijo = '';
            for ($i = 0; $i < 6; $i++) {
                $sufijo .= $alfabeto[random_int(0, $max)];
            }
            $codigo = 'JCH-' . $sufijo;
        } while (Pedido::where('codigo_seguimiento', $codigo)->exists());

        return $codigo;
    }

    private function limpiarTexto(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $limpio = trim($valor);

        return $limpio === '' ? null : $limpio;
    }

    private function errorReferenciaDuplicada(): JsonResponse
    {
        return response()->json([
            'message' => 'Esta referencia bancaria ya fue registrada en otro pago activo.',
            'errors' => [
                'pago.referencia' => ['Esta referencia bancaria ya fue registrada en otro pago activo.'],
            ],
        ], 422);
    }
}