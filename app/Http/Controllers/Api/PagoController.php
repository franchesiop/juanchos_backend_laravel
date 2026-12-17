<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetodoPago;
use App\Models\Pago;
use App\Models\Pedido;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PagoController extends Controller
{
    private const TOLERANCIA_USD = 0.05;

    private const TRANSICIONES_PAGO = [
        'pendiente' => ['verificado', 'rechazado'],
        'verificado' => ['reembolsado', 'rechazado'],
        'rechazado' => [],
        'reembolsado' => [],
    ];

    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'estado' => ['nullable', 'in:pendiente,verificado,rechazado,reembolsado'],
            'metodo_pago_id' => ['nullable', 'integer', 'exists:metodos_pago,id'],
            'pedido_id' => ['nullable', 'integer', 'exists:pedidos,id'],
            'fecha' => ['nullable', 'date'],
        ]);

        $query = Pago::with(['pedido.cliente', 'metodoPago', 'revisadoPor'])
            ->orderByDesc('created_at')
            ->orderByDesc('id');

        if ($request->filled('estado')) {
            $query->where('estado', $request->string('estado')->toString());
        }

        if ($request->filled('metodo_pago_id')) {
            $query->where('metodo_pago_id', $request->integer('metodo_pago_id'));
        }

        if ($request->filled('pedido_id')) {
            $query->where('pedido_id', $request->integer('pedido_id'));
        }

        if ($request->filled('fecha')) {
            $query->whereDate('created_at', $request->string('fecha')->toString());
        }

        return response()->json([
            'data' => $query->get()->map(fn (Pago $pago) => $this->formatearPago($pago))->values(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'pedido_id' => ['required', 'integer', 'exists:pedidos,id'],
        ], [
            'pedido_id.required' => 'Todo pago debe estar asociado a un pedido existente.',
        ]);

        $pedido = Pedido::findOrFail($request->integer('pedido_id'));

        return $this->registrarPago($request, $pedido);
    }

    public function storeParaPedido(Request $request, Pedido $pedido): JsonResponse
    {
        return $this->registrarPago($request, $pedido);
    }

    public function cambiarEstado(Request $request, Pago $pago): JsonResponse
    {
        $validated = $request->validate([
            'estado' => ['required', 'in:verificado,rechazado,reembolsado'],
        ]);

        $nuevoEstado = $validated['estado'];
        $usuarioId = $request->user()->id;

        $pagoActualizado = DB::transaction(function () use ($pago, $nuevoEstado, $usuarioId) {
            $locked = Pago::whereKey($pago->id)->lockForUpdate()->firstOrFail();
            Pedido::whereKey($locked->pedido_id)->lockForUpdate()->firstOrFail();

            if ($locked->estado === $nuevoEstado) {
                return $locked;
            }

            $permitidos = self::TRANSICIONES_PAGO[$locked->estado] ?? [];
            if (! in_array($nuevoEstado, $permitidos, true)) {
                throw ValidationException::withMessages([
                    'estado' => ["No se puede cambiar un pago de '{$locked->estado}' a '{$nuevoEstado}'."],
                ]);
            }

            $locked->estado = $nuevoEstado;
            $locked->revisado_por = $usuarioId;
            $locked->revisado_at = now();
            $locked->save();

            return $locked;
        });

        $pagoActualizado->load(['pedido.cliente', 'metodoPago', 'revisadoPor']);

        return response()->json(['data' => $this->formatearPago($pagoActualizado)]);
    }

    public function cambiarEstadoPorPedido(Request $request, Pedido $pedido): JsonResponse
    {
        $validated = $request->validate([
            'estado' => ['required', 'in:verificado,rechazado'],
        ]);

        $nuevoEstado = $validated['estado'];
        $usuarioId = $request->user()->id;

        $pedidoActualizado = DB::transaction(function () use ($pedido, $nuevoEstado, $usuarioId) {
            $pedidoLocked = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

            $pagoObjetivo = Pago::where('pedido_id', $pedidoLocked->id)
                ->where('estado', 'pendiente')
                ->orderByDesc('id')
                ->lockForUpdate()
                ->first();

            if (! $pagoObjetivo) {
                $ultimoPago = Pago::where('pedido_id', $pedidoLocked->id)
                    ->orderByDesc('id')
                    ->lockForUpdate()
                    ->first();

                if ($ultimoPago && $ultimoPago->estado === $nuevoEstado) {
                    return $pedidoLocked;
                }

                throw ValidationException::withMessages([
                    'pago' => ['Este pedido no tiene pagos pendientes por revisar.'],
                ]);
            }

            $pagoObjetivo->estado = $nuevoEstado;
            $pagoObjetivo->revisado_por = $usuarioId;
            $pagoObjetivo->revisado_at = now();
            $pagoObjetivo->save();

            return $pedidoLocked;
        });

        $pedidoActualizado->load(['cliente', 'detalles.producto', 'pagos.metodoPago']);

        // React (usePedidos.js) espera el objeto Pedido actualizado en respuesta a PATCH /pedidos/{id}/pago
        return response()->json([
            'data' => app(PedidoController::class)->formatearPedido($pedidoActualizado),
        ]);
    }

    private function registrarPago(Request $request, Pedido $pedido): JsonResponse
    {
        $validated = $request->validate([
            'metodo_pago_id' => ['required', 'integer', 'exists:metodos_pago,id'],
            'monto_recibido' => ['nullable', 'numeric', 'gt:0'],
            'monto_usd' => ['nullable', 'numeric', 'gt:0'],
            'monto_bs' => ['nullable', 'numeric', 'gt:0'],
            'vuelto_monto' => ['nullable', 'numeric', 'min:0'],
            'vuelto_moneda' => ['nullable', 'in:USD,Bs'],
            'vuelto_usd' => ['nullable', 'numeric', 'min:0'],
            'referencia' => ['nullable', 'string', 'max:100'],
            'emisor' => ['nullable', 'string', 'max:100'],
            'estado' => ['nullable', 'in:pendiente,verificado,rechazado'],
        ]);

        $usuarioId = $request->user()->id;

        try {
            $resultado = DB::transaction(function () use ($validated, $pedido, $usuarioId) {
                $pedidoLocked = Pedido::whereKey($pedido->id)->lockForUpdate()->firstOrFail();

                if ($pedidoLocked->estado === 'cancelado') {
                    throw ValidationException::withMessages([
                        'pedido' => ['No se pueden registrar pagos en un pedido cancelado.'],
                    ]);
                }

                $metodoPago = MetodoPago::findOrFail($validated['metodo_pago_id']);
                if (! $metodoPago->activo) {
                    throw ValidationException::withMessages([
                        'metodo_pago_id' => ['El método de pago seleccionado no está activo.'],
                    ]);
                }

                $referencia = $this->limpiarTexto($validated['referencia'] ?? null);
                $emisor = $this->limpiarTexto($validated['emisor'] ?? null);

                if ($metodoPago->requiere_referencia && ($referencia === null || mb_strlen($referencia) < 4)) {
                    throw ValidationException::withMessages([
                        'referencia' => ['La referencia bancaria es obligatoria y debe tener al menos 4 caracteres.'],
                    ]);
                }

                $tasa = (float) $pedidoLocked->tasa_cambio;

                if (isset($validated['monto_recibido'])) {
                    $montoRecibido = round((float) $validated['monto_recibido'], 2);
                    $montoUsd = $metodoPago->moneda === 'Bs'
                        ? round($montoRecibido / $tasa, 2)
                        : $montoRecibido;
                } elseif ($metodoPago->moneda === 'Bs' && isset($validated['monto_bs'])) {
                    $montoRecibido = round((float) $validated['monto_bs'], 2);
                    $montoUsd = round($montoRecibido / $tasa, 2);
                } elseif (isset($validated['monto_usd'])) {
                    $montoUsd = round((float) $validated['monto_usd'], 2);
                    $montoRecibido = $metodoPago->moneda === 'Bs'
                        ? (isset($validated['monto_bs'])
                            ? round((float) $validated['monto_bs'], 2)
                            : round($montoUsd * $tasa, 2))
                        : $montoUsd;
                } else {
                    throw ValidationException::withMessages([
                        'monto_recibido' => ['Debes indicar monto_recibido, monto_usd o monto_bs.'],
                    ]);
                }

                if ($montoRecibido <= 0 || $montoUsd <= 0) {
                    throw ValidationException::withMessages([
                        'monto_recibido' => ['El monto del pago debe ser mayor a 0.'],
                    ]);
                }

                $vueltoMonto = round((float) ($validated['vuelto_monto'] ?? 0), 2);
                if ($vueltoMonto > 0) {
                    $vueltoMoneda = $validated['vuelto_moneda'] ?? $metodoPago->moneda;
                    $vueltoUsd = isset($validated['vuelto_usd'])
                        ? round((float) $validated['vuelto_usd'], 2)
                        : ($vueltoMoneda === 'Bs' ? round($vueltoMonto / $tasa, 2) : $vueltoMonto);
                } else {
                    $vueltoMonto = 0.00;
                    $vueltoMoneda = null;
                    $vueltoUsd = 0.00;
                }

                $estado = $validated['estado'] ?? 'verificado';

                $pago = Pago::create([
                    'pedido_id' => $pedidoLocked->id,
                    'metodo_pago_id' => $metodoPago->id,
                    'monto_recibido' => number_format($montoRecibido, 2, '.', ''),
                    'monto_usd' => number_format($montoUsd, 2, '.', ''),
                    'vuelto_monto' => number_format($vueltoMonto, 2, '.', ''),
                    'vuelto_moneda' => $vueltoMoneda,
                    'vuelto_usd' => number_format($vueltoUsd, 2, '.', ''),
                    'referencia' => $referencia,
                    'emisor' => $emisor,
                    'estado' => $estado,
                    'revisado_por' => $estado === 'pendiente' ? null : $usuarioId,
                    'revisado_at' => $estado === 'pendiente' ? null : now(),
                ]);

                $pagadoUsd = round((float) Pago::where('pedido_id', $pedidoLocked->id)
                    ->where('estado', 'verificado')
                    ->selectRaw('COALESCE(SUM(monto_usd - vuelto_usd), 0) as total')
                    ->value('total'), 2);

                $diferenciaUsd = round((float) $pedidoLocked->total_usd - $pagadoUsd, 2);

                return [
                    'pago' => $pago->load(['pedido.cliente', 'metodoPago', 'revisadoPor']),
                    'resumen_pedido' => [
                        'total_usd' => (float) $pedidoLocked->total_usd,
                        'pagado_usd' => $pagadoUsd,
                        'saldo_pendiente_usd' => max(0.0, $diferenciaUsd),
                        'pagado_completo' => $diferenciaUsd <= self::TOLERANCIA_USD,
                    ],
                ];
            });
        } catch (UniqueConstraintViolationException $e) {
            return $this->errorReferenciaDuplicada();
        } catch (QueryException $e) {
            if (($e->errorInfo[1] ?? null) === 1062 && str_contains($e->getMessage(), 'referencia')) {
                return $this->errorReferenciaDuplicada();
            }
            throw $e;
        }

        return response()->json([
            'data' => $this->formatearPago($resultado['pago']),
            'resumen_pedido' => $resultado['resumen_pedido'],
        ], 201);
    }

    private function formatearPago(Pago $pago): array
    {
        $pedido = $pago->pedido;
        $cliente = $pedido?->cliente;
        $metodo = $pago->metodoPago;
        $tasa = (float) ($pedido?->tasa_cambio ?? 0);
        $montoUsd = (float) $pago->monto_usd;
        $montoBs = $metodo?->moneda === 'Bs'
            ? (float) $pago->monto_recibido
            : round($montoUsd * $tasa, 2);

        return [
            'id' => $pago->id,
            'pedido_id' => $pago->pedido_id,
            'pedido_codigo' => $pedido?->codigo_seguimiento,
            'cliente_id' => $cliente?->id,
            'cliente_nombre' => $cliente ? trim($cliente->nombre . ' ' . $cliente->apellido) : null,
            'cliente_telefono' => $cliente?->telefono,
            'metodo_pago_id' => $pago->metodo_pago_id,
            'metodo_nombre' => $metodo?->nombre,
            'requiere_referencia' => (bool) $metodo?->requiere_referencia,
            'moneda' => $metodo?->moneda,
            'moneda_pago' => $metodo?->moneda,
            'monto_recibido' => (float) $pago->monto_recibido,
            'monto_usd' => $montoUsd,
            'monto_bs' => $montoBs,
            'vuelto_monto' => (float) $pago->vuelto_monto,
            'vuelto_moneda' => $pago->vuelto_moneda,
            'vuelto_usd' => (float) $pago->vuelto_usd,
            'tasa_cambio' => $tasa,
            'referencia' => $pago->referencia,
            'emisor' => $pago->emisor,
            'estado' => $pago->estado,
            'revisado_por' => $pago->revisado_por,
            'revisado_at' => $pago->revisado_at?->toISOString(),
            'fecha_pago' => $pago->created_at?->toISOString(),
            'created_at' => $pago->created_at?->toISOString(),
            'metodo_pago' => $metodo ? [
                'id' => $metodo->id,
                'nombre' => $metodo->nombre,
                'moneda' => $metodo->moneda,
                'requiere_referencia' => (bool) $metodo->requiere_referencia,
            ] : null,
            'cliente' => $cliente ? [
                'id' => $cliente->id,
                'nombre' => $cliente->nombre,
                'apellido' => $cliente->apellido,
                'telefono' => $cliente->telefono,
            ] : null,
            'pedido' => $pedido ? [
                'id' => $pedido->id,
                'codigo_seguimiento' => $pedido->codigo_seguimiento,
                'estado' => $pedido->estado,
                'total_usd' => (float) $pedido->total_usd,
                'cliente' => $cliente ? [
                    'id' => $cliente->id,
                    'nombre' => $cliente->nombre,
                    'apellido' => $cliente->apellido,
                    'telefono' => $cliente->telefono,
                ] : null,
            ] : null,
        ];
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
                'referencia' => ['Esta referencia bancaria ya fue registrada en otro pago activo.'],
            ],
        ], 422);
    }
}