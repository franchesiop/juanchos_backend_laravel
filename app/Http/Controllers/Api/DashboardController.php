<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class DashboardController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'fecha_inicio' => ['nullable', 'date'],
            'fecha_fin' => ['nullable', 'date', 'after_or_equal:fecha_inicio'],
        ]);

        $inicio = isset($validated['fecha_inicio'])
            ? Carbon::parse($validated['fecha_inicio'])->startOfDay()
            : now()->startOfDay();

        $fin = isset($validated['fecha_fin'])
            ? Carbon::parse($validated['fecha_fin'])->endOfDay()
            : (isset($validated['fecha_inicio'])
                ? Carbon::parse($validated['fecha_inicio'])->endOfDay()
                : now()->endOfDay());

        $totalesVentas = DB::table('pagos')
            ->join('pedidos', 'pagos.pedido_id', '=', 'pedidos.id')
            ->where('pagos.estado', 'verificado')
            ->where('pedidos.estado', '<>', 'cancelado')
            ->whereBetween('pagos.created_at', [$inicio, $fin])
            ->selectRaw('COALESCE(SUM(pagos.monto_usd - pagos.vuelto_usd), 0) as ventas_usd')
            ->selectRaw('COALESCE(SUM((pagos.monto_usd - pagos.vuelto_usd) * pedidos.tasa_cambio), 0) as ventas_bs')
            ->first();

        $desgloseMetodos = DB::table('pagos')
            ->join('pedidos', 'pagos.pedido_id', '=', 'pedidos.id')
            ->join('metodos_pago', 'pagos.metodo_pago_id', '=', 'metodos_pago.id')
            ->where('pagos.estado', 'verificado')
            ->where('pedidos.estado', '<>', 'cancelado')
            ->whereBetween('pagos.created_at', [$inicio, $fin])
            ->groupBy('metodos_pago.id', 'metodos_pago.nombre', 'metodos_pago.moneda')
            ->orderByDesc(DB::raw('SUM(pagos.monto_usd - pagos.vuelto_usd)'))
            ->selectRaw('metodos_pago.id as metodo_pago_id')
            ->selectRaw('metodos_pago.nombre')
            ->selectRaw('metodos_pago.moneda')
            ->selectRaw('COUNT(pagos.id) as cantidad_pagos')
            ->selectRaw('ROUND(COALESCE(SUM(pagos.monto_recibido), 0), 2) as total_recibido')
            ->selectRaw('ROUND(COALESCE(SUM(pagos.vuelto_usd), 0), 2) as total_vuelto_usd')
            ->selectRaw('ROUND(COALESCE(SUM(pagos.monto_usd - pagos.vuelto_usd), 0), 2) as total_usd_neto')
            ->selectRaw('ROUND(COALESCE(SUM((pagos.monto_usd - pagos.vuelto_usd) * pedidos.tasa_cambio), 0), 2) as total_bs_equivalente')
            ->get()
            ->map(fn ($row) => [
                'metodo_pago_id' => (int) $row->metodo_pago_id,
                'nombre' => $row->nombre,
                'moneda' => $row->moneda,
                'cantidad_pagos' => (int) $row->cantidad_pagos,
                'total_recibido' => (float) $row->total_recibido,
                'total_vuelto_usd' => (float) $row->total_vuelto_usd,
                'total_usd_neto' => (float) $row->total_usd_neto,
                'total_bs_equivalente' => (float) $row->total_bs_equivalente,
            ])
            ->values();

        $conteosCrudos = DB::table('pedidos')
            ->whereBetween('created_at', [$inicio, $fin])
            ->groupBy('estado')
            ->selectRaw('estado, COUNT(*) as total')
            ->pluck('total', 'estado');

        $pedidosPorEstado = [
            'pendiente' => (int) ($conteosCrudos['pendiente'] ?? 0),
            'preparando' => (int) ($conteosCrudos['preparando'] ?? 0),
            'listo' => (int) ($conteosCrudos['listo'] ?? 0),
            'en_camino' => (int) ($conteosCrudos['en_camino'] ?? 0),
            'entregado' => (int) ($conteosCrudos['entregado'] ?? 0),
            'cancelado' => (int) ($conteosCrudos['cancelado'] ?? 0),
        ];

        $topProductos = DB::table('detalle_pedidos')
            ->join('pedidos', 'detalle_pedidos.pedido_id', '=', 'pedidos.id')
            ->where('pedidos.estado', '<>', 'cancelado')
            ->whereBetween('pedidos.created_at', [$inicio, $fin])
            ->groupBy('detalle_pedidos.producto_id', 'detalle_pedidos.nombre_producto')
            ->orderByDesc(DB::raw('SUM(detalle_pedidos.cantidad)'))
            ->limit(5)
            ->selectRaw('detalle_pedidos.producto_id')
            ->selectRaw('detalle_pedidos.nombre_producto as nombre')
            ->selectRaw('SUM(detalle_pedidos.cantidad) as cantidad_vendida')
            ->selectRaw('ROUND(SUM(detalle_pedidos.cantidad * detalle_pedidos.precio_unitario), 2) as total_usd')
            ->get()
            ->map(fn ($row) => [
                'producto_id' => (int) $row->producto_id,
                'nombre' => $row->nombre,
                'cantidad_vendida' => (int) $row->cantidad_vendida,
                'total_usd' => (float) $row->total_usd,
            ])
            ->values();

        return response()->json([
            'data' => [
                'rango' => [
                    'fecha_inicio' => $inicio->toDateString(),
                    'fecha_fin' => $fin->toDateString(),
                ],
                'ventas_usd' => round((float) ($totalesVentas->ventas_usd ?? 0), 2),
                'ventas_bs' => round((float) ($totalesVentas->ventas_bs ?? 0), 2),
                'total_pedidos' => array_sum($pedidosPorEstado),
                'pedidos_por_estado' => $pedidosPorEstado,
                'desglose_metodos_pago' => $desgloseMetodos,
                'top_productos' => $topProductos,
            ],
        ]);
    }
}