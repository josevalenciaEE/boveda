// Genera tests/Fixtures/crypto.json con material criptográfico real del navegador,
// para que los tests de PHP validen exactamente el formato que produce el cliente.
// Uso: node scripts/generar-fixture-cripto.mjs
import { writeFileSync } from 'node:fs';
import * as C from '../resources/js/crypto/vault-crypto.js';

const ITER = 100_000;
const adminPw = 'Admin-Contrasena-Larga-1';
const userPw = 'Usuario-Contrasena-Larga-2';
const newPw = 'Nueva-Contrasena-Larga-3';

const admin = await C.createAccount({ password: adminPw, salt: C.newSaltB64(), iterations: ITER, createOrganizationKey: true });
const user = await C.createAccount({ password: userPw, salt: C.newSaltB64(), iterations: ITER, orgPublicKey: admin.payload.organization.public_key });
const recovered = await C.recoverWithRecoveryKey(user.recoveryKey, user.payload.recovery_vault_key);
const rewrap = await C.rewrapForNewPassword(recovered, newPw, C.newSaltB64(), ITER);
const newAuth = (await C.deriveFromPassword(newPw, rewrap.payload.kdf_salt, ITER)).authKey;

// Producto del administrador, compartido con el usuario y luego rotado (revocación)
const itemUuid = '9b2f6c1e-3d4a-4f5b-8c7d-0e1f2a3b4c5d';
const item = await C.createItem(admin.vaultKey, itemUuid, { producto: 'Zoom', usuario: 'ana@empresa.cl', contrasena: 'secreto-1', url: 'https://zoom.us', comentario: 'Pro' });
const sealedForUser = await C.shareItemKey(item.itemKey, user.payload.public_key);
const edited = await C.updateItem(item.itemKey, itemUuid, { producto: 'Zoom', usuario: 'ana@empresa.cl', contrasena: 'secreto-2', url: '', comentario: '' });
const rotated = await C.rotateItem(admin.vaultKey, itemUuid, { producto: 'Zoom', usuario: '', contrasena: 'secreto-3', url: '', comentario: '' }, {});

writeFileSync(new URL('../tests/Fixtures/crypto.json', import.meta.url), JSON.stringify({
    iterations: ITER,
    admin: { password: adminPw, payload: admin.payload },
    user: { password: userPw, payload: user.payload },
    recovery: { payload: rewrap.payload, new_auth_key: newAuth },
    item: { create: item.payload, sealed_for_user: sealedForUser, edited_ciphertext: edited, rotated: { ciphertext: rotated.payload.ciphertext, owner_key: rotated.payload.owner_key, shares: rotated.payload.shares } },
}, null, 2));
console.log('tests/Fixtures/crypto.json listo');
