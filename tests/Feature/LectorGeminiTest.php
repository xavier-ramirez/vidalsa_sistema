<?php

namespace Tests\Feature;

use App\Services\LectorGemini;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Gemini quedó apagado (09-12-2026): aunque haya clave en el .env, no sale ninguna consulta
 * ni ningún PDF hacia Google.
 */
class LectorGeminiTest extends TestCase
{
    public function test_con_clave_en_el_env_igual_no_sale_nada(): void
    {
        Http::fake();
        Http::preventStrayRequests();
        config(['services.gemini.key' => 'clave-puesta-por-error']);

        $ia = app(LectorGemini::class);

        $this->assertFalse($ia->disponible());
        $this->assertSame(0, $ia->restantesHoy());
        $this->assertNull($ia->leer("%PDF-1.4\n%%EOF", 3, 'propiedad'));
        $this->assertNull($ia->preguntarJson('¿qué columna es la fecha?'));
        Http::assertNothingSent();
    }
}
