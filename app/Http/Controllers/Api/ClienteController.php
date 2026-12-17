<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Cliente;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ClienteController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Cliente::orderBy('nombre');

        if ($request->filled('buscar')) {
            $termino = '%' . trim($request->buscar) . '%';
            $query->where(function ($q) use ($termino) {
                $q->where('telefono', 'like', $termino)
                    ->orWhere('cedula', 'like', $termino)
                    ->orWhere('nombre', 'like', $termino)
                    ->orWhere('apellido', 'like', $termino);
            });
        }

        return response()->json($query->limit(50)->get());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['nullable', 'string', 'max:100'],
            'cedula' => ['nullable', 'string', 'max:20', 'unique:clientes,cedula'],
            'telefono' => ['required', 'string', 'max:25', 'unique:clientes,telefono'],
            'direccion' => ['nullable', 'string', 'max:500'],
        ]);

        $data['nombre'] = ucfirst(strtolower(trim($data['nombre'])));
        if (! empty($data['apellido'])) {
            $data['apellido'] = ucfirst(strtolower(trim($data['apellido'])));
        }

        $cliente = Cliente::create($data);

        return response()->json($cliente, 201);
    }

    public function update(Request $request, Cliente $cliente): JsonResponse
    {
        $data = $request->validate([
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['nullable', 'string', 'max:100'],
            'cedula' => ['nullable', 'string', 'max:20', 'unique:clientes,cedula,' . $cliente->id],
            'telefono' => ['required', 'string', 'max:25', 'unique:clientes,telefono,' . $cliente->id],
            'direccion' => ['nullable', 'string', 'max:500'],
        ]);

        $data['nombre'] = ucfirst(strtolower(trim($data['nombre'])));
        if (! empty($data['apellido'])) {
            $data['apellido'] = ucfirst(strtolower(trim($data['apellido'])));
        }

        $cliente->update($data);

        return response()->json($cliente);
    }

    public function destroy(Cliente $cliente): JsonResponse
    {
        if ($cliente->pedidos()->exists()) {
            return response()->json([
                'message' => 'No se puede eliminar el cliente porque tiene pedidos registrados.',
            ], 422);
        }

        $cliente->delete();

        return response()->json([
            'message' => 'Cliente eliminado correctamente.',
        ]);
    }
}