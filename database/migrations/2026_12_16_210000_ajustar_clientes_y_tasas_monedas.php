<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clientes', function (Blueprint $table) {
            if (! Schema::hasColumn('clientes', 'cedula')) {
                $table->string('cedula', 20)->nullable()->unique()->after('apellido');
            }
            $table->string('apellido', 150)->nullable()->change();
        });

        Schema::table('tasas_monedas', function (Blueprint $table) {
            if (! Schema::hasColumn('tasas_monedas', 'activa')) {
                $table->boolean('activa')->default(false)->after('fuente');
            }
        });

        if (! DB::table('tasas_monedas')->where('activa', true)->exists()) {
            $ultimaId = DB::table('tasas_monedas')->orderByDesc('fecha')->orderByDesc('id')->value('id');
            if ($ultimaId) {
                DB::table('tasas_monedas')->where('id', $ultimaId)->update(['activa' => true]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('tasas_monedas', function (Blueprint $table) {
            if (Schema::hasColumn('tasas_monedas', 'activa')) {
                $table->dropColumn('activa');
            }
        });

        DB::table('clientes')->whereNull('apellido')->update(['apellido' => '']);

        Schema::table('clientes', function (Blueprint $table) {
            if (Schema::hasColumn('clientes', 'cedula')) {
                $table->dropUnique(['cedula']);
                $table->dropColumn('cedula');
            }
            $table->string('apellido', 150)->nullable(false)->change();
        });
    }
};
