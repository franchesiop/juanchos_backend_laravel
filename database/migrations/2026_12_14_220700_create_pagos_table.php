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
        Schema::create('pagos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pedido_id')->constrained('pedidos')->restrictOnDelete();
            $table->foreignId('metodo_pago_id')->constrained('metodos_pago')->restrictOnDelete();
            $table->decimal('monto_recibido', 14, 2);
            $table->decimal('monto_usd', 10, 2);
            $table->decimal('vuelto_monto', 14, 2)->default(0.00);
            $table->enum('vuelto_moneda', ['USD', 'Bs'])->nullable();
            $table->decimal('vuelto_usd', 10, 2)->default(0.00);
            $table->string('referencia', 100)->nullable();
            $table->string('emisor', 100)->nullable();
            $table->enum('estado', ['pendiente', 'verificado', 'rechazado', 'reembolsado'])->default('pendiente');
            $table->foreignId('revisado_por')->nullable()->constrained('users')->restrictOnDelete();
            $table->dateTime('revisado_at')->nullable();
            $table->timestamps();

            $table->index('estado', 'idx_pagos_estado');
            $table->index('created_at', 'idx_pagos_created');
        });
        DB::statement("
                    ALTER TABLE pagos
                    ADD COLUMN referencia_activa VARCHAR(150) GENERATED ALWAYS AS (
                        CASE WHEN referencia IS NOT NULL AND estado <> 'rechazado'
                             THEN CONCAT(metodo_pago_id, ':', referencia)
                        END
                    ) STORED,
                    ADD UNIQUE KEY uq_pagos_referencia_activa (referencia_activa)
                ");
                DB::statement("ALTER TABLE pagos ADD CONSTRAINT chk_pagos_montos CHECK (monto_recibido > 0 AND monto_usd > 0 AND vuelto_monto >= 0 AND vuelto_usd >= 0)");
                DB::statement("ALTER TABLE pagos ADD CONSTRAINT chk_pagos_vuelto CHECK ((vuelto_monto = 0 AND vuelto_moneda IS NULL AND vuelto_usd = 0) OR (vuelto_monto > 0 AND vuelto_moneda IS NOT NULL))");
                DB::statement("ALTER TABLE pagos ADD CONSTRAINT chk_pagos_revision CHECK (estado = 'pendiente' OR (revisado_por IS NOT NULL AND revisado_at IS NOT NULL))");
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('pagos');
    }
};
