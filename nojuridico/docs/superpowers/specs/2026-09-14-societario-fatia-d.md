# Módulo Societário — Fatia D: consulta transversal com IA

Data: 2026-09-14 · Status: proposta — aguardando ok
Fonte: `Projeto_Modulo_Societario_NoJuridico (1).docx`, §12.1 ("Consulta a dados com a IA
— todos os módulos"). Base: Fatias A, B e C em staging (`a3d1616`).
Pesquisa: `docs/superpowers/pesquisa/2026-09-14-fatia-d-chat.md`.

## O que o cliente pediu, no texto dele

> "O chat de IA já disponível no NoJurídico deverá atuar como uma camada transversal de
> consulta sobre todo o conteúdo autorizado da plataforma... A IA deverá poder analisar,
> **conforme as permissões do usuário**: documentos societários, contratos, notificações,
> documentos gerados, arquivos anexados, dados estruturados dos módulos... A resposta
> deverá indicar os documentos, registros e cláusulas utilizados como base, diferenciar
> dados oficialmente validados de minutas ou documentos pendentes e sinalizar quando não
> houver informação suficiente ou quando for necessária revisão jurídica humana. A IA não
> deverá inventar informações, poderes, percentuais ou obrigações ausentes."

## O problema real desta fatia

As três fatias anteriores tinham um guardrail simples de enunciar: *a IA propõe, o humano
aplica*. Aqui a IA só **lê** — e ler é o perigo. Um chat que responde sobre "todo o
conteúdo autorizado" erra de dois jeitos, e o segundo é o que destrói o produto:

1. Responder de menos: não acha o que o usuário podia ver. Frustra.
2. Responder de mais: mostra o que ele **não** podia ver. Isso não é bug, é incidente —
   pasta sigilosa existe para o sócio não ver o processo trabalhista movido contra ele.

Toda a spec é organizada em torno do segundo.

## Decisões de arquitetura

### D1 — Síncrono, dentro da requisição. Nunca em fila.

`PastaSigilosaScope` **se desliga sozinho** quando não há `request()->user()` ou
`empresa_id` nos atributos da requisição (decisão documentada no próprio arquivo: não dá
para distinguir console de PHPUnit). Consequência: qualquer leitura de documento fora do
ciclo HTTP **ignora o sigilo**. Um chat em fila leria pasta sigilosa em silêncio.

Logo: a consulta roda na requisição do usuário que perguntou. Sem job, sem cron, sem
pré-processamento assíncrono. O custo é latência; o benefício é que o mecanismo de sigilo
que já existe continua valendo sem precisar ser reimplementado.

### D2 — Uma camada de consulta, com filtro por padrão

O padrão da casa é gate no chamador (`negarSemPermissao` em cada método). Funciona quando
há um método por ação. Aqui são muitas fontes num fluxo só, e **um esquecimento vaza**.

Então: toda leitura do chat passa por um `ConsultaAutorizadaService`, que é o **único**
caminho pelo qual o chat toca dado. Ele aplica, para cada fonte, nesta ordem: empresa →
habilidade do módulo → sigilo. O chat **não** acessa model diretamente. Fonte nova só
existe para o chat depois de declarada ali, com sua habilidade — quem esquecer de declarar
não vaza, apenas não aparece.

### D3 — Busca direta, sem índice

Não existe infraestrutura de busca no projeto (nem fulltext, nem Scout, nem embedding), e
documento enviado não tem texto no banco. Indexar cobriria mais perguntas, mas o caro não
é construir o índice: é **manter o sigilo sobre ele** — documento movido para pasta
sigilosa tem de sumir do índice no mesmo instante, e índice é exatamente onde permissão
costuma ficar para trás.

Esta fatia responde sobre o que a pergunta **nomeia** (uma sociedade, uma parte, um
processo, um prazo). "Resuma tudo que mudou este ano" fica de fora, explicitamente, e a
resposta diz isso em vez de inventar.

### D4 — Uma chamada por turno, com recuperação antes do prompt

`AiService` não suporta *tools*. Em vez de estendê-lo para tool-calling — que multiplica
chamadas por turno e torna o custo imprevisível —, a recuperação acontece **antes**: a
pergunta é classificada, as fontes pertinentes são consultadas pela camada do D2, e o
contexto vai num prompt só. Uma chamada de IA por turno, custo previsível.

Ação própria no catálogo (`ia_consulta_transversal`), precificada acima do `chat` genérico,
com **teto duro** de contexto — a margem do crédito inverte por volta de 78 mil tokens de
entrada, e sem teto uma pergunta sobre empresa grande custa mais do que cobra.

### D5 — Citação em nível de registro, não de cláusula

O cliente pede citar "documentos, registros e cláusulas". Documento, ato, obrigação e
notificação existem como entidade e são citáveis com link. **Cláusula não existe** no banco
— citar cláusula exigiria estruturar o texto dos documentos, que é outra fatia. A resposta
cita o registro e, quando o texto veio de um documento, o trecho usado; não promete
numeração de cláusula que não temos.

### D6 — Validado × minuta é obrigatório na resposta

O §12.1 pede, e no societário a distinção já existe (versão vigente validada × ato em
rascunho × minuta). Cada item citado carrega seu estado. Responder "o capital é 150 mil"
sem dizer que isso vem de uma minuta não registrada é o tipo de erro que vira decisão
errada do outro lado.

## Pré-requisito

`IaChatController` **não checa habilidade nenhuma** hoje. É inofensivo enquanto o chat é um
LLM genérico sem acesso a dado; passa a ser a porta dos fundos no instante em que ele
ganha contexto. O gate entra antes de qualquer consulta ser ligada.

## Critérios de aceitação

1. Usuário sem a habilidade de um módulo não recebe, na resposta, nenhum dado daquele módulo — nem em citação, nem em texto.
2. Documento em pasta sigilosa bloqueada para o usuário não aparece na resposta nem na lista de fontes.
3. Pergunta sobre sociedade/parte/processo de outra empresa não devolve dado algum.
4. Toda afirmação factual da resposta vem acompanhada da fonte (documento, ato, obrigação ou notificação), com link.
5. Item citado declara se é dado validado ou minuta/pendente.
6. Sem informação suficiente, a resposta diz isso — não preenche com plausível.
7. Pergunta que exige varredura ampla ("tudo que mudou este ano") recebe recusa explicativa, não resposta parcial apresentada como completa.
8. A consulta passa pelo `IaExecutor`: é medida sempre, debitada só na origem `plataforma`.
9. Contexto acima do teto é cortado por regra explícita, e a resposta avisa que foi recortada.
10. Uma pergunta = uma chamada de IA.
11. O chat sem habilidade de IA é recusado (o gate que falta hoje).
12. Teste que prova o D2: fonte consultável não declarada na camada não é alcançável pelo chat.
