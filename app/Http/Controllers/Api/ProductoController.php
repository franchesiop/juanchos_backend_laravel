<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Producto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ProductoController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Producto::with('categoria')->orderBy('nombre');

        if ($request->filled('categoria_id')) {
            $query->where('categoria_id', $request->categoria_id);
        }

        if ($request->boolean('solo_disponibles')) {
            $query->where('disponible', true);
        }

        $productos = $query->get()->map(function (Producto $producto) {
            $producto->imagen_url = $producto->imagen
                ? asset('storage/' . $producto->imagen)
                : null;
            return $producto;
        });

        return response()->json($productos);
    }

    public function store(Request $request): JsonResponse
    {
        $this->normalizarDisponible($request);

        $data = $request->validate([
            'categoria_id' => ['required', 'exists:categorias,id'],
            'nombre' => ['required', 'string', 'max:150'],
            'precio_usd' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'imagen' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'disponible' => ['sometimes', 'boolean'],
        ]);

        if ($request->hasFile('imagen')) {
            $data['imagen'] = $request->file('imagen')->store('productos', 'public');
        }

        $producto = Producto::create($data)->load('categoria');
        $producto->imagen_url = $producto->imagen ? asset('storage/' . $producto->imagen) : null;

        return response()->json($producto, 201);
    }

    public function update(Request $request, Producto $producto): JsonResponse
    {
        $this->normalizarDisponible($request);

        $data = $request->validate([
            'categoria_id' => ['required', 'exists:categorias,id'],
            'nombre' => ['required', 'string', 'max:150'],
            'precio_usd' => ['required', 'numeric', 'min:0', 'max:999999.99'],
            'descripcion' => ['nullable', 'string', 'max:1000'],
            'imagen' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:2048'],
            'disponible' => ['sometimes', 'boolean'],
        ]);

        if ($request->hasFile('imagen')) {
            if ($producto->imagen && Storage::disk('public')->exists($producto->imagen)) {
                Storage::disk('public')->delete($producto->imagen);
            }
            $data['imagen'] = $request->file('imagen')->store('productos', 'public');
        }

        $producto->update($data);
        $producto->load('categoria');
        $producto->imagen_url = $producto->imagen ? asset('storage/' . $producto->imagen) : null;

        return response()->json($producto);
    }

    public function destroy(Producto $producto): JsonResponse
    {
        $producto->delete(); // SoftDelete: conserva el registro histórico para detalle_pedidos

        return response()->json([
            'message' => 'Producto eliminado correctamente.',
        ]);
    }

    private function normalizarDisponible(Request $request): void
    {
        if ($request->has('disponible')) {
            $valor = filter_var($request->input('disponible'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($valor !== null) {
                $request->merge(['disponible' => $valor]);
            }
        }
    }

    public function cambiarDisponibilidad(Request $request, Producto $producto): JsonResponse
    {
        $this->normalizarDisponible($request);

        $data = $request->validate([
            'disponible' => ['required', 'boolean'],
        ]);

        $producto->update(['disponible' => $data['disponible']]);
        $producto->load('categoria');
        $producto->imagen_url = $producto->imagen ? asset('storage/' . $producto->imagen) : null;

        return response()->json($producto);
    }
}
