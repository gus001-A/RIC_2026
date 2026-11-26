<?php

namespace App\Support;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Cliente mínimo de la API de Gemini para Ricky.
 * La clave vive solo en el .env (GEMINI_API_KEY). Si no hay clave, la API tarda
 * o falla, devuelve null y Ricky sigue funcionando con sus reglas.
 */
class Gemini
{
    private const URL = 'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent';

    public static function disponible(): bool
    {
        return filled(config('services.gemini.key'));
    }

    /**
     * @param  string  $sistema  instrucciones de comportamiento
     * @param  string  $mensaje  lo que se le pide (con el contexto ya incluido)
     * @param  bool  $json  pedir la respuesta como JSON
     */
    public static function generar(string $sistema, string $mensaje, bool $json = false): ?string
    {
        if (! self::disponible()) {
            return null;
        }

        $modelos = array_values(array_unique(array_filter([config('services.gemini.model'), config('services.gemini.model_respaldo')])));
        $cuerpo = [
            'systemInstruction' => ['parts' => [['text' => $sistema]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $mensaje]]]],
            'generationConfig' => array_filter([
                'temperature' => 0.4,
                'maxOutputTokens' => 600,
                'responseMimeType' => $json ? 'application/json' : null,
            ]),
        ];

        foreach ($modelos as $modelo) {
            try {
                $r = Http::withHeaders(['x-goog-api-key' => config('services.gemini.key')])
                    ->when(config('services.gemini.ca_bundle'), fn ($h, $ca) => $h->withOptions(['verify' => $ca]))
                    ->timeout((int) config('services.gemini.timeout', 12))
                    ->acceptJson()
                    ->post(sprintf(self::URL, $modelo), $cuerpo);

                if ($r->successful()) {
                    $texto = collect($r->json('candidates.0.content.parts', []))->pluck('text')->filter()->implode('');

                    return trim($texto) !== '' ? trim($texto) : null;
                }
                // Saturado o sin cuota: se intenta con el modelo de respaldo.
                Log::warning('Gemini respondió '.$r->status()." con {$modelo}");
            } catch (Throwable $e) {
                Log::warning("Gemini no respondió con {$modelo}: ".$e->getMessage());
            }
        }

        return null;
    }

    /** Igual que generar() pero decodifica el JSON; null si no es JSON válido. */
    public static function json(string $sistema, string $mensaje): ?array
    {
        $texto = self::generar($sistema, $mensaje, true);
        if ($texto === null) {
            return null;
        }
        $texto = preg_replace('/^```(?:json)?\s*|\s*```$/', '', $texto);
        $datos = json_decode($texto, true);

        return is_array($datos) ? $datos : null;
    }
}
