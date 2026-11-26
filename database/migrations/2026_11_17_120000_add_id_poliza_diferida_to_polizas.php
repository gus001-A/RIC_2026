<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Las pólizas que se generan al abonar (ABO-…) o liquidar (LIQ-…) una póliza diferida
 * guardan de qué diferida vienen. Las que ya existían se ligan por el folio que trae
 * su referencia ("ABO-0284-…" → folio 0284 de la misma empresa).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('polizas', function (Blueprint $t) {
            $t->unsignedBigInteger('id_poliza_diferida')->nullable()->index();
        });

        $abonos = DB::table('polizas')
            ->where(fn ($q) => $q->where('referencia', 'like', 'ABO-%')->orWhere('referencia', 'like', 'LIQ-%'))
            ->get(['id', 'id_empresa', 'referencia']);
        foreach ($abonos as $p) {
            if (!preg_match('/^(?:ABO|LIQ)-([^-]+)-/', (string) $p->referencia, $m)) {
                continue;
            }
            $origen = DB::table('polizas')
                ->where('id_empresa', $p->id_empresa)->where('folio', $m[1])->where('id', '!=', $p->id)
                ->orderByDesc('es_por_pagar')->pluck('id');
            if ($origen->count() === 1) {
                DB::table('polizas')->where('id', $p->id)->update(['id_poliza_diferida' => $origen->first()]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('polizas', function (Blueprint $t) {
            $t->dropIndex(['id_poliza_diferida']);
            $t->dropColumn('id_poliza_diferida');
        });
    }
};
