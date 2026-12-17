<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Empleado;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class EmpleadoController extends Controller
{
    public function index(): JsonResponse
    {
        $empleados = Empleado::with('user')
            ->orderBy('nombre')
            ->get();

        return response()->json($empleados);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'password' => ['required', 'string', 'min:8'],
            'role' => ['required', 'in:admin,cajero'],
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'cedula' => ['required', 'string', 'max:20', 'unique:empleados,cedula'],
            'telefono' => ['required', 'string', 'max:25'],
            'activo' => ['sometimes', 'boolean'],
        ]);

        $empleado = DB::transaction(function () use ($data) {
            $user = User::create([
                'email' => strtolower(trim($data['email'])),
                'password' => $data['password'],
                'role' => $data['role'],
            ]);

            return Empleado::create([
                'user_id' => $user->id,
                'nombre' => ucfirst(strtolower(trim($data['nombre']))),
                'apellido' => ucfirst(strtolower(trim($data['apellido']))),
                'cedula' => trim($data['cedula']),
                'telefono' => trim($data['telefono']),
                'activo' => $data['activo'] ?? true,
            ]);
        });

        return response()->json($empleado->load('user'), 201);
    }

    public function update(Request $request, Empleado $empleado): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'email', 'max:255', 'unique:users,email,' . $empleado->user_id],
            'password' => ['nullable', 'string', 'min:8'],
            'role' => ['required', 'in:admin,cajero'],
            'nombre' => ['required', 'string', 'max:100'],
            'apellido' => ['required', 'string', 'max:100'],
            'cedula' => ['required', 'string', 'max:20', 'unique:empleados,cedula,' . $empleado->id],
            'telefono' => ['required', 'string', 'max:25'],
            'activo' => ['required', 'boolean'],
        ]);

        // Evitar que el admin logueado se bloquee o se quite el rol a sí mismo
        if ($empleado->user_id === $request->user()->id) {
            if (! $data['activo'] || $data['role'] !== 'admin') {
                return response()->json([
                    'message' => 'No puedes desactivar tu propia cuenta ni quitarte el rol de administrador.',
                ], 422);
            }
        }

        DB::transaction(function () use ($data, $empleado) {
            $userData = [
                'email' => strtolower(trim($data['email'])),
                'role' => $data['role'],
            ];

            if (! empty($data['password'])) {
                $userData['password'] = $data['password'];
            }

            $empleado->user->update($userData);

            $empleado->update([
                'nombre' => ucfirst(strtolower(trim($data['nombre']))),
                'apellido' => ucfirst(strtolower(trim($data['apellido']))),
                'cedula' => trim($data['cedula']),
                'telefono' => trim($data['telefono']),
                'activo' => $data['activo'],
            ]);

            // Si fue suspendido, revocar todas sus sesiones activas al instante
            if (! $data['activo']) {
                $empleado->user->tokens()->delete();
            }
        });

        return response()->json($empleado->fresh('user'));
    }

    public function destroy(Request $request, Empleado $empleado): JsonResponse
    {
        if ($empleado->user_id === $request->user()->id) {
            return response()->json([
                'message' => 'No puedes eliminar tu propio usuario.',
            ], 422);
        }

        DB::transaction(function () use ($empleado) {
            $empleado->user->tokens()->delete();
            $empleado->delete();
            $empleado->user->delete();
        });

        return response()->json([
            'message' => 'Empleado eliminado correctamente.',
        ]);
    }
}