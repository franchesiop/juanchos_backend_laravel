<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Configuracion;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConfiguracionController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(Configuracion::all());
    }

    public function update(Request $request, string $clave): JsonResponse
    {
        $configuracion = Configuracion::findOrFail($clave);

        $reglasValor = ['required', 'string', 'max:255'];

        if ($clave === 'costo_delivery_usd') {
            $reglasValor[] = 'numeric';
            $reglasValor[] = 'min:0';
        }

        $data = $request->validate([
            'valor' => $reglasValor,
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $configuracion->update($data);

        return response()->json($configuracion);
    }
}