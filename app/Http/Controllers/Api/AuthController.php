<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::with('empleado')->where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'message' => 'Correo o contraseña incorrectos.',
            ], 401);
        }

        if (! $user->empleado || ! $user->empleado->activo) {
            return response()->json([
                'message' => 'Tu cuenta de empleado se encuentra suspendida.',
            ], 403);
        }

        $token = $user->createToken('juanchos-pos')->plainTextToken;

        return response()->json([
            'token' => $token,
            'user' => $this->formatearUsuario($user),
        ]);
    }

    public function me(Request $request): JsonResponse
    {
        $user = $request->user()->load('empleado');

        if (! $user->empleado || ! $user->empleado->activo) {
            $user->tokens()->delete();

            return response()->json([
                'message' => 'Tu cuenta de empleado se encuentra suspendida.',
            ], 403);
        }

        return response()->json($this->formatearUsuario($user));
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
        ]);
    }

    private function formatearUsuario(User $user): array
    {
        return [
            'id' => $user->id,
            'email' => $user->email,
            'role' => $user->role,
            'rol' => $user->role,
            'nombre' => trim($user->empleado->nombre . ' ' . $user->empleado->apellido),
            'telefono' => $user->empleado->telefono,
            'direccion' => null,
            'empleado' => [
                'id' => $user->empleado->id,
                'nombre' => $user->empleado->nombre,
                'apellido' => $user->empleado->apellido,
                'cedula' => $user->empleado->cedula,
                'telefono' => $user->empleado->telefono,
            ],
        ];
    }
}
