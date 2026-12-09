// Búsqueda de personas (derechos del titular) y certificado PDF.
// Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { criteriaFrom, detectKind, excludedBy, matchRecord } from '../../resources/js/data/personas.js';
import { buildDocPdf } from '../../resources/js/data/certificado.js';

test('detecta qué se escribió en el buscador', () => {
    assert.equal(detectKind('Ejemplo@Gmail.com'), 'correo');
    assert.equal(detectKind('12.345.678-5'), 'rut');
    assert.equal(detectKind('+56 9 8765 4321'), 'telefono');
    assert.equal(detectKind('José Muñoz'), 'texto');
    // solo dígitos: puede ser RUT sin formato o teléfono; se buscan ambos
    assert.deepEqual(criteriaFrom('123456785').map((c) => c.kind), ['rut', 'telefono']);
    assert.deepEqual(criteriaFrom('ab'), [], 'muy corto');
});

test('coincide por correo, RUT, teléfono y nombre sin importar formato, mayúsculas ni tildes', () => {
    const c = criteriaFrom({ nombre: 'José Muñoz', correo: 'jose@x.cl', rut: '12345678-5', telefono: '+56 9 8765 4321' });
    const r = matchRecord({ nombre: 'JOSE', apellido: 'munoz', correo: ' Jose@X.cl', celular: '987654321', rut: '12.345.678-5' }, c);
    assert.deepEqual(r.map((x) => `${x.kind}:${x.field}`), ['correo:correo', 'rut:rut', 'telefono:celular', 'texto:*']);
    assert.deepEqual(matchRecord({ correo: 'jose@x.cl.ar' }, criteriaFrom('jose@x.cl')), [], 'correo completo: igualdad exacta');
    assert.equal(matchRecord({ comentarios: 'escribir a jose@x.cl el lunes' }, criteriaFrom('jose@x.cl'))[0].field, 'comentarios');
    assert.deepEqual(matchRecord({ telefono: '2222 1111' }, criteriaFrom('+56 9 8765 4321')), []);
    const weak = matchRecord({ nombre: 'José Muñoz' }, criteriaFrom('jose munoz'));
    assert.equal(weak[0].strong, false, 'el nombre es un criterio débil');
});

test('lista de exclusión: solo criterios fuertes', () => {
    const excl = [{ folio: 'SOL-2026-0003', tipo: 'supresion', titular: { nombre: 'Ana', correo: 'ana@x.cl' } }];
    assert.equal(excludedBy({ correo: 'ANA@x.cl' }, excl)?.folio, 'SOL-2026-0003');
    assert.equal(excludedBy({ nombre: 'Ana', correo: 'otra@x.cl' }, excl), null, 'mismo nombre no basta');
});

test('certificado: PDF A4 de varias páginas con tildes', () => {
    const pdf = buildDocPdf({
        title: 'Certificado de atención', subtitle: 'Ley N° 21.719', footer: 'SOL-2026-0001',
        blocks: [{ h: 'Solicitud' }, { kv: [['Titular', 'José Muñoz']] }, { p: 'Párrafo '.repeat(200) }, { table: { header: ['Base', 'Campo', 'Valor'], rows: Array.from({ length: 120 }, (_, i) => ['Base', `Campo ${i}`, 'ñandú']) } }],
    });
    const text = new TextDecoder('latin1').decode(pdf);
    assert.ok(text.startsWith('%PDF-1.4'));
    assert.ok((text.match(/\/Type \/Page /g) || []).length >= 3);
    assert.ok(text.includes('José Muñoz'), 'tildes en WinAnsi');
    assert.ok(text.includes('/MediaBox [0 0 595 842]'), 'A4 vertical');
});
