<?php

namespace App\Http\Controllers;

use App\Support\Ricky;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Ricky: el asistente del sistema. Solo consulta y arma borradores; lo que se guarda pasa por las rutas de siempre. */
class AsistenteController extends Controller
{
    public function mensaje(Request $request): JsonResponse
    {
        $datos = $request->validate(['mensaje' => ['nullable', 'string', 'max:500']]);

        return response()->json((new Ricky($request->user()))->responder((string) ($datos['mensaje'] ?? '')));
    }

    public function resumen(Request $request): JsonResponse
    {
        return response()->json((new Ricky($request->user()))->resumen());
    }

    public function personas(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        return response()->json(mb_strlen($q) < 2 ? [] : (new Ricky($request->user()))->personas($q));
    }
}
