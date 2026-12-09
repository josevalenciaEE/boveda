<?php

namespace Tests\Unit;

use App\Services\MercadoPublico\BusquedaNatural;
use App\Services\MercadoPublico\MercadoPublicoService;
use PHPUnit\Framework\TestCase;

/** Heurísticas de texto del módulo Mercado Público (sin base de datos ni red). */
class MercadoPublicoTextoTest extends TestCase
{
    public function test_quitar_tildes_is_utf8_safe(): void
    {
        $this->assertSame('aeiouAEIOUnNuU', BusquedaNatural::quitarTildes('áéíóúÁÉÍÓÚñÑüÜ'));
        $this->assertSame('Nunoa', BusquedaNatural::quitarTildes('Ñuñoa'));
        // la forma de dos strings rompe UTF-8 (motivo del bug documentado en DidaxiaHub)
        $this->assertNotSame('ae', strtr('áé', 'áéíóúÁÉÍÓÚñÑüÜ', 'aeiouAEIOUnNuU'));
    }

    public function test_natural_language_intent_and_product(): void
    {
        $this->assertSame(['producto' => 'arroz', 'intent' => 'territoriales'], BusquedaNatural::interpretar('Dónde se vende más arroz'));
        $this->assertSame(['producto' => 'notebook', 'intent' => 'compradores'], BusquedaNatural::interpretar('¿Quién compra notebooks?'));
        $this->assertSame(['producto' => 'pintura', 'intent' => 'competitivas'], BusquedaNatural::interpretar('Quién se adjudica pintura'));
        $this->assertSame(['producto' => 'silla ergonómica', 'intent' => 'basicas'], BusquedaNatural::interpretar('sillas ergonómicas'));
        // si todo eran palabras vacías, se busca el texto original
        $this->assertSame('¿dónde?', BusquedaNatural::interpretar('¿dónde?')['producto']);
    }

    public function test_singularize_keeps_short_words(): void
    {
        $this->assertSame('mes', BusquedaNatural::singularizar('mes'));
        $this->assertSame('gas', BusquedaNatural::singularizar('gas'));
        $this->assertSame('computador', BusquedaNatural::singularizar('computadores'));
    }

    public function test_rut_and_buyer_type(): void
    {
        $this->assertSame('76111222K', MercadoPublicoService::normalizarRut('76.111.222-k'));
        $this->assertNull(MercadoPublicoService::normalizarRut('  '));
        $this->assertSame('Municipalidad', MercadoPublicoService::clasificarTipoComprador('Ilustre Municipalidad de Maipú'));
        $this->assertSame('Salud', MercadoPublicoService::clasificarTipoComprador('HOSPITAL DR. GUSTAVO FRICKE'));
        $this->assertSame('Educación', MercadoPublicoService::clasificarTipoComprador('Servicio Local de Educación Pública Barrancas'));
        $this->assertSame('Otros', MercadoPublicoService::clasificarTipoComprador(null));
    }
}
