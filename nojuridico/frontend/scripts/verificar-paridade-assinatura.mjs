#!/usr/bin/env node
// Verifica a PARIDADE entre a deteccao de ancora de assinatura do backend
// (backend/app/Support/VariavelAssinatura.php) e do front
// (frontend/src/lib/variaveisAssinatura.ts) -- ver Tarefa 1, revisao I1.
//
// Nao ha test runner JS neste repo (sem vitest/jest, sem script "test" no
// package.json), entao a paridade nao entra na suite PHPUnit automaticamente
// dos dois lados. Este script roda o modulo TS DE VERDADE (import nativo,
// Node 22+ entende .ts sem build) contra o MESMO fixture JSON que
// VariavelAssinaturaTest::test_paridade_com_o_front_usa_fixture_compartilhado
// roda no lado PHP -- ou seja, os dois lados sao verificados contra a mesma
// fonte da verdade, so que em momentos diferentes (o teste PHP roda toda vez
// que a suite roda; este script roda sob demanda, `npm run
// verificar:paridade-assinatura`, ou manualmente sempre que
// normalizarNomeVariavel/ehAncoraDeAssinatura ou o fixture mudar).
//
// Sai com codigo 1 se qualquer caso divergir, imprimindo o(s) caso(s) que
// falharam -- pode ser usado em CI se algum dia este projeto ganhar um.

import { readFile } from 'node:fs/promises';
import { fileURLToPath } from 'node:url';
import path from 'node:path';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const FIXTURE_PATH = path.join(__dirname, '..', '..', 'backend', 'tests', 'fixtures', 'variaveis_assinatura_paridade.json');
const MODULO_PATH = path.join(__dirname, '..', 'src', 'lib', 'variaveisAssinatura.ts');

const { ehAncoraDeAssinatura } = await import(MODULO_PATH);
const casos = JSON.parse(await readFile(FIXTURE_PATH, 'utf8'));

if (!Array.isArray(casos) || casos.length === 0) {
    console.error(`Fixture vazio ou invalido: ${FIXTURE_PATH}`);
    process.exit(1);
}

let falhas = 0;
for (const caso of casos) {
    const obtido = ehAncoraDeAssinatura(caso.entrada);
    if (obtido !== caso.ehAncora) {
        falhas++;
        console.error(
            `FALHOU: ehAncoraDeAssinatura(${JSON.stringify(caso.entrada)}) `
            + `= ${obtido}, esperado ${caso.ehAncora} -- ${caso.descricao ?? '(sem descricao)'}`
        );
    }
}

if (falhas > 0) {
    console.error(`\n${falhas} de ${casos.length} caso(s) do fixture divergiram entre PHP e TS.`);
    process.exit(1);
}

console.log(`OK: ${casos.length} casos do fixture bateram entre backend e front (paridade I1 confirmada).`);
