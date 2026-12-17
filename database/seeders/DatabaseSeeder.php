<?php

namespace Database\Seeders;

use App\Models\Categoria;
use App\Models\Configuracion;
use App\Models\Empleado;
use App\Models\MetodoPago;
use App\Models\Producto;
use App\Models\TasaMoneda;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        $admin = User::create([
            'email' => 'admin@juanchos.com',
            'password' => 'admin1234',
            'role' => 'admin',
        ]);

        Empleado::create([
            'user_id' => $admin->id,
            'nombre' => 'Juan',
            'apellido' => 'Admin',
            'cedula' => '14111111',
            'telefono' => '04241111111',
            'activo' => true,
        ]);

        Configuracion::create([
            'clave' => 'costo_delivery_usd',
            'valor' => '2.00',
            'descripcion' => 'Costo fijo de delivery en USD',
        ]);

        $metodos = [
            ['nombre' => 'Efectivo USD', 'moneda' => 'USD', 'requiere_referencia' => false],
            ['nombre' => 'Efectivo Bs', 'moneda' => 'Bs', 'requiere_referencia' => false],
            ['nombre' => 'Pago móvil', 'moneda' => 'Bs', 'requiere_referencia' => true],
            ['nombre' => 'Transferencia', 'moneda' => 'Bs', 'requiere_referencia' => true],
            ['nombre' => 'Zelle', 'moneda' => 'USD', 'requiere_referencia' => true],
        ];

        foreach ($metodos as $metodo) {
            MetodoPago::create($metodo);
        }

        TasaMoneda::create([
            'fecha' => now()->toDateString(),
            'valor_bs' => 52.5000,
            'fuente' => 'BCV',
            'registrada_por' => $admin->id,
        ]);

        $hamburguesas = Categoria::create([
            'nombre' => 'Hamburguesas',
            'descripcion' => 'Hamburguesas artesanales a la parrilla',
        ]);

        Producto::create([
        'categoria_id' => $hamburguesas->id,
        'nombre' => "Juancho's Clásica",
        'precio_usd' => 5.50,
        'descripcion' => 'Carne de res 150g, queso amarillo, tocineta, vegetales y salsas de la casa',
        'disponible' => true,
        ]);

        Producto::create([
        'categoria_id' => $hamburguesas->id,
        'nombre' => "Juancho's Doble",
        'precio_usd' => 8.00,
        'descripcion' => 'Doble carne 300g, doble queso cheddar, tocineta crocante y cebolla caramelizada',
        'disponible' => true,
        ]);

    }
}
