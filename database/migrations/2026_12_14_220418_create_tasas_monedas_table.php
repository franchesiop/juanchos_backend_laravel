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
        Schema::create('tasas_monedas', function (Blueprint $table) {
            $table->id();
            $table->date('fecha')->index();
            $table->decimal('valor_bs', 12, 4);
            $table->enum('fuente', ['BCV', 'Manual'])->default('BCV');
            $table->foreignId('registrada_por')->nullable()->constrained('users')->restrictOnDelete();
            
            $table->timestamps();
        });
        DB::statement('ALTER TABLE tasas_monedas ADD CONSTRAINT chk_tasa_positiva CHECK (valor_bs > 0)');
        
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('tasas_monedas');
    }
};
