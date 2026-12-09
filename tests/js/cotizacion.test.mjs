// Cotizaciones: totales (iguales a los del servidor), catálogo pegado desde Excel y PDF con el diseño modelo.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as Q from '../../resources/js/data/cotizacion.js';

/** Estructura mínima de un PDF válido (sin dependencias): cabecera, tabla xref con desplazamientos correctos y fin. */
function checkPdf(latin) {
    assert.match(latin, /^%PDF-1\.\d/);
    assert.match(latin, /%%EOF\s*$/);
    const start = Number(/startxref\s+(\d+)/.exec(latin)[1]);
    assert.equal(latin.slice(start, start + 4), 'xref', 'startxref apunta a la tabla');
    const offsets = [...latin.slice(start).matchAll(/^(\d{10}) 00000 n/gm)].map((m) => Number(m[1]));
    assert.ok(offsets.length > 3);
    offsets.forEach((o, i) => assert.ok(latin.startsWith(`${i + 1} 0 obj`, o), `objeto ${i + 1} en su posición`));
}

test('totales: descuento por línea y general, impuesto y descuento total sobre el precio de lista', () => {
    const items = [
        { cantidad: 120, precio: 15000, precio_lista: 15000, descuento: 0 },
        { cantidad: 2, precio: 450000, descuento: 10 },
        { cantidad: 1, precio: 80000, precio_lista: 100000 }, // precio rebajado a mano = descuento
    ];
    const t = Q.totals(items, 5, 19, 'CLP');
    assert.deepEqual(t.items.map((i) => i.total), [1800000, 810000, 80000]);
    assert.equal(t.subtotal, 2690000);
    assert.equal(t.neto, 2555500);
    assert.equal(t.impuesto, 485545);
    assert.equal(t.total, 3041045);
    assert.equal(t.bruto, 1800000 + 900000 + 100000);
    assert.equal(t.descuentoPct, 8.73);
    assert.equal(t.descuentoGeneralMonto, 134500);

    const usd = Q.totals([{ cantidad: 3, precio: 19.99 }], 0, 0, 'USD');
    assert.equal(usd.total, 59.97);
    assert.equal(Q.totals([], 0, 19, 'CLP').descuentoPct, 0);
});

test('montos, impuesto por país y exento', () => {
    assert.equal(Q.money(1500000, 'CLP'), '$ 1.500.000');
    assert.equal(Q.money(1234.5, 'USD'), 'US$ 1.234,50');
    assert.equal(Q.money(10, 'PEN'), 'S/ 10,00');
    const imp = { CL: { nombre: 'IVA', pct: 19 }, PE: { nombre: 'IGV', pct: 18 } };
    assert.deepEqual(Q.taxFor(imp, 'PE', false), { nombre: 'IGV', pct: 18 });
    assert.deepEqual(Q.taxFor(imp, 'CL', true), { nombre: null, pct: 0 });
    assert.deepEqual(Q.taxFor(imp, 'PR', false), { nombre: null, pct: 0 });
});

test('catálogo pegado desde Excel: columnas por nombre, precios en formato chileno y problemas por fila', () => {
    const rows = [
        ['Código', 'Nombre', 'Descripción', 'Unidad', 'CLP', 'USD'],
        ['LIC-01', 'Licencia anual', 'Plataforma', 'licencia', '15.000', '16,50'],
        ['CAP-02', 'Capacitación', '', 'curso', '1.500.000', ''],
        ['', 'Sin código', '', '', '100', ''],
        ['', '', '', '', '', ''],
    ];
    const { productos, problemas } = Q.parseCatalog(rows, ['CLP', 'USD', 'PEN']);
    assert.deepEqual(productos.map((p) => [p.codigo, p.precios]), [['LIC-01', { CLP: 15000, USD: 16.5 }], ['CAP-02', { CLP: 1500000 }]]);
    assert.equal(productos[0].unidad, 'licencia');
    assert.equal(problemas.length, 1);
    assert.match(Q.parseCatalog([['Producto', 'Valor']], ['CLP']).problemas[0], /Código/);
});

test('PDF de la cotización: válido, A4, con logo JPEG, varias páginas y marca de borrador', async () => {
    // JPEG mínimo de 1×1 (gris)
    const jpeg = Uint8Array.from(Buffer.from('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k=', 'base64'));
    const items = Array.from({ length: 40 }, (_, i) => ({ codigo: `P-${i}`, descripcion: `Producto número ${i} con una descripción larga que ocupa más de una línea en la tabla`, cantidad: 1, precio: 1000 }));
    const base = {
        q: { folio: 'COT-2026-0007', estado: 'lista', fecha: '2026-11-04', moneda: 'CLP', items, descuento_general: 0, impuesto_nombre: 'IVA', impuesto_pct: 19, valida_hasta: '2026-12-04',
            privado: { atencion: 'Marta Soto', observaciones: 'Pago a 30 días', facturacion: { razon_social: 'Colegio Ñuñoa' }, despacho: {} } },
        cliente: { institucion: 'Colegio Ñuñoa', correo: 'a@b.cl' },
        emisor: { razon_social: 'Empresa Demo Ltda.', rut: '76.000.000-0', color: '#1f3a5f', acento: '#f5b335' },
        logo: { data: jpeg, width: 1, height: 1 }, vendedor: 'Beto',
    };
    const bytes = Q.buildQuotePdf(base);
    const latin = Buffer.from(bytes).toString('latin1');
    checkPdf(latin);
    assert.ok((latin.match(/\/Type \/Page /g) ?? []).length >= 2, 'muchos ítems pasan a otra página');
    assert.match(latin, /\/MediaBox \[0 0 595 842\]/, 'A4');
    assert.match(latin, /\/Subtype \/Image/);
    assert.match(latin, /COT-2026-0007/);
    assert.match(latin, /Colegio \xD1u\xF1oa/, 'acentos en WinAnsi');
    assert.doesNotMatch(latin, /BORRADOR/);

    const draft = Buffer.from(Q.buildQuotePdf({ ...base, q: { ...base.q, estado: 'borrador', items: items.slice(0, 2) }, logo: null })).toString('latin1');
    assert.match(draft, /BORRADOR/);
    assert.doesNotMatch(draft, /\/Subtype \/Image/);
    checkPdf(draft);
});

test('fichas técnicas: columna al pegar, enlaces clicables en el PDF (sin repetir) y URL escapada', async () => {
    const r = Q.parseCatalog([['Código', 'Nombre', 'CLP', 'Ficha técnica'], ['A', 'Prod A', '1000', 'https://s3.amazonaws.com/b/a.pdf'], ['B', 'Prod B', '2000', ''], ['C', 'Prod C', '3', 'http://x']], ['CLP']);
    assert.equal(r.productos[0].ficha_url, 'https://s3.amazonaws.com/b/a.pdf');
    assert.equal(r.productos[1].ficha_url, null);
    assert.ok(!('ficha_url' in r.productos[2]));
    assert.match(r.problemas[0], /Fila 4: .*https/);
    // sin la columna, no se toca la ficha que ya tenía
    assert.ok(!('ficha_url' in Q.parseCatalog([['Código', 'Nombre', 'CLP'], ['A', 'Prod A', '1']], ['CLP']).productos[0]));

    const items = [
        { codigo: 'A', descripcion: 'Prod A', cantidad: 1, precio: 1000, ficha_url: 'https://s3.amazonaws.com/b/ficha técnica (1).pdf' },
        { codigo: 'A', descripcion: 'Prod A', cantidad: 2, precio: 1000, ficha_url: 'https://s3.amazonaws.com/b/ficha técnica (1).pdf' },
        { codigo: 'B', descripcion: 'Prod B', cantidad: 1, precio: 5 },
    ];
    const q = { folio: 'COT-2026-0001', estado: 'lista', moneda: 'CLP', items, descuento_general: 0, impuesto_pct: 19, impuesto_nombre: 'IVA', valida_hasta: '2026-12-10', fecha: '2026-11-10', privado: {} };
    const latin = Buffer.from(Q.buildQuotePdf({ q, emisor: { razon_social: 'EE' } })).toString('latin1');
    checkPdf(latin);
    assert.equal((latin.match(/\/Subtype \/Link/g) ?? []).length, 1, 'un enlace por ficha distinta');
    assert.match(latin, /\/Annots \[\d+ 0 R\]/);
    assert.ok(latin.includes('/URI (https://s3.amazonaws.com/b/ficha%20t%C3%A9cnica%20\\(1\\).pdf)'));
    assert.ok(latin.includes('FICHAS T'));
    // sin fichas, sin sección ni enlaces
    const plain = Buffer.from(Q.buildQuotePdf({ q: { ...q, items: [items[2]] }, emisor: {} })).toString('latin1');
    assert.ok(!plain.includes('/Annots') && !plain.includes('FICHAS T'));
});
