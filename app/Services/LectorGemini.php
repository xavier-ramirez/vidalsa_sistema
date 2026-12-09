<?php

namespace App\Services;

/**
 * Lector con IA de Google (Gemini): APAGADO, sin conexión posible.
 *
 * Se quitó el 09-12-2026 por pedido del cliente: la clave era de plan gratis y Google puede usar lo
 * que se le manda. Aquí se le mandaban PDFs enteros de títulos y pólizas, con datos de personas.
 * Esta clase ya no tiene dirección, clave ni cliente HTTP: aunque alguien ponga GEMINI_API_KEY en el
 * .env, no sale nada.
 *
 * Se deja con sus métodos públicos porque la carga masiva, la revisión de la noche y la
 * importación de gasoil ya sabían trabajar "sin IA": preguntan disponible() y siguen con la
 * lectura de Drive y las reglas escritas (lo dudoso queda para revisar a mano).
 */
class LectorGemini
{
    /** Nunca hay IA. */
    public function disponible(): bool
    {
        return false;
    }

    /** No lee nada: el que llama sigue como si la IA no existiera. */
    public function leer(string $pdf, int $intentos = 3, ?string $esperado = null): ?array
    {
        return null;
    }

    /** No pregunta nada. */
    public function preguntarJson(string $instruccion, int $intentos = 2): ?array
    {
        return null;
    }

    /** Sin cupo: nadie intenta mandar documentos. */
    public function restantesHoy(): int
    {
        return 0;
    }
}
