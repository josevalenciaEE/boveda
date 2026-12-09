// Utilidades de bases de datos: CSV, Excel, PDF, RUT, campos y cifrado de listas.
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { zipSync, strToU8 } from 'fflate';
import { parseTable, detectDelimiter, looksLikeHeader, toDelimited, safeCell } from '../../resources/js/data/csv.js';
import { isValidRut, formatRut } from '../../resources/js/data/rut.js';
import { guessField, newFieldKey, listFields, isEmail } from '../../resources/js/data/fields.js';
import { buildPdf } from '../../resources/js/data/pdf.js';
import { parseXlsx } from '../../resources/js/data/xlsx.js';
import * as C from '../../resources/js/crypto/vault-crypto.js';
import * as L from '../../resources/js/crypto/lists-crypto.js';

test('CSV: detecta separador y respeta comillas, saltos de línea y BOM', () => {
    assert.equal(detectDelimiter('a\tb\tc\n1\t2\t3'), '\t');
    assert.equal(detectDelimiter('a;b;c\n1;2;3'), ';');
    assert.equal(detectDelimiter('a,b\n"x,y",2'), ',');
    const { rows } = parseTable('﻿Nombre;Comentario\r\nAna;"Dijo ""hola"";\nsegunda línea"\r\n\r\nBeto;ok\r\n');
    assert.deepEqual(rows, [['Nombre', 'Comentario'], ['Ana', 'Dijo "hola";\nsegunda línea'], ['Beto', 'ok']]);
    const pasted = parseTable('Ana\tana@x.cl\nBeto\tbeto@x.cl\tExtra');
    assert.deepEqual(pasted.rows[0], ['Ana', 'ana@x.cl', ''], 'rellena columnas faltantes');
});

test('CSV: encabezados y protección contra fórmulas al exportar', () => {
    assert.ok(looksLikeHeader(['Nombre', 'Correo', 'Teléfono']));
    assert.ok(!looksLikeHeader(['Ana', 'ana@x.cl', '+56 9 1234 5678']));
    assert.equal(safeCell('=HYPERLINK("http://x")'), `'=HYPERLINK("http://x")`);
    assert.equal(safeCell('+56912345678'), `'+56912345678`);
    const out = toDelimited(['A', 'B'], [['x,y', '=1+1'], ['línea\nnueva', 'ok']], ',');
    assert.equal(out, 'A,B\r\n"x,y",\'=1+1\r\n"línea\nnueva",ok\r\n');
});

test('RUT: valida dígito verificador y da formato', () => {
    assert.ok(isValidRut('12.345.678-5'));
    assert.ok(isValidRut('123456785'));
    assert.ok(!isValidRut('12.345.678-9'));
    assert.ok(isValidRut('11.111.111-1'));
    assert.equal(formatRut('123456785'), '12.345.678-5');
    assert.equal(formatRut('7.775.735-k'), '7.775.735-K');
});

test('campos: sugiere el campo de cada columna y arma la lista de campos', () => {
    assert.equal(guessField('E-mail'), 'correo');
    assert.equal(guessField('Teléfono'), 'telefono');
    assert.equal(guessField('Razón social'), 'empresa');
    assert.equal(guessField('Columna rara'), null);
    assert.equal(guessField('Talla polera', [{ key: 'c_talla', label: 'Talla polera' }]), 'c_talla');
    assert.equal(newFieldKey('Talla polera', ['c_talla_polera']), 'c_talla_polera_2');
    const fields = listFields({ campos_estandar: ['nombre', 'correo'], campos: [{ key: 'c_x', label: 'X', type: 'text' }] });
    assert.deepEqual(fields.map((f) => f.key), ['nombre', 'correo', 'c_x', 'comentarios']);
    assert.ok(isEmail('a@b.cl') && !isEmail('a@b'));
});

test('PDF: genera un documento válido con varias páginas y acentos', () => {
    const rows = Array.from({ length: 80 }, (_, i) => [`Persona ${i} Ñandú`, `p${i}@empresa.cl`, 'Comentario muy largo '.repeat(20)]);
    const pdf = buildPdf({ title: 'Clientes premium', subtitle: 'Exportado', header: ['Nombre', 'Correo', 'Comentarios'], rows });
    const text = Buffer.from(pdf).toString('latin1');
    assert.ok(text.startsWith('%PDF-1.4'));
    assert.ok(text.trimEnd().endsWith('%%EOF'));
    assert.match(text, /\/Count 3 /, '80 filas → 3 páginas');
    assert.ok(text.includes('Persona 0 \xD1and\xFA'), 'acentos en WinAnsi');
    assert.ok(text.includes('\x85'), 'texto largo recortado con …');
    // la tabla xref apunta al inicio de cada objeto
    const xref = Number(text.match(/startxref\n(\d+)/)[1]);
    assert.ok(text.slice(xref).startsWith('xref'));
    const first = text.slice(xref).split('\n')[3].slice(0, 10);
    assert.ok(text.slice(Number(first)).startsWith('1 0 obj'));
});

test('Excel: lee textos compartidos, en línea, números, booleanos y fechas', () => {
    const files = {
        'xl/workbook.xml': strToU8('<workbook><sheets><sheet name="Hoja1" sheetId="1" r:id="rId1"/></sheets></workbook>'),
        'xl/_rels/workbook.xml.rels': strToU8('<Relationships><Relationship Id="rId1" Target="worksheets/sheet1.xml"/></Relationships>'),
        'xl/sharedStrings.xml': strToU8('<sst><si><t>Nombre</t></si><si><t>Correo</t></si><si><r><t>Ana </t></r><r><t>María</t></r></si></sst>'),
        'xl/styles.xml': strToU8('<styleSheet><cellXfs count="2"><xf numFmtId="0"/><xf numFmtId="14"/></cellXfs></styleSheet>'),
        'xl/worksheets/sheet1.xml': strToU8(
            '<worksheet><sheetData>'
            + '<row r="1"><c r="A1" t="s"><v>0</v></c><c r="B1" t="s"><v>1</v></c><c r="D1" t="inlineStr"><is><t>Alta</t></is></c></row>'
            + '<row r="2"><c r="A2" t="s"><v>2</v></c><c r="B2" t="str"><v>ana&amp;co@x.cl</v></c><c r="C2"><v>42</v></c><c r="D2" s="1"><v>45291</v></c><c r="E2" t="b"><v>1</v></c></row>'
            + '</sheetData></worksheet>'),
    };
    const rows = parseXlsx(zipSync(files));
    assert.deepEqual(rows, [
        ['Nombre', 'Correo', '', 'Alta', ''],
        ['Ana María', 'ana&co@x.cl', '42', '2023-12-31', 'Sí'],
    ]);
});

test('listas: ficha y registros cifrados, ligados a su lista; compartir y transferir', async () => {
    const owner = await C.createAccount({ password: 'Duena-Frase-Segura-1', salt: C.newSaltB64(), iterations: 100_000, createOrganizationKey: true });
    const other = await C.createAccount({ password: 'Otra-Frase-Segura-22', salt: C.newSaltB64(), iterations: 100_000, orgPublicKey: owner.payload.organization.public_key });
    const otherPriv = await C.openPrivateKey(other.vaultKey, other.payload.protected_private_key, 'private-key');

    const meta = { nombre: 'Clientes premium', campos: [{ key: 'c_talla', label: 'Talla', type: 'text' }] };
    const { listKey, payload } = await L.createList(owner.vaultKey, 'L1', meta);
    assert.ok(!payload.meta_ciphertext.includes('premium'));
    const k = await L.openOwnListKey(owner.vaultKey, null, 'L1', payload.owner_key);
    assert.deepEqual(await L.decryptMeta(k, 'L1', payload.meta_ciphertext), meta);

    const rec = await L.encryptRecord(listKey, 'L1', 'R1', { nombre: 'Ana', correo: 'ana@x.cl' });
    assert.equal((await L.decryptRecord(listKey, 'L1', 'R1', rec)).nombre, 'Ana');
    await assert.rejects(L.decryptRecord(listKey, 'L2', 'R1', rec), 'un registro no se puede mover a otra lista sin re-cifrar');
    await assert.rejects(L.decryptRecord(listKey, 'L1', 'R2', rec));

    const sealed = await L.sealListKey(listKey, other.payload.public_key);
    const shared = await L.openSharedListKey(otherPriv, sealed);
    assert.equal((await L.decryptRecord(shared, 'L1', 'R1', rec)).correo, 'ana@x.cl');

    // transferencia: llega sellada, el nuevo dueño la abre y la re-envuelve
    const opened = await L.openOwnListKey(other.vaultKey, otherPriv, 'L1', sealed);
    const wrapped = await L.wrapOwnListKey(other.vaultKey, 'L1', opened);
    assert.ok(C.isWrappedOwnerKey(wrapped));
    const again = await L.openOwnListKey(other.vaultKey, otherPriv, 'L1', wrapped);
    assert.equal((await L.decryptRecord(again, 'L1', 'R1', rec)).nombre, 'Ana');
});
