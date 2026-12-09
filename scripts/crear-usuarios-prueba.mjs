// Genera el material criptográfico de cuentas de prueba con el MISMO módulo que usa el navegador.
// Lo invoca `php artisan usuarios:prueba`; no se usa directamente.
// Entrada (variables de entorno): BOVEDA_ORG_PUBLIC_KEY, BOVEDA_PRUEBA_CLAVE, BOVEDA_PRUEBA_CANTIDAD, BOVEDA_KDF_ITERATIONS
// Salida (stdout): JSON [{ payload, recoveryKey }, ...]
import * as C from '../resources/js/crypto/vault-crypto.js';

const org = process.env.BOVEDA_ORG_PUBLIC_KEY;
const password = process.env.BOVEDA_PRUEBA_CLAVE;
const count = Number(process.env.BOVEDA_PRUEBA_CANTIDAD || 5);
const iterations = Number(process.env.BOVEDA_KDF_ITERATIONS || C.KDF_DEFAULT_ITERATIONS);

if (!org || !password) {
    console.error('Faltan BOVEDA_ORG_PUBLIC_KEY o BOVEDA_PRUEBA_CLAVE');
    process.exit(2);
}
const check = C.checkMasterPassword(password);
if (!check.ok) {
    console.error(check.problems.join(' '));
    process.exit(3);
}

const out = [];
for (let i = 0; i < count; i++) {
    const { payload, recoveryKey } = await C.createAccount({ password, salt: C.newSaltB64(), iterations, orgPublicKey: org });
    out.push({ payload, recoveryKey });
}
process.stdout.write(JSON.stringify(out));
