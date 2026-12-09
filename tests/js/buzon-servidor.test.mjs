// El cifrado que hace el servidor al recibir un webhook (app/Support/BuzonCrypto.php) debe abrirse en el navegador
// con WebCrypto (RSA-OAEP SHA-256 + AES-GCM). Requiere el comando `php`; si no está, la prueba se omite.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import * as C from '../../resources/js/crypto/vault-crypto.js';

const php = (() => {
    try {
        execFileSync('php', ['-v'], { stdio: 'ignore' });
        return true;
    } catch {
        return false;
    }
})();

test('buzón por webhook: lo que cifra PHP lo abre el supervisor en el navegador', { skip: !php && 'php no disponible' }, async () => {
    const pair = await C.generateKeyPair();
    const file = fileURLToPath(new URL('../../app/Support/BuzonCrypto.php', import.meta.url));
    const code = `require $argv[1]; $k = App\\Support\\BuzonCrypto::newKey();
        echo json_encode(['sealed' => App\\Support\\BuzonCrypto::seal($argv[2], $k), 'env' => App\\Support\\BuzonCrypto::envelope($k, '{"nombre":"Marta Ñúñez"}', 'inbox:u-1')]);`;
    const out = JSON.parse(execFileSync('php', ['-r', code, '--', file, pair.publicKey]).toString());
    const key = await C.openSealed(pair.privateKey, out.sealed);
    assert.deepEqual(await C.decryptJson(key, out.env, 'inbox:u-1'), { nombre: 'Marta Ñúñez' });
    await assert.rejects(C.decryptJson(key, out.env, 'inbox:otro'), 'el AAD liga el sobre a su entrada');
});
