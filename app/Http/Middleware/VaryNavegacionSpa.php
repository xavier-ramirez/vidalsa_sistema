<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Las paginas HTML salen con `Vary: X-SPA-Navigate`; los JSON, ademas, con `Accept, X-Requested-With`.
 *
 * La MISMA URL responde distinto segun esa cabecera: la navegacion SPA recibe solo el
 * contenido del modulo y el navegador la pagina completa (layouts/estructura_base). Con
 * Vary, ninguna cache —la HTTP del navegador ni la de un service worker viejo— puede servir
 * la respuesta corta a quien pidio la pagina entera.
 */
class VaryNavegacionSpa
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        // La misma URL que es una pagina tambien responde datos (JSON) a quien los pide con
        // Accept/X-Requested-With (filtros, paginacion). Sin Vary en el JSON, el navegador lo
        // guardaba como "la" respuesta de esa URL y el boton Atras mostraba ese texto crudo.
        // Solo en el JSON: el service worker guarda las paginas para usar sin conexion bajo la
        // URL sola y las busca con la peticion del navegador (que si lleva Accept); con
        // Vary: Accept en el HTML ya no las encontraria.
        $tipo = (string) $response->headers->get('Content-Type');
        $sumar = str_contains($tipo, 'text/html') ? ['X-SPA-Navigate']
            : (str_contains($tipo, 'json') ? ['X-SPA-Navigate', 'Accept', 'X-Requested-With'] : []);
        if ($sumar) {
            // En UNA linea, junto con lo que ya traia (Vary: Sec-Fetch-Dest de las fotos, etc.).
            $response->setVary(implode(', ', array_unique(array_merge($response->getVary(), $sumar))));
        }

        return $response;
    }
}
