# Biblioteca de minutas por cliente — spec, plano e critérios de aceitação

Data: 2026-08-28 · Status: decisões fechadas — aguardando ok para implementar
Etapa 3, item 4. Independente dos itens 5 e 6.

## Objetivo

Estrutura de biblioteca de minutas pré-carregada, que o cliente navega e adota na própria
conta.

**Explicitamente fora de escopo, conforme o roadmap:** a redação do conteúdo jurídico das
minutas. A entrega é a estrutura mais os 31 modelos que já existem no banco.

## Estado atual (verificado)

| Tabela | Linhas em produção | Situação |
|---|---|---|
| `modelos_admin` | **31** | Modelos curados pelo admin: `nome`, `categoria` (varchar), `descricao`, `partes_labels`, `arquivo_docx` ou `conteudo_html`, `versao`, `ativo` |
| `modelo_admin_categorias` | **2** | Tabela de categorias, ao lado |
| `modelos` | — | Modelos da empresa, usados na geração de documento |

O acervo existe e **nenhuma tela da empresa o enxerga**. Não há rota `empresa/*` que leia a
biblioteca, nem componente no front que a busque. Os 31 modelos são, hoje, invisíveis para
quem paga.

**Mas a cópia já existe, no sentido inverso.** `Admin\ModeloAdminController::enviarParaEmpresas`
copia um `modelo_admin` para as empresas escolhidas pelo admin, e já resolve tudo que
importa:

- `modelos.modelo_admin_id` **já existe**, com FK para `modelos_admin` — a coluna de origem
  não precisa ser criada.
- Já pula empresa que tem cópia (`modelo_admin_id` igual), então o anti-duplicata existe.
- `copiarArquivoParaEmpresa()` já faz a cópia do arquivo entre caminhos.
- **Copia também os `ModeloAdminCampo` para `ModeloCampo`** — os campos preenchíveis da
  minuta. Sem isso o modelo adotado não gera documento, e essa é a parte que uma
  implementação nova esqueceria.

**31 dos 56 `modelos` de produção já têm `modelo_admin_id`**: as minutas já foram
distribuídas, no modelo empurrado pelo admin. O que falta não é a cópia — é o cliente poder
escolher.

**`modelos_admin.categoria` é `varchar` solto**, não uma FK para `modelo_admin_categorias`.
As duas tabelas convivem casadas por texto. Os dados hoje estão consistentes: `Imobiliários`
(22 modelos) e `Saúde` (9), batendo com as 2 linhas de `modelo_admin_categorias`.

Referência de produto usada na decisão: a biblioteca do Nexo (nexocontratos.com/modelos) —
50+ modelos, navegáveis por categoria, com adoção por clique.

## Decisão tomada

| Questão | Decisão |
|---|---|
| Como a minuta chega na conta | **Biblioteca navegável + adotar por cópia** |

Descartado: pré-carga na criação da conta (não alcançaria as 9 empresas que já existem, e
prende a pessoa ao próprio segmento) e referência viva sem cópia (o cliente não poderia
adaptar nada, e a geração hoje assume um `modelo` da própria empresa).

## Design

### Vitrine

`GET /empresa/biblioteca` — lista paginada de `modelos_admin` ativos, com busca por nome e
descrição e filtro por categoria. `GET /empresa/biblioteca/{id}` devolve o detalhe com
pré-visualização do conteúdo.

Atrás de `modelos.visualizar`. Quem não pode ver modelos não navega a biblioteca.

### Adoção

`POST /empresa/biblioteca/{id}/adotar` — **reusa a cópia que já existe**, não escreve uma
segunda. A lógica de `Admin\ModeloAdminController::enviarParaEmpresas` é extraída para
`AdocaoModeloService::adotar(ModeloAdmin $modelo, int $empresaId, User $autor): Modelo`, e
os dois caminhos — o admin empurrando e a empresa puxando — passam a chamar o mesmo código.

Duas rotas de cópia em paralelo divergiriam na primeira correção, e a que a empresa usasse
seria a que esqueceu de copiar os campos.

A cópia leva nome, descrição, `partes_labels`, o arquivo e **os campos preenchíveis**
(`ModeloAdminCampo` → `ModeloCampo`). A partir daí é modelo dela: editável, renomeável,
excluível, sem efeito sobre a biblioteca nem sobre outras empresas.

Atrás de `modelos.cadastrar` — adotar é criar modelo.

### Rastro da origem

`modelos.modelo_admin_id` já existe e já é preenchido. **Só uma coluna é nova:**

| Coluna | Uso |
|---|---|
| `modelo_admin_id` | **Já existe**, com FK. Diz de qual minuta veio |
| `origem_versao` | **Nova.** A `versao` do modelo_admin no momento da cópia |

Hoje a cópia grava `versao` com o valor da origem, mas o cliente pode editar esse campo —
por isso a versão de origem precisa de coluna própria, congelada.

Servem para mostrar **"a biblioteca tem uma versão mais nova"** quando o admin corrige a
minuta. É um aviso, nunca uma atualização automática: sobrescrever um modelo que o cliente
adaptou destruiria trabalho dele. A ação de atualizar, se existir, é decisão de uma etapa
futura — esta spec só guarda o dado que a torna possível.

### Categorias

`modelos_admin.categoria` (varchar) passa a ser `categoria_id`, FK para
`modelo_admin_categorias`. Migration com backfill: cada valor distinto de `categoria` vira
uma linha em `modelo_admin_categorias` se ainda não existir, e os 31 modelos são religados.

Sem isso a vitrine filtraria por texto livre, e "Advocacia" e "advocacia" seriam duas
categorias na cara do cliente.

### Anti-duplicata

Adotar duas vezes o mesmo modelo é o erro mais provável do fluxo. A resposta traz o modelo
já adotado em vez de criar um segundo, com uma mensagem dizendo que já estava lá — e a
vitrine marca visualmente o que a empresa já tem.

### O que não muda

A geração de documento continua exatamente como está: parte de um `modelo` da empresa.
A biblioteca só alimenta esse acervo. Nenhuma rota de geração é tocada.

## Critérios de aceitação

**Vitrine**
1. Empresa com `modelos.visualizar` lista os 31 modelos ativos, paginados.
2. Modelo com `ativo = false` não aparece.
3. Busca por trecho do nome e por trecho da descrição encontra o modelo.
4. Filtro por categoria devolve só os daquela categoria.
5. Quem não tem `modelos.visualizar` recebe 403.

**Adoção**
6. Adotar cria um `modelo` da empresa com nome, descrição e `partes_labels` iguais aos da
   origem, e com `modelo_admin_id` e `origem_versao` preenchidos.
6a. Os campos preenchíveis da minuta (`ModeloAdminCampo`) são copiados para `ModeloCampo`
    da empresa. Sem eles o modelo adotado não gera documento.
7. O arquivo é **copiado**, não referenciado: apagar o modelo da empresa não afeta a
   biblioteca, e vice-versa.
8. O modelo adotado gera documento pelo fluxo normal, sem passo extra.
9. Editar o modelo adotado não altera o `modelo_admin` de origem.
10. Adotar o mesmo modelo duas vezes não cria duplicata; a segunda chamada devolve o
    existente com aviso.
11. Quem não tem `modelos.cadastrar` recebe 403 ao tentar adotar.
12. Empresa A não enxerga nem alcança modelo adotado pela empresa B.

**Categorias**
13. Após a migration, todo `modelos_admin` tem `categoria_id` preenchido e nenhuma
    categoria foi perdida ou duplicada por diferença de caixa.

**Versão**
14. Modelo adotado cuja origem teve a `versao` alterada depois aparece marcado como
    desatualizado — sem que nada do modelo da empresa tenha mudado.

**Sem regressão**
15. Suíte verde. Os modelos que as empresas já têm continuam listando, editando e gerando.
16. O envio pelo admin (`enviarParaEmpresas`) e a adoção pela empresa produzem **o mesmo
    resultado** — mesmo teste rodado pelos dois caminhos, comparando as linhas geradas.

## Plano de implementação

**Fase 1 — Categorias**
- Migration: `categoria_id` em `modelos_admin`, backfill a partir do varchar, mantendo a
  coluna antiga por um ciclo para conferência.
- Teste 13.

**Fase 2 — Vitrine (leitura)**
- `Empresa\BibliotecaController` com `index` e `show`, atrás de `modelos.visualizar`.
- Rotas dentro do grupo `empresa`, sob `empresa.contexto`.
- Testes 1–5.

**Fase 3 — Adoção**
- Migration das duas colunas de origem em `modelos`.
- `adotar`, com cópia de arquivo e guarda anti-duplicata.
- Testes 6–12.

**Fase 4 — Aviso de versão**
- Comparação `origem_versao` × `modelos_admin.versao`, exposta na listagem de modelos.
- Teste 14.

**Fase 5 — Interface**
- Tela "Biblioteca" em Documentos, com busca, filtro por categoria, pré-visualização e
  botão "Usar este modelo"; marcação do que já foi adotado.

**Fase 6 — Verificação**
- Suíte; roteiro em staging; produção conforme `docs/DEPLOY.md`.

## Riscos

**Cópia de arquivo entre discos.** Adotar copia de `modelos/` do admin para o caminho da
empresa. A ordem segura já aprendida no OnlyOffice vale aqui: gravar o destino, conferir o
retorno do `put`, e só então registrar no banco. Gravar a linha e falhar a cópia produz
modelo que não abre.

**Os 31 modelos podem não estar prontos para o cliente ver.** Foram curados para uso
interno. Antes do deploy vale uma passada de revisão de nome, descrição e categoria — a
vitrine expõe esse acervo a quem paga, e nome interno do tipo "teste 2" apareceria na
tela. Não é trabalho de código, é de conteúdo, e não bloqueia a implementação.

**Escopo de conteúdo.** A meta do roadmap fala em biblioteca "pré-carregada"; a referência
(Nexo) tem 50+ minutas. Com 31 modelos, a vitrine nasce mais magra que a referência.
Encher o acervo é trabalho jurídico, explicitamente fora desta entrega.
