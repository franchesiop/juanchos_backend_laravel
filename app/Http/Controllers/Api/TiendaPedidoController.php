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
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class TiendaPedidoController extends Controller
{
    public function metodosPago(): JsonResponse
    {
        $metodos = MetodoPago::where('activo', true)
            ->orderBy('id')
            ->get(['id', 'nombre', 'moneda', 'datos_cuenta', 'requiere_referencia', 'activo']);

        // Array plano para compatibilidad con CheckoutPage y PedidoFormModal
        return response()->json($metodos);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'cliente' => ['required', 'array'],
            'cliente.nombre' => ['required', 'string', 'max:150'],
            'cliente.apellido' => ['nullable', 'string', 'max:150'],
            'cliente.telefono' => ['required', 'string', 'max:25'],
            'cliente.direccion' => ['nullable', 'string', 'max:1000'],
            'tipo_entrega' => ['required', 'in:retiro,delivery'],
            'direccion_entrega' => ['nullable', 'string', 'max:1000'],
            'notas' => ['nullable', 'string', 'max:1000'],
            'pago' => ['required', 'array'],
            'pago.metodo_pago_id' => ['required', 'integer', 'exists:metodos_pago,id'],
            'pago.referencia' => ['nullable', 'string', 'max:100'],
            'pago.emisor' => ['nullable', 'string', 'max:100'],
            'items' => ['required', 'array', 'min:1'],
            'items.*.producto_id' => ['required', 'integer', 'exists:productos,id'],
            'items.*.cantidad' => ['required', 'integer', 'min:1'],
            'items.*.notas' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $pedido = DB::transaction(function () use ($validated) {
                $tasa = TasaMoneda::orderByDesc('fecha')->orderByDesc('id')->first();
                if (! $tasa) {
                    throw ValidationException::withMessages([
                        'tasa' => ['No hay una tasa de cambio registrada en el sistema.'],
                    ]);
                }

                $metodoPago = MetodoPago::findOrFail($validated['pago']['metodo_pago_id']);
                if (! $metodoPago->activo) {
                    throw ValidationException::withMessages([
                        'pago.metodo_pago_id' => ['El método de pago seleccionado no está disponible.'],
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
                            'direccion_entrega' => ['La dirección de entrega es obligatoria para pedidos por delivery.'],
                        ]);
                    }

                    $costoConfig = (float) (Configuracion::where('clave', 'costo_delivery_usd')->value('valor') ?? 0);
                    $deliveryCents = max(0, (int) round($costoConfig * 100));
                }

                $cliente = $this->resolverCliente($validated['cliente'], $esDelivery ? $dirEntrega : null);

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
                    'origen' => 'web',
                    'creado_por' => null,
                    'tipo_entrega' => $validated['tipo_entrega'],
                    'direccion_entrega' => $dirEntrega,
                    'notas' => $this->limpiarTexto($validated['notas'] ?? null),
                    'estado' => 'pendiente',
                    'tasa_cambio' => number_format($tasaValor, 4, '.', ''),
                    'subtotal_usd' => number_format($subtotalCents / 100, 2, '.', ''),
                    'costo_delivery_usd' => number_format($deliveryCents / 100, 2, '.', ''),
                    'total_usd' => number_format($totalUsd, 2, '.', ''),
                    'total_bs' => number_format($totalBs, 2, '.', ''),
                ]);

                foreach ($detallesPayload as $detalle) {
                    DetallePedido::create(['pedido_id' => $pedido->id] + $detalle);
                }

                $montoRecibido = $metodoPago->moneda === 'Bs' ? $totalBs : $totalUsd;

                Pago::create([
                    'pedido_id' => $pedido->id,
                    'metodo_pago_id' => $metodoPago->id,
                    'monto_recibido' => number_format($montoRecibido, 2, '.', ''),
                    'monto_usd' => number_format($totalUsd, 2, '.', ''),
                    'vuelto_monto' => '0.00',
                    'vuelto_moneda' => null,
                    'vuelto_usd' => '0.00',
                    'referencia' => $referencia,
                    'emisor' => $emisor,
                    'estado' => 'pendiente',
                    'revisado_por' => null,
                    'revisado_at' => null,
                ]);

                return $pedido->load(['cliente', 'detalles.producto']);
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->errorReferenciaDuplicada();
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'referencia')) {
                return $this->errorReferenciaDuplicada();
            }
            throw $e;
        }

        return response()->json($this->formatearRastreo($pedido), 201);
    }

    public function show(string $codigo): JsonResponse
    {
        $codigoNormalizado = Str::upper(trim($codigo));

        $pedido = Pedido::with(['cliente', 'detalles.producto'])
            ->where('codigo_seguimiento', $codigoNormalizado)
            ->first();

        if (! $pedido) {
            return response()->json(['message' => 'Pedido no encontrado.'], 404);
        }

        return response()->json($this->formatearRastreo($pedido));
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

    private function formatearRastreo(Pedido $pedido): array
    {
        $nombreCliente = trim($pedido->cliente->nombre . ' ' . $pedido->cliente->apellido);

        return [
            'codigo_seguimiento' => $pedido->codigo_seguimiento,
            'estado' => $pedido->estado,
            'tipo_entrega' => $pedido->tipo_entrega,
            'direccion_entrega' => $pedido->direccion_entrega,
            'notas' => $pedido->notas,
            'tasa_cambio' => (float) $pedido->tasa_cambio,
            'subtotal_usd' => (float) $pedido->subtotal_usd,
            'costo_delivery_usd' => (float) $pedido->costo_delivery_usd,
            'total_usd' => (float) $pedido->total_usd,
            'total_bs' => (float) $pedido->total_bs,
            'cliente_registrado' => false,
            'created_at' => $pedido->created_at?->toISOString(),
            'cliente' => [
                'nombre' => $nombreCliente,
                'telefono' => $pedido->cliente->telefono,
            ],
            'detalles' => $pedido->detalles->map(function (DetallePedido $det) {
                $precio = (float) $det->precio_unitario;

                return [
                    'id' => $det->id,
                    'producto_id' => $det->producto_id,
                    'nombre' => $det->nombre_producto,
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
        ];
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

    public function catalogo(): JsonResponse
    {
        $categorias = \App\Models\Categoria::orderBy('nombre')->get(['id', 'nombre', 'descripcion']);

        $tasa = TasaMoneda::where('activa', true)->orderByDesc('id')->first()
            ?? TasaMoneda::orderByDesc('fecha')->orderByDesc('id')->first();

        $productos = Producto::with('categoria')
            ->where('disponible', true)
            ->orderBy('nombre')
            ->get()
            ->map(function (Producto $p) {
                $precio = (float) $p->precio_usd;
                $imagenUrl = $p->imagen ? asset('storage/' . $p->imagen) : null;

                return [
                    'id' => $p->id,
                    'categoria_id' => $p->categoria_id,
                    'categoria_nombre' => $p->categoria?->nombre,
                    'categoria' => $p->categoria ? [
                        'id' => $p->categoria->id,
                        'nombre' => $p->categoria->nombre,
                    ] : null,
                    'nombre' => $p->nombre,
                    'precio' => $precio,
                    'precio_usd' => $precio,
                    'descripcion' => $p->descripcion,
                    'ingredientes' => $p->descripcion,
                    'imagen' => $imagenUrl,
                    'imagen_url' => $imagenUrl,
                    'disponible' => (bool) $p->disponible,
                    'destacado' => false,
                ];
            })
            ->values();

        $tasaActiva = (float) ($tasa?->valor_bs ?? 0);

        // Respuesta en la raíz (tiendaService.js no desenvuelve .data)
        return response()->json([
            'categorias' => $categorias,
            'productos' => $productos,
            'tasa_activa' => $tasaActiva,
            'tasa' => $tasaActiva,
        ]);
    }
}
