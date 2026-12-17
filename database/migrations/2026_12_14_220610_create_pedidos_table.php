<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('pedidos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo_seguimiento', 15)->unique();
            $table->foreignId('cliente_id')->constrained('clientes')->restrictOnDelete();
            $table->enum('origen', ['web', 'caja'])->default('web');
            $table->foreignId('creado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->enum('tipo_entrega', ['retiro', 'delivery'])->default('retiro');
            $table->text('direccion_entrega')->nullable();
            $table->text('notas')->nullable();
            $table->enum('estado', ['pendiente', 'preparando', 'listo', 'en_camino', 'entregado', 'cancelado'])->default('pendiente');
            $table->decimal('tasa_cambio', 12, 4);
            $table->decimal('subtotal_usd', 10, 2);
            $table->decimal('costo_delivery_usd', 10, 2)->default(0.00);
            $table->decimal('total_usd', 10, 2);
            $table->decimal('total_bs', 14, 2);
            $table->foreignId('cancelado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('cancelado_at')->nullable();
            $table->string('motivo_cancelacion', 255)->nullable();
            $table->timestamps();

            $table->index(['estado', 'created_at'], 'idx_pedidos_estado_fecha');
        });

        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_origen CHECK ((origen = 'web' AND creado_por IS NULL) OR (origen = 'caja' AND creado_por IS NOT NULL))");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_delivery_dir CHECK (tipo_entrega = 'retiro' OR direccion_entrega IS NOT NULL)");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_delivery_costo CHECK (tipo_entrega = 'delivery' OR costo_delivery_usd = 0)");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_tasa CHECK (tasa_cambio > 0)");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_totales CHECK (subtotal_usd >= 0 AND costo_delivery_usd >= 0 AND total_usd >= 0 AND total_bs >= 0)");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_total_suma CHECK (total_usd = subtotal_usd + costo_delivery_usd)");
        DB::statement("ALTER TABLE pedidos ADD CONSTRAINT chk_pedidos_cancelacion CHECK (estado <> 'cancelado' OR (motivo_cancelacion IS NOT NULL AND cancelado_at IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pedidos');
    }
};
