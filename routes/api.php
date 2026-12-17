<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CategoriaController;
use App\Http\Controllers\Api\ClienteController;
use App\Http\Controllers\Api\ConfiguracionController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\EmpleadoController;
use App\Http\Controllers\Api\MetodoPagoController;
use App\Http\Controllers\Api\PagoController;
use App\Http\Controllers\Api\PedidoController;
use App\Http\Controllers\Api\ProductoController;
use App\Http\Controllers\Api\TasaMonedaController;
use App\Http\Controllers\Api\TiendaPedidoController;
use Illuminate\Support\Facades\Route;

// Rutas públicas (Tienda Web y Login)
Route::post('/login', [AuthController::class, 'login']);
Route::post('/auth/login', [AuthController::class, 'login']);
Route::get('/categorias', [CategoriaController::class, 'index']);
Route::get('/productos', [ProductoController::class, 'index']);
Route::get('/tasa-actual', [TasaMonedaController::class, 'actual']);
Route::get('/metodos-pago', [MetodoPagoController::class, 'index']);
Route::get('/configuraciones', [ConfiguracionController::class, 'index']);

// Tienda pública (Catálogo, checkout y rastreo)
Route::get('/tienda/catalogo', [TiendaPedidoController::class, 'catalogo']);
Route::get('/tienda/metodos-pago', [TiendaPedidoController::class, 'metodosPago']);
Route::post('/tienda/pedidos', [TiendaPedidoController::class, 'store']);
Route::get('/tienda/pedidos/{codigo}', [TiendaPedidoController::class, 'show']);

// Rutas protegidas (Panel /admin)
Route::middleware('auth:sanctum')->group(function () {
    Route::get('/me', [AuthController::class, 'me']);
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    // Categorías
    Route::post('/categorias', [CategoriaController::class, 'store']);
    Route::put('/categorias/{categoria}', [CategoriaController::class, 'update']);
    Route::delete('/categorias/{categoria}', [CategoriaController::class, 'destroy']);

    // Productos
    Route::post('/productos', [ProductoController::class, 'store']);
    Route::put('/productos/{producto}', [ProductoController::class, 'update']);
    Route::patch('/productos/{producto}/disponibilidad', [ProductoController::class, 'cambiarDisponibilidad']);
    Route::delete('/productos/{producto}', [ProductoController::class, 'destroy']);

    // Tasas de cambio (legacy + panel React)
    Route::get('/tasas', [TasaMonedaController::class, 'index']);
    Route::post('/tasas', [TasaMonedaController::class, 'store']);
    Route::get('/tasas-monedas', [TasaMonedaController::class, 'indexPanel']);
    Route::post('/tasas-monedas', [TasaMonedaController::class, 'storePanel']);
    Route::put('/tasas-monedas/{tasaMoneda}', [TasaMonedaController::class, 'updatePanel']);
    Route::patch('/tasas-monedas/{tasaMoneda}/activar', [TasaMonedaController::class, 'activar']);
    Route::delete('/tasas-monedas/{tasaMoneda}', [TasaMonedaController::class, 'destroyPanel']);

    // Métodos de pago
    Route::post('/metodos-pago', [MetodoPagoController::class, 'store']);
    Route::put('/metodos-pago/{metodoPago}', [MetodoPagoController::class, 'update']);
    Route::patch('/metodos-pago/{metodoPago}/estado', [MetodoPagoController::class, 'cambiarEstado']);
    Route::delete('/metodos-pago/{metodoPago}', [MetodoPagoController::class, 'destroy']);

    // Configuraciones globales
    Route::put('/configuraciones/{clave}', [ConfiguracionController::class, 'update']);

    // Clientes (Accesible para admin y cajeros)
    Route::get('/clientes', [ClienteController::class, 'index']);
    Route::post('/clientes', [ClienteController::class, 'store']);
    Route::put('/clientes/{cliente}', [ClienteController::class, 'update']);
    Route::delete('/clientes/{cliente}', [ClienteController::class, 'destroy']);

    // Pedidos y Caja
    Route::get('/pedidos', [PedidoController::class, 'index']);
    Route::post('/pedidos', [PedidoController::class, 'store']);
    Route::get('/pedidos/{pedido}', [PedidoController::class, 'show']);
    Route::patch('/pedidos/{pedido}/estado', [PedidoController::class, 'cambiarEstado']);
    Route::patch('/pedidos/{pedido}/pago', [PagoController::class, 'cambiarEstadoPorPedido']);
    Route::post('/pedidos/{pedido}/pagos', [PagoController::class, 'storeParaPedido']);

    // Pagos y conciliación
    Route::get('/pagos', [PagoController::class, 'index']);
    Route::post('/pagos', [PagoController::class, 'store']);
    Route::patch('/pagos/{pago}/estado', [PagoController::class, 'cambiarEstado']);

    // Dashboard y reportes
    Route::get('/dashboard', [DashboardController::class, 'index']);

    // Empleados (Solo administradores)
    Route::middleware('role:admin')->group(function () {
        Route::get('/empleados', [EmpleadoController::class, 'index']);
        Route::post('/empleados', [EmpleadoController::class, 'store']);
        Route::put('/empleados/{empleado}', [EmpleadoController::class, 'update']);
        Route::delete('/empleados/{empleado}', [EmpleadoController::class, 'destroy']);
    });
});
