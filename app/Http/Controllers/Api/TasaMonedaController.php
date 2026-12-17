<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TasaMoneda;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class TasaMonedaController extends Controller
{
    public function actual(): JsonResponse
    {
        $tasa = $this->obtenerActiva();

        if (! $tasa) {
            return response()->json([
                'message' => 'No hay ninguna tasa de cambio registrada.',
            ], 404);
        }

        return response()->json($tasa);
    }

    public function index(): JsonResponse
    {
        $tasas = TasaMoneda::with('registradaPor.empleado')
            ->orderByDesc('activa')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(30)
            ->get();

        return response()->json($tasas);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'fecha' => ['required', 'date'],
            'valor_bs' => ['required', 'numeric', 'gt:0', 'max:99999999.9999'],
            'fuente' => ['required', 'string', 'max:50'],
        ]);

        $tasa = DB::transaction(function () use ($data, $request) {
            TasaMoneda::query()->update(['activa' => false]);

            return TasaMoneda::updateOrCreate(
                ['fecha' => $data['fecha']],
                [
                    'valor_bs' => $data['valor_bs'],
                    'fuente' => $this->normalizarFuente($data['fuente']),
                    'activa' => true,
                    'registrada_por' => $request->user()->id,
                ]
            );
        });

        return response()->json($tasa->load('registradaPor.empleado'), 201);
    }

    public function indexPanel(): JsonResponse
    {
        $activa = $this->obtenerActiva();
        $activaId = $activa?->id;

        $tasas = TasaMoneda::orderByDesc('activa')
            ->orderByDesc('fecha')
            ->orderByDesc('id')
            ->limit(50)
            ->get()
            ->map(fn (TasaMoneda $t) => $this->formatearTasa($t, $activaId))
            ->values();

        return response()->json(['data' => $tasas]);
    }

    public function storePanel(Request $request): JsonResponse
    {
        $data = $request->validate([
            'moneda' => ['nullable', 'string', 'max:10'],
            'valor' => ['required_without:valor_bs', 'nullable', 'numeric', 'gt:0', 'max:99999999.9999'],
            'valor_bs' => ['required_without:valor', 'nullable', 'numeric', 'gt:0', 'max:99999999.9999'],
            'fecha' => ['nullable', 'date'],
            'fuente' => ['nullable', 'string', 'max:50'],
            'activa' => ['sometimes', 'boolean'],
        ]);

        $valor = $data['valor'] ?? $data['valor_bs'];
        $fecha = $data['fecha'] ?? now()->toDateString();
        $fuente = $this->normalizarFuente($data['fuente'] ?? 'BCV');
        $marcarActiva = array_key_exists('activa', $data) ? (bool) $data['activa'] : true;

        $tasa = DB::transaction(function () use ($fecha, $valor, $fuente, $marcarActiva, $request) {
            if ($marcarActiva) {
                TasaMoneda::query()->update(['activa' => false]);
            }

            return TasaMoneda::create([
                'fecha' => $fecha,
                'valor_bs' => $valor,
                'fuente' => $fuente,
                'activa' => $marcarActiva,
                'registrada_por' => $request->user()->id,
            ]);
        });

        $activaId = $this->obtenerActiva()?->id;

        return response()->json(['data' => $this->formatearTasa($tasa, $activaId)], 201);
    }

    public function updatePanel(Request $request, TasaMoneda $tasaMoneda): JsonResponse
    {
        $data = $request->validate([
            'moneda' => ['nullable', 'string', 'max:10'],
            'valor' => ['nullable', 'numeric', 'gt:0', 'max:99999999.9999'],
            'valor_bs' => ['nullable', 'numeric', 'gt:0', 'max:99999999.9999'],
            'fecha' => ['nullable', 'date'],
            'fuente' => ['nullable', 'string', 'max:50'],
            'activa' => ['sometimes', 'boolean'],
        ]);

        DB::transaction(function () use ($data, $tasaMoneda) {
            if (($data['activa'] ?? false) === true) {
                TasaMoneda::whereKeyNot($tasaMoneda->id)->update(['activa' => false]);
            }

            $cambios = [];
            if (isset($data['valor']) || isset($data['valor_bs'])) {
                $cambios['valor_bs'] = $data['valor'] ?? $data['valor_bs'];
            }
            if (isset($data['fecha'])) {
                $cambios['fecha'] = $data['fecha'];
            }
            if (isset($data['fuente'])) {
                $cambios['fuente'] = $this->normalizarFuente($data['fuente']);
            }
            if (array_key_exists('activa', $data)) {
                $cambios['activa'] = (bool) $data['activa'];
            }

            if (! empty($cambios)) {
                $tasaMoneda->update($cambios);
            }
        });

        $activaId = $this->obtenerActiva()?->id;

        return response()->json(['data' => $this->formatearTasa($tasaMoneda->fresh(), $activaId)]);
    }

    public function activar(TasaMoneda $tasaMoneda): JsonResponse
    {
        DB::transaction(function () use ($tasaMoneda) {
            TasaMoneda::query()->update(['activa' => false]);
            $tasaMoneda->update(['activa' => true]);
        });

        return response()->json(['data' => $this->formatearTasa($tasaMoneda->fresh(), $tasaMoneda->id)]);
    }

    public function destroyPanel(TasaMoneda $tasaMoneda): JsonResponse
    {
        if ($tasaMoneda->activa || TasaMoneda::count() <= 1) {
            return response()->json([
                'message' => 'No puedes eliminar la tasa activa o la única tasa registrada.',
            ], 422);
        }

        $tasaMoneda->delete();

        return response()->json(['message' => 'Tasa eliminada correctamente.']);
    }

    private function obtenerActiva(): ?TasaMoneda
    {
        return TasaMoneda::where('activa', true)->orderByDesc('id')->first()
            ?? TasaMoneda::orderByDesc('fecha')->orderByDesc('id')->first();
    }

    private function normalizarFuente(string $fuente): string
    {
        return strcasecmp(trim($fuente), 'BCV') === 0 ? 'BCV' : 'Manual';
    }

    private function formatearTasa(TasaMoneda $tasa, ?int $activaId = null): array
    {
        $valor = (float) $tasa->valor_bs;

        return [
            'id' => $tasa->id,
            'moneda' => 'USD',
            'fecha' => $tasa->fecha?->toDateString(),
            'valor_bs' => $valor,
            'valor' => $valor,
            'tasa' => $valor,
            'fuente' => $tasa->fuente,
            'activa' => $activaId !== null ? ($tasa->id === $activaId) : (bool) $tasa->activa,
            'registrada_por' => $tasa->registrada_por,
            'created_at' => $tasa->created_at?->toISOString(),
            'updated_at' => $tasa->updated_at?->toISOString(),
        ];
    }
}
