<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * /foto-login (routes/web.php): solo para un <img> de la propia web —o ese mismo <img> reenviado
 * por el Service Worker— y sin quedarse vieja: no-cache + ETag, 304 si no cambió.
 */
class FotoLoginRutaTest extends TestCase
{
    private string $url;

    protected function setUp(): void
    {
        parent::setUp();
        $foto = glob(resource_path('fotos_login/*.webp'))[0] ?? null;
        $this->assertNotNull($foto, 'no hay fotos en resources/fotos_login');
        $this->url = '/foto-login/' . basename($foto, '.webp');
    }

    private function pedir(string $dest, string $modo, string $sitio = 'same-origin', array $mas = [])
    {
        return $this->get($this->url, ['Sec-Fetch-Dest' => $dest, 'Sec-Fetch-Mode' => $modo, 'Sec-Fetch-Site' => $sitio] + $mas);
    }

    public function test_la_entrega_al_img_y_al_service_worker(): void
    {
        $this->pedir('image', 'no-cors')->assertOk();
        $this->pedir('empty', 'no-cors')->assertOk();
    }

    public function test_rechaza_enlace_directo_otro_sitio_y_fetch_en_modo_cors(): void
    {
        $this->pedir('document', 'navigate')->assertNotFound();
        $this->pedir('image', 'no-cors', 'cross-site')->assertNotFound();
        $this->pedir('empty', 'cors')->assertNotFound();
        $this->get($this->url)->assertNotFound();
    }

    public function test_no_se_queda_vieja_en_el_navegador(): void
    {
        $r = $this->pedir('image', 'no-cors');
        $this->assertStringContainsString('no-cache', $r->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('max-age', (string) $r->headers->get('Cache-Control'));
        $etag = $r->headers->get('ETag');
        $this->assertNotEmpty($etag);

        $this->assertSame(304, $this->pedir('image', 'no-cors', 'same-origin', ['If-None-Match' => $etag])->getStatusCode());
        $this->assertSame(200, $this->pedir('image', 'no-cors', 'same-origin', ['If-None-Match' => '"otra"'])->getStatusCode());
    }
}
