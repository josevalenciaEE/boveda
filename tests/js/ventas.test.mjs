// Lógica pura del módulo Ventas. Ejecutar: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as V from '../../resources/js/data/ventas.js';

const ETAPAS = {
    nuevo: { nombre: 'Nuevo' }, contactado: { nombre: 'Contactado' }, cotizado: { nombre: 'Cotizado' },
    ganado: { nombre: 'Ganado', cerrada: true, ganado: true }, perdido: { nombre: 'Perdido', cerrada: true },
};
const NOW = new Date(2026, 10, 10, 12, 0, 0); // 10-nov-2026, hora local

test('ficha de la base Leads: campos estándar, propios y datos para la Ley 21.719', () => {
    const campos = [{ key: 'c_plazo_compra', label: 'Plazo', type: 'select', options: ['Inmediato'] }];
    const m = V.leadsMeta({ nombreBase: 'Leads', ownerName: 'Beto', empresa: 'EE', campos });
    assert.equal(m.nombre, 'Leads · Beto');
    assert.equal(m.base_licitud, 'Consentimiento del titular');
    assert.ok(m.campos_estandar.includes('correo') && m.campos_estandar.includes('celular'));
    assert.deepEqual(m.campos, campos);
    assert.notEqual(m.campos[0].options, campos[0].options, 'copia, no referencia');

    assert.equal(V.mergeFields(m, campos), null, 'sin cambios');
    const more = V.mergeFields({ ...m, campos_estandar: ['nombre'] }, [...campos, { key: 'c_nuevo', label: 'Nuevo', type: 'text' }]);
    assert.deepEqual(more.campos.map((c) => c.key), ['c_plazo_compra', 'c_nuevo']);
    assert.ok(more.campos_estandar.includes('correo'));
});

test('nombre y subtítulo del prospecto', () => {
    assert.equal(V.displayName({ nombre: ' Ana ', apellido: 'Pérez', empresa: 'Colegio' }), 'Ana Pérez');
    assert.equal(V.displayName({ empresa: 'Colegio Sol' }), 'Colegio Sol');
    assert.equal(V.displayName({ correo: 'a@b.cl' }), 'a@b.cl');
    assert.equal(V.displayName({}), 'Prospecto sin nombre');
    assert.equal(V.subtitle({ nombre: 'Ana', empresa: 'Colegio', cargo: 'Directora' }), 'Colegio · Directora');
    assert.equal(V.subtitle({ empresa: 'Colegio', cargo: 'Directora' }), 'Directora', 'la institución ya es el nombre');
});

test('registros importados sin datos de Ventas quedan como Nuevo y pendientes', () => {
    const l = V.mergeLead(null, { uuid: 'u1', values: { nombre: 'Ana' } });
    assert.deepEqual([l.uuid, l.etapa, l.origen, l.pending, l.locked], ['u1', 'nuevo', 'importacion', true, false]);
    const m = V.mergeLead({ uuid: 'u2', etapa: 'cotizado' }, null);
    assert.deepEqual([m.etapa, m.pending, m.locked], ['cotizado', false, true]);
});

test('seguimientos vencidos y de hoy, en hora local', () => {
    const at = (d, h = 9) => new Date(2026, 10, d, h).toISOString();
    assert.equal(V.isOverdue({ proximo_seguimiento_at: at(9) }, NOW), true);
    assert.equal(V.isOverdue({ proximo_seguimiento_at: at(10, 8) }, NOW), false, 'hoy temprano no está vencido');
    assert.equal(V.isDueToday({ proximo_seguimiento_at: at(10, 8) }, NOW), true);
    assert.equal(V.isDueToday({ proximo_seguimiento_at: at(11) }, NOW), false);
    assert.equal(V.isOverdue({}, NOW), false);
    assert.equal(V.localDate(new Date(2026, 0, 5)), '2026-01-05');
    const iso = V.followupIso('2026-11-12');
    assert.equal(new Date(iso).getHours(), 9);
    assert.equal(V.localDate(new Date(iso)), '2026-11-12');
    assert.equal(V.followupIso(''), null);
});

test('filtros, agrupación por etapa y resumen del embudo', () => {
    const at = (d) => new Date(2026, 10, d, 9).toISOString();
    const leads = [
        { uuid: 'a', etapa: 'nuevo', temperatura: 'frio', vendedor_id: 1, origen: 'web', values: { nombre: 'Ana Muñoz' }, proximo_seguimiento_at: at(8) },
        { uuid: 'b', etapa: 'nuevo', temperatura: 'caliente', vendedor_id: 2, origen: 'manual', values: { nombre: 'Beto' }, monto_estimado: 1000000, moneda: 'CLP' },
        { uuid: 'c', etapa: 'cotizado', temperatura: 'tibio', vendedor_id: 2, values: { empresa: 'Colegio Sol' }, monto_estimado: 500, moneda: 'USD', proximo_seguimiento_at: at(10) },
        { uuid: 'd', etapa: 'ganado', vendedor_id: 1, values: {}, monto_estimado: 2000000, moneda: 'CLP' },
        { uuid: 'e', etapa: 'perdido', vendedor_id: 1, values: {} },
    ];
    assert.deepEqual(V.filterLeads(leads, { q: 'munoz' }, NOW).map((l) => l.uuid), ['a'], 'sin tildes ni mayúsculas');
    assert.deepEqual(V.filterLeads(leads, { vendedor: '2' }, NOW).map((l) => l.uuid), ['b', 'c']);
    assert.deepEqual(V.filterLeads(leads, { seguimiento: 'vencidos' }, NOW).map((l) => l.uuid), ['a']);
    assert.deepEqual(V.filterLeads(leads, { seguimiento: 'hoy' }, NOW).map((l) => l.uuid), ['c']);
    assert.deepEqual(V.filterLeads(leads, { temperatura: 'caliente', origen: 'manual' }, NOW).map((l) => l.uuid), ['b']);

    const g = V.groupByStage(leads, ETAPAS);
    assert.deepEqual(Object.keys(g), ['nuevo', 'contactado', 'cotizado', 'ganado', 'perdido']);
    assert.deepEqual(g.nuevo.map((l) => l.uuid), ['b', 'a'], 'los calientes primero');

    const s = V.summary(leads, ETAPAS, NOW);
    assert.deepEqual([s.abiertos, s.ganados, s.perdidos, s.vencidos, s.tasaCierre], [3, 1, 1, 1, 50]);
    assert.deepEqual(s.montoAbierto, { CLP: 1000000, USD: 500 });
    assert.deepEqual(s.montoGanado, { CLP: 2000000 });
    assert.equal(V.summary([], ETAPAS).tasaCierre, null);
});

test('montos, puntaje sugerido y dato de contacto según el canal', () => {
    assert.match(V.formatMoney(1500000, 'CLP'), /1\.500\.000/);
    assert.match(V.formatMoney(12.5, 'USD'), /12,5/);
    assert.equal(V.formatMoney(null, 'CLP'), '');
    assert.equal(V.moneyBag({}), '—');
    assert.match(V.moneyBag({ CLP: 1000, USD: 2 }), /\+/);

    assert.equal(V.suggestScore({}), 20);
    assert.equal(V.suggestScore({ temperatura: 'caliente', monto_estimado: 10, contacto_canal: 'correo', values: { c_plazo_compra: 'Inmediato' } }), 100);
    assert.equal(V.suggestScore({ contacto_canal: 'no_contactar' }), 20);

    const v = { correo: 'a@b.cl', telefono: '22223333', celular: '+56 9 1111 2222' };
    assert.equal(V.contactDatum('correo', v), 'a@b.cl');
    assert.equal(V.contactDatum('whatsapp', v), '+56 9 1111 2222');
    assert.equal(V.contactDatum('telefono', v), '22223333');
    assert.equal(V.contactDatum('no_contactar', v), '');
});
