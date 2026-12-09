// Ejecutar con: node --test tests/js/
import { test } from 'node:test';
import assert from 'node:assert/strict';
import * as C from '../../resources/js/crypto/vault-crypto.js';

const PW = 'Correcto-Caballo-Bateria-42';
const ITER = 100_000; // mínimo permitido, para que los tests sean rápidos

async function newAccount(opts = {}) {
    return C.createAccount({ password: PW, salt: C.newSaltB64(), iterations: ITER, ...opts });
}

test('sobre AES: ida y vuelta, AAD y manipulación', async () => {
    const k = await C.generateSymKey();
    const env = await C.encryptJson(k, { a: 1 }, 'ctx');
    assert.match(env, /^v1\.[^.]+\.[^.]+$/);
    assert.deepEqual(await C.decryptJson(k, env, 'ctx'), { a: 1 });
    await assert.rejects(C.decryptJson(k, env, 'otro-ctx'), C.CryptoError);
    const [v, iv, ct] = env.split('.');
    const bytes = C.fromB64(ct); bytes[0] ^= 1;
    await assert.rejects(C.decryptJson(k, `${v}.${iv}.${C.toB64(bytes)}`, 'ctx'), C.CryptoError);
    await assert.rejects(C.decryptJson(await C.generateSymKey(), env, 'ctx'), C.CryptoError);
});

test('derivación determinista: misma contraseña y sal → mismo authKey; distinta → distinto', async () => {
    const salt = C.newSaltB64();
    const a = await C.deriveFromPassword(PW, salt, ITER);
    const b = await C.deriveFromPassword(PW, salt, ITER);
    const c = await C.deriveFromPassword(PW + 'x', salt, ITER);
    const d = await C.deriveFromPassword(PW, C.newSaltB64(), ITER);
    assert.equal(a.authKey, b.authKey);
    assert.notEqual(a.authKey, c.authKey);
    assert.notEqual(a.authKey, d.authKey);
    await assert.rejects(C.deriveFromPassword(PW, salt, 1000), C.CryptoError);
});

test('el authKey no permite abrir la bóveda (separación de dominios)', async () => {
    const { payload } = await newAccount({ createOrganizationKey: true });
    const fakeWrap = await C.importSymKey(C.fromB64(payload.auth_key));
    await assert.rejects(C.unwrapSymKey(fakeWrap, payload.protected_vault_key, 'vault-key'), C.CryptoError);
});

test('payload de cuenta no contiene la contraseña ni la clave de recuperación', async () => {
    const { payload, recoveryKey } = await newAccount({ createOrganizationKey: true });
    const json = JSON.stringify(payload);
    assert.ok(!json.includes(PW));
    assert.ok(!json.includes(C.normalizeRecoveryKey(recoveryKey)));
    assert.ok(payload.organization?.public_key);
});

test('activación + desbloqueo con la contraseña correcta, falla con otra', async () => {
    const { payload, vaultKey } = await newAccount({ createOrganizationKey: true });
    const { wrapKey } = await C.deriveFromPassword(PW, payload.kdf_salt, ITER);
    const unlocked = await C.unlockVault(wrapKey, payload);
    assert.deepEqual(await C.exportSymKey(unlocked.vaultKey), await C.exportSymKey(vaultKey));
    const wrong = await C.deriveFromPassword('Otra-Contrasena-123!', payload.kdf_salt, ITER);
    await assert.rejects(C.unlockVault(wrong.wrapKey, payload), C.CryptoError);
});

test('política de contraseña maestra', () => {
    assert.equal(C.checkMasterPassword('corta').ok, false);
    assert.equal(C.checkMasterPassword('todominusculas').ok, false);
    assert.equal(C.checkMasterPassword('Abcdefgh1234').ok, true);
    assert.equal(C.checkMasterPassword('una frase larga facil de recordar').ok, true);
});

test('clave de recuperación: formato, tolerancia al tipeo y recuperación', async () => {
    const { payload, vaultKey, recoveryKey } = await newAccount({ createOrganizationKey: true });
    assert.match(recoveryKey, /^([0-9A-HJKMNP-TV-Z]{4}-){7}[0-9A-HJKMNP-TV-Z]{4}$/);
    const typed = recoveryKey.toLowerCase().replace(/-/g, ' ');
    const recovered = await C.recoverWithRecoveryKey(typed, payload.recovery_vault_key);
    assert.deepEqual(await C.exportSymKey(recovered), await C.exportSymKey(vaultKey));
    const other = C.generateRecoveryKey();
    await assert.rejects(C.recoverWithRecoveryKey(other, payload.recovery_vault_key), C.CryptoError);
    await assert.rejects(C.recoverWithRecoveryKey('ABC', payload.recovery_vault_key), C.CryptoError);
});

test('custodia organizacional (opción B): el admin recupera la bóveda de un usuario', async () => {
    const admin = await newAccount({ createOrganizationKey: true });
    const orgPub = admin.payload.organization.public_key;
    const user = await newAccount({ orgPublicKey: orgPub });
    const recovered = await C.recoverWithOrganization(admin.vaultKey, admin.payload.organization.protected_private_key, user.payload.escrow_vault_key);
    assert.deepEqual(await C.exportSymKey(recovered), await C.exportSymKey(user.vaultKey));
    // otro usuario sin la llave de la organización no puede
    await assert.rejects(C.recoverWithOrganization(user.vaultKey, admin.payload.organization.protected_private_key, user.payload.escrow_vault_key), C.CryptoError);
});

test('cambio de contraseña conserva la bóveda e invalida la anterior', async () => {
    const { payload, vaultKey } = await newAccount({ createOrganizationKey: true });
    const newPw = 'Nueva-Contrasena-Segura-9';
    const re = await C.rewrapForNewPassword(vaultKey, newPw, C.newSaltB64(), ITER);
    const { wrapKey } = await C.deriveFromPassword(newPw, re.payload.kdf_salt, ITER);
    const vk = await C.unwrapSymKey(wrapKey, re.payload.protected_vault_key, 'vault-key');
    assert.deepEqual(await C.exportSymKey(vk), await C.exportSymKey(vaultKey));
    const old = await C.deriveFromPassword(PW, payload.kdf_salt, ITER);
    await assert.rejects(C.unwrapSymKey(old.wrapKey, re.payload.protected_vault_key, 'vault-key'), C.CryptoError);
    // la clave privada sigue abriéndose con la misma llave de bóveda
    await C.openPrivateKey(vk, payload.protected_private_key, 'private-key');
});

test('registro: crear, leer, editar; sobre ligado a su uuid', async () => {
    const { vaultKey } = await newAccount({ createOrganizationKey: true });
    const data = { producto: 'Zoom', usuario: 'ana@ee.cl', contrasena: 's3cr3t', url: 'https://zoom.us', comentario: 'cuenta pro' };
    const { payload } = await C.createItem(vaultKey, 'uuid-1', data);
    assert.ok(!payload.ciphertext.includes('Zoom'));
    const k = await C.openOwnItemKey(vaultKey, 'uuid-1', payload.owner_key);
    assert.deepEqual(await C.readItem(k, 'uuid-1', payload.ciphertext), data);
    // mover el sobre a otro registro rompe el descifrado
    await assert.rejects(C.readItem(k, 'uuid-2', payload.ciphertext), C.CryptoError);
    const edited = await C.updateItem(k, 'uuid-1', { ...data, contrasena: 'nueva' });
    assert.equal((await C.readItem(k, 'uuid-1', edited)).contrasena, 'nueva');
    await assert.rejects(C.createItem(vaultKey, 'uuid-3', { producto: '  ' }), C.CryptoError);
});

test('compartir y revocar: el destinatario lee; tras rotar ya no', async () => {
    const admin = await newAccount({ createOrganizationKey: true });
    const orgPub = admin.payload.organization.public_key;
    const ana = await newAccount({ orgPublicKey: orgPub });
    const beto = await newAccount({ orgPublicKey: orgPub });
    const anaPriv = await C.openPrivateKey(ana.vaultKey, ana.payload.protected_private_key, 'private-key');
    const betoPriv = await C.openPrivateKey(beto.vaultKey, beto.payload.protected_private_key, 'private-key');

    const data = { producto: 'Zoom', usuario: 'u', contrasena: 'p', url: '', comentario: '' };
    const { itemKey, payload } = await C.createItem(admin.vaultKey, 'it-1', data);
    const forAna = await C.shareItemKey(itemKey, ana.payload.public_key);
    const forBeto = await C.shareItemKey(itemKey, beto.payload.public_key);
    assert.deepEqual(await C.readItem(await C.openSharedItemKey(anaPriv, forAna), 'it-1', payload.ciphertext), data);
    await assert.rejects(C.openSharedItemKey(betoPriv, forAna), C.CryptoError);

    // se revoca a Beto: rotación, solo Ana recibe la llave nueva
    const rotated = await C.rotateItem(admin.vaultKey, 'it-1', data, { ana: ana.payload.public_key });
    const betoOldKey = await C.openSharedItemKey(betoPriv, forBeto);
    await assert.rejects(C.readItem(betoOldKey, 'it-1', rotated.payload.ciphertext), C.CryptoError);
    const anaNew = await C.openSharedItemKey(anaPriv, rotated.payload.shares.ana);
    assert.deepEqual(await C.readItem(anaNew, 'it-1', rotated.payload.ciphertext), data);
});

test('huella de llave pública: estable y distinta entre usuarios', async () => {
    const a = await C.generateKeyPair();
    const b = await C.generateKeyPair();
    assert.equal(await C.fingerprint(a.publicKey), await C.fingerprint(a.publicKey));
    assert.notEqual(await C.fingerprint(a.publicKey), await C.fingerprint(b.publicKey));
    assert.match(await C.fingerprint(a.publicKey), /^([0-9A-Z]{4} ){5}[0-9A-Z]{4}$/);
});

test('generador de contraseñas: largo, clases de caracteres y unicidad', () => {
    const seen = new Set();
    for (let i = 0; i < 200; i++) {
        const p = C.generatePassword(20);
        assert.equal(p.length, 20);
        assert.match(p, /[a-z]/); assert.match(p, /[A-Z]/); assert.match(p, /[2-9]/); assert.match(p, /[^A-Za-z0-9]/);
        seen.add(p);
    }
    assert.equal(seen.size, 200);
    assert.doesNotMatch(C.generatePassword(30, { symbols: false }), /[^A-Za-z0-9]/);
});

test('transferencia de bóveda: la llave sellada para el nuevo dueño se abre y se normaliza', async () => {
    const admin = await newAccount({ createOrganizationKey: true });
    const nuevo = await newAccount({ orgPublicKey: admin.payload.organization.public_key });
    const nuevoPriv = await C.openPrivateKey(nuevo.vaultKey, nuevo.payload.protected_private_key, 'private-key');
    const data = { producto: 'Zoom', usuario: 'u', contrasena: 'p', url: '', comentario: '' };
    const { itemKey, payload } = await C.createItem(admin.vaultKey, 'tr-1', data);

    assert.ok(C.isWrappedOwnerKey(payload.owner_key));
    const sealed = await C.shareItemKey(itemKey, nuevo.payload.public_key);   // lo que envía quien transfiere
    assert.ok(!C.isWrappedOwnerKey(sealed));
    const k = await C.openOwnerKey(nuevo.vaultKey, nuevoPriv, 'tr-1', sealed);
    assert.deepEqual(await C.readItem(k, 'tr-1', payload.ciphertext), data);

    const normalized = await C.wrapOwnItemKey(nuevo.vaultKey, 'tr-1', k);   // el nuevo dueño la re-envuelve
    assert.ok(C.isWrappedOwnerKey(normalized));
    const k2 = await C.openOwnerKey(nuevo.vaultKey, nuevoPriv, 'tr-1', normalized);
    assert.deepEqual(await C.readItem(k2, 'tr-1', payload.ciphertext), data);
    // el dueño anterior ya no puede abrir la llave nueva
    await assert.rejects(C.openOwnerKey(admin.vaultKey, null, 'tr-1', normalized));
});
