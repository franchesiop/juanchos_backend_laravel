<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\MetodoPago;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MetodoPagoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = MetodoPago::orderBy('id');

        if ($request->boolean('solo_activos')) {
            $query->where('activo', true);
        }

        return response()->json($query->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100', 'unique:metodos_pago,nombre'],
            'moneda' => ['required', 'in:USD,Bs'],
            'datos_cuenta' => ['nullable', 'string', 'max:500'],
            'requiere_referencia' => ['required', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        $metodo = MetodoPago::create($data);

        return response()->json($metodo, 201);
    }

    public function update(Request $request, MetodoPago $metodoPago): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100', 'unique:metodos_pago,nombre,' . $metodoPago->id],
            'moneda' => ['required', 'in:USD,Bs'],
            'datos_cuenta' => ['nullable', 'string', 'max:500'],
            'requiere_referencia' => ['required', 'boolean'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        $metodoPago->update($data);

        return response()->json($metodoPago);
    }

    public function destroy(MetodoPago $metodoPago): JsonResponse
    {
        if ($metodoPago->pagos()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar este método porque ya tiene pagos asociados. Desactívalo en su lugar.',
            ], 422);
        }

        $metodoPago->delete();

        return response()->json([
            'message' => 'Método de pago eliminado correctamente.',
        ]);
    }

    public function cambiarEstado(Request $request, MetodoPago $metodoPago): JsonResponse
    {
        $data = $request->validate([
            'activo' => ['required', 'boolean'],
        ]);

        $metodoPago->update(['activo' => $data['activo']]);

        return response()->json($metodoPago);
    }
}
