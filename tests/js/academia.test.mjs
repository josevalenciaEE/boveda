// Integración con la Academia: lo que el servidor cifra al recibir (BuzonCrypto.php, como AcademiaController) lo abre
// el navegador de la responsable (vault-crypto.js) y lo incorpora a las bases «Academia · …» (data/academia.js).
// Servidor de listas falso en memoria. Requiere `php` con openssl; si no está, se omite.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as L from '../../resources/js/crypto/lists-crypto.js';
import * as A from '../../resources/js/data/academia.js';

const CRYPTO_PHP = fileURLToPath(new URL('../../app/Support/BuzonCrypto.php', import.meta.url));
const hayPhp = (() => {
    try {
        execFileSync('php', ['-r', 'exit(extension_loaded("openssl") ? 0 : 1);']);
        return true;
    } catch {
        return false;
    }
})();

/** Cifra cambios igual que AcademiaController::receive (una llave AES por envío, un sobre por cambio). */
function cifrarEnServidor(items, llavesPublicas) {
    const code = `
        require $argv[1];
        $in = json_decode(stream_get_contents(STDIN), true);
        $aes = App\\Support\\BuzonCrypto::newKey();
        $llaves = [];
        foreach ($in['keys'] as $id => $pub) $llaves[$id] = App\\Support\\BuzonCrypto::seal($pub, $aes);
        $out = [];
        foreach ($in['items'] as $i => $it) {
            $uuid = sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), $i + 1);
            $payload = ['clave' => $it['clave'], 'tipo' => $it['tipo'], 'eliminado' => !empty($it['eliminado']),
                'valores' => empty($it['eliminado']) ? array_map(fn ($v) => $v === null ? '' : (string) $v, $it['valores'] ?? []) : null,
                'actualizado' => $it['actualizado'] ?? null];
            $out[] = ['uuid' => $uuid, 'tipo' => $it['tipo'], 'ciphertext' => App\\Support\\BuzonCrypto::envelope($aes, json_encode($payload, JSON_UNESCAPED_UNICODE), "academia:$uuid"), 'llaves' => $llaves];
        }
        echo json_encode($out);`;
    return JSON.parse(execFileSync('php', ['-r', code, '--', CRYPTO_PHP], { input: JSON.stringify({ items, keys: llavesPublicas }) }).toString());
}

/** Servidor falso: listas, registros y bandeja de la Academia. */
function servidorFalso(responsableId) {
    const db = { lists: new Map(), records: new Map(), inbox: [] };
    const api = async (url, { method = 'POST', body } = {}) => {
        let m;
        if (url === '/api/academia/pendientes') {
            const items = db.inbox.slice(0, 1000).map((e) => (e.llaves[responsableId] ? { uuid: e.uuid, tipo: e.tipo, ciphertext: e.ciphertext, llave: e.llaves[responsableId] } : null)).filter(Boolean);
            return { items, total: db.inbox.length, sin_llave: db.inbox.filter((e) => !e.llaves[responsableId]).length };
        }
        if (url === '/api/academia/procesados') {
            db.inbox = db.inbox.filter((e) => !body.uuids.includes(e.uuid));
            return { ok: true };
        }
        if (url === '/api/listas' && method === 'POST') {
            db.lists.set(body.uuid, { ...body, revision: 1, permission: 'owner' });
            db.records.set(body.uuid, new Map());
            return { uuid: body.uuid };
        }
        if (url === '/api/listas' && method === 'GET') {
            return { lists: [...db.lists.values()].map((l) => ({ ...l, record_count: db.records.get(l.uuid).size })) };
        }
        if ((m = url.match(/^\/api\/listas\/([\w-]+)$/)) && method === 'PUT') {
            const l = db.lists.get(m[1]);
            assert.equal(body.revision, l.revision, 'revisión optimista');
            Object.assign(l, { meta_ciphertext: body.meta_ciphertext, revision: l.revision + 1 });
            return { revision: l.revision };
        }
        if ((m = url.match(/^\/api\/listas\/([\w-]+)\/registros$/))) {
            const recs = db.records.get(m[1]);
            if (method === 'GET') return { records: [...recs].map(([uuid, ciphertext]) => ({ uuid, ciphertext })) };
            assert.equal(body.origen, 'academia');
            let created = 0;
            let updated = 0;
            for (const r of body.records) {
                assert.match(r.uuid, /^[0-9a-f]{8}-[0-9a-f]{4}-5[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/);
                recs.has(r.uuid) ? updated++ : created++;
                recs.set(r.uuid, r.ciphertext);
            }
            return { created, updated };
        }
        if ((m = url.match(/^\/api\/listas\/([\w-]+)\/registros\/eliminar$/))) {
            const recs = db.records.get(m[1]);
            let deleted = 0;
            for (const u of body.uuids) deleted += recs.delete(u) ? 1 : 0;
            return { deleted };
        }
        throw new Error(`ruta no simulada: ${method} ${url}`);
    };
    return { db, api };
}

async function cuenta() {
    const vaultKey = await C.generateSymKey();
    const { publicKey, privateKey } = await C.generateKeyPair();
    return { vaultKey, publicKey, privateKey };
}

async function preparar() {
    const ana = await cuenta();
    const org = await cuenta();
    const srv = servidorFalso('7');
    const S = { vaultKey: ana.vaultKey, privateKey: ana.privateKey, lists: [] };
    const recargarListas = async () => {
        const res = await srv.api('/api/listas', { method: 'GET' });
        S.lists = await Promise.all(res.lists.map(async (raw) => {
            const key = await L.openOwnListKey(S.vaultKey, S.privateKey, raw.uuid, raw.owner_key);
            return { ...raw, key, meta: await L.decryptMeta(key, raw.uuid, raw.meta_ciphertext), error: false };
        }));
    };
    const llegan = (items, keys = { 7: ana.publicKey, org: org.publicKey }) => srv.db.inbox.push(...cifrarEnServidor(items, keys));
    const correr = () => A.incorporarAcademia({ api: srv.api, C, L, S, cfg: { academia: { pendientes_url: '/api/academia/pendientes', procesados_url: '/api/academia/procesados' }, batch: 2 }, recargarListas });
    const registros = async (tipo) => {
        const l = S.lists.find((x) => x.meta.academia === tipo);
        const out = new Map();
        for (const [uuid, ct] of srv.db.records.get(l.uuid)) out.set(uuid, await L.decryptRecord(l.key, l.uuid, uuid, ct));
        return { lista: l, out };
    };
    return { srv, S, llegan, correr, registros, recargarListas, org };
}

test('uuid estable por lista y clave; unir conserva comentarios y campos propios', async () => {
    const a = await A.uuidRegistro('11111111-1111-4111-8111-111111111111', 'docente:12');
    assert.equal(a, await A.uuidRegistro('11111111-1111-4111-8111-111111111111', 'docente:12'));
    assert.notEqual(a, await A.uuidRegistro('22222222-2222-4222-8222-222222222222', 'docente:12'));
    assert.notEqual(a, await A.uuidRegistro('11111111-1111-4111-8111-111111111111', 'docente:13'));
    const v = A.unirValores({ nombre: 'Viejo', comentarios: 'Llamar en marzo', etiquetas: 'piloto', c_nivel: 'Explorador' },
        { nombre: 'Marta Soto', c_nivel: 'Practicante', inventado: 'x', correo: '' }, 'docentes');
    assert.deepEqual(v, { comentarios: 'Llamar en marzo', etiquetas: 'piloto', nombre: 'Marta Soto', c_nivel: 'Practicante' });
    assert.equal(A.completarFicha(A.fichaNueva('docentes'), 'docentes'), null);
    const vieja = A.fichaNueva('docentes');
    vieja.campos = vieja.campos.filter((c) => c.key !== 'c_practicas');
    assert.ok(A.completarFicha(vieja, 'docentes').campos.some((c) => c.key === 'c_practicas'));
});

test('lo cifrado en el servidor (PHP) se incorpora en el navegador a las bases «Academia · …»', { skip: !hayPhp && 'php no disponible' }, async () => {
    const t = await preparar();
    t.llegan([
        { clave: 'docente:12', tipo: 'docentes', valores: { nombre: 'Marta Soto', correo: 'marta@losandes.cl', empresa: 'Colegio Los Andes', c_cursos_terminados: 2, c_fecha_registro: '2026-03-01' } },
        { clave: 'docente:13', tipo: 'docentes', valores: { nombre: 'Ñandú Pérez', correo: 'np@liceo.cl', empresa: 'Liceo 1' } },
        { clave: 'docente:14', tipo: 'docentes', valores: { nombre: 'Tercera', correo: 't@liceo.cl' } },
        { clave: 'curso:12:operatoria', tipo: 'cursos', valores: { nombre: 'Marta Soto', c_curso: 'Operatoria', c_estado_curso: 'Terminado', c_avance: 100 } },
        { clave: 'logro:ABCD-EFGH-JK23', tipo: 'logros', valores: { nombre: 'Marta Soto', c_tipo_logro: 'Certificado', c_codigo: 'ABCD-EFGH-JK23' } },
    ]);
    const r = await t.correr();
    assert.deepEqual([r.incorporados, r.creados, r.actualizados, r.eliminados, r.fallidos, r.basesNuevas], [5, 5, 0, 0, 0, 3]);
    assert.equal(t.srv.db.inbox.length, 0, 'lo incorporado se borra del servidor');
    assert.deepEqual(t.S.lists.map((l) => l.meta.nombre).sort(), ['Academia · Cursos', 'Academia · Docentes', 'Academia · Logros y certificados']);
    const ficha = t.S.lists.find((l) => l.meta.academia === 'docentes').meta;
    assert.ok(ficha.origen.includes('Academia') && ficha.finalidad && ficha.base_licitud, 'ficha con origen, finalidad y base de licitud');
    let { out } = await t.registros('docentes');
    const marta = [...out.values()].find((x) => x.nombre === 'Marta Soto');
    assert.deepEqual(marta, { nombre: 'Marta Soto', correo: 'marta@losandes.cl', empresa: 'Colegio Los Andes', c_cursos_terminados: '2', c_fecha_registro: '2026-03-01' });
    assert.ok([...out.values()].some((x) => x.nombre === 'Ñandú Pérez'), 'acentos y eñes');

    // El equipo agrega un comentario en la Bóveda; después llega una actualización y una eliminación.
    const { lista } = await t.registros('docentes');
    const uuidMarta = await A.uuidRegistro(lista.uuid, 'docente:12');
    t.srv.db.records.get(lista.uuid).set(uuidMarta, await L.encryptRecord(lista.key, lista.uuid, uuidMarta, { ...marta, comentarios: 'Interesada en el plan 2027' }));
    t.llegan([
        { clave: 'docente:12', tipo: 'docentes', valores: { nombre: 'Marta Soto', correo: 'marta@losandes.cl', empresa: 'Colegio Los Andes', c_cursos_terminados: 3, c_nivel: 'Practicante' } },
        { clave: 'docente:14', tipo: 'docentes', eliminado: true },
        { clave: 'colegio:colegio-los-andes', tipo: 'colegios', valores: { empresa: 'Colegio Los Andes', c_cuentas: 12 } },
    ]);
    const r2 = await t.correr();
    assert.deepEqual([r2.incorporados, r2.creados, r2.actualizados, r2.eliminados, r2.basesNuevas], [3, 1, 1, 1, 1]);
    ({ out } = await t.registros('docentes'));
    assert.equal(out.size, 2, 'la cuenta eliminada en la Academia se borra');
    assert.deepEqual(out.get(uuidMarta), { comentarios: 'Interesada en el plan 2027', nombre: 'Marta Soto', correo: 'marta@losandes.cl', empresa: 'Colegio Los Andes', c_cursos_terminados: '3', c_nivel: 'Practicante' });
    assert.match(A.resumenAcademia(r2), /3 cambios incorporados \(1 registro nuevo, 1 actualizado, 1 eliminado\)/);

    // Sin cambios no se hace nada
    assert.equal((await t.correr()).incorporados, 0);
});

test('lo cifrado para otra responsable no se puede abrir y queda pendiente', { skip: !hayPhp && 'php no disponible' }, async () => {
    const t = await preparar();
    const otra = await cuenta();
    t.llegan([{ clave: 'docente:1', tipo: 'docentes', valores: { nombre: 'X' } }], { 99: otra.publicKey, org: t.org.publicKey });
    const r = await t.correr();
    assert.deepEqual([r.incorporados, r.sinLlave], [0, 1]);
    assert.equal(t.srv.db.inbox.length, 1);
    assert.match(A.resumenAcademia(r), /Reenviar todo/);
});
