import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as F from '../../resources/js/data/seguimientos.js';

test('render replaces variables and drops [[ ]] segments with empty values', () => {
    const tpl = 'Hola[[ {nombre}]]:\nLa cotización {folio}[[ para {institucion}]] vence el {vence}. {otra}';
    assert.equal(F.render(tpl, { nombre: 'Marta', folio: 'COT-1', vence: '01-12-2026' }), 'Hola Marta:\nLa cotización COT-1 vence el 01-12-2026. {otra}');
    assert.equal(F.render(tpl, { nombre: '  ', institucion: 'Colegio', folio: 'COT-1', vence: 'x' }), 'Hola:\nLa cotización COT-1 para Colegio vence el x. {otra}');
});

test('templateProblems flags unknown variables and unbalanced brackets', () => {
    assert.deepEqual(F.templateProblems('Hola {nombre} [[ {folio}]]'), []);
    assert.deepEqual(F.templateProblems('Hola {nombr} [[x'), ['Variable desconocida: {nombr}', 'Hay un [[ sin su ]] (o al revés).']);
});

test('greetingsFor only takes editable, unlocked email leads without greeting', () => {
    const leads = [
        { uuid: 'a', contacto_canal: 'correo', saludo: false, values: { nombre: ' Marta ', empresa: 'Colegio' }, vendedor_id: 1 },
        { uuid: 'b', contacto_canal: 'correo', saludo: true, values: { nombre: 'Ya' }, vendedor_id: 1 },
        { uuid: 'c', contacto_canal: 'whatsapp', values: { nombre: 'Wsp' }, vendedor_id: 1 },
        { uuid: 'd', contacto_canal: 'correo', locked: true, values: {}, vendedor_id: 1 },
        { uuid: 'e', contacto_canal: 'correo', values: { nombre: 'Otro' }, vendedor_id: 2 },
        { uuid: 'f', contacto_canal: 'correo', values: {}, vendedor_id: 1 },
    ];
    assert.deepEqual(F.greetingsFor(leads, (l) => l.vendedor_id === 1), [{ uuid: 'a', nombre: 'Marta', institucion: 'Colegio' }]);
});

test('splitFollowups orders the queue by time and history newest first', () => {
    const items = [
        { uuid: '1', estado: 'enviado', programado_para: '2026-11-10T14:00:00Z', enviado_at: '2026-11-10T14:01:00Z' },
        { uuid: '2', estado: 'pendiente', programado_para: '2026-11-12T14:00:00Z' },
        { uuid: '3', estado: 'error', programado_para: '2026-11-11T14:00:00Z' },
        { uuid: '4', estado: 'omitido', programado_para: '2026-11-11T14:00:00Z' },
    ];
    const { queue, history } = F.splitFollowups(items);
    assert.deepEqual(queue.map((f) => f.uuid), ['3', '2']);
    assert.deepEqual(history.map((f) => f.uuid), ['4', '1']);
});

test('sampleVars builds a complete example', () => {
    const v = F.sampleVars({ vendedor: 'Ana', empresa: 'EE', prefijo: 'COT', now: new Date(2026, 10, 10) });
    assert.equal(v.folio, 'COT-2026-0001');
    assert.equal(v.vence, '30-11-2026');
    for (const k of F.VARIABLES) assert.ok(k in v, k);
});
