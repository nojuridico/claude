# Módulo Societário — Fatia A: Base Societária + Atos e Versões

Data: 2026-09-02 · Status: aprovada em chat — pronta para plano
Fonte: `Projeto_Modulo_Societario_NoJuridico (1).docx` (v1.0, ago/2026), fases 1–2 do
roadmap (§24) e critérios do MVP (§25) que dependem delas.

Fatias seguintes (specs próprias): **B** obrigações societárias + regras + organograma
(fases 3–4); **C** IA documental + conferência + chat transversal (fases 5–6 + §12.1).

## Decisões fechadas com o usuário (02/09)

1. Entrega em 3 fatias sequenciais; esta é a A.
2. **Pessoas = Partes.** A base única de pessoas (§7) é o cadastro de `Parte` que já
   existe (PF/PJ, cônjuge, representante legal, endereço, documentos). Nada de tabela
   paralela; papéis são derivados das relações.
3. **Módulo de plano novo `societario`**, vendido à parte; habilidades próprias.
4. Chat transversal (§12.1) fica na fatia C.

## Princípio central (§1, §15, §23)

A fonte oficial da situação societária é o **último ato registrado e validado**, nunca a
última minuta. Minuta, documento assinado e documento registrado são objetos distintos.
Nenhuma automação altera a posição vigente sem validação humana explícita.

## Modelo de dados

Todas as tabelas têm `empresa_id` (tenant), `timestamps`, e os models usam o trait
`Auditable` da casa. Prefixo das migrations: `2026_09_02_2xxxxx`.

### `sociedades`
Uma sociedade **é** uma `Parte` do tipo PJ (1:1, `parte_id` unique). Identidade e sede
(razão social, nome fantasia, CNPJ, endereço, e-mail, telefone, representante legal) vivem
na Parte — fonte única, sem redigitação. A Sociedade guarda só o societário:

| Coluna | Tipo | Obs |
|---|---|---|
| parte_id | FK partes, unique, restrictOnDelete | a Parte PJ que ela é |
| nire | string 20 nullable | |
| tipo_societario | enum: `ltda`, `sa`, `eireli`, `slu`, `simples`, `outro` | |
| natureza_juridica | string 120 nullable | código/descrição CNAE-Receita |
| data_constituicao | date nullable | |
| orgao_registro | string 120 nullable | Junta Comercial, Cartório… |
| objeto_social | text nullable | |
| capital_social | decimal 15,2 nullable | vigente |
| capital_integralizado | decimal 15,2 nullable | |
| quantidade_quotas | unsigned bigint nullable | quotas ou ações |
| valor_nominal | decimal 15,4 nullable | |
| exercicio_inicio | string 5 (`MM-DD`) default `01-01` | |
| exercicio_fim | string 5 default `12-31` | |
| status | enum `ativa`, `inativa` default `ativa` | |
| observacoes | text nullable | |

`capital_a_integralizar` é derivado (`capital_social - capital_integralizado`).
Criar uma sociedade: informar CNPJ → se já existe Parte PJ com esse CNPJ na empresa,
vincula; senão cria a Parte junto (razão social obrigatória). A Parte ganha coluna nova
`nire` **não** — NIRE fica na sociedade (só sociedades têm NIRE relevante).

### `participacoes_societarias` (registro temporal — §6.2, §20.1)

| Coluna | Tipo |
|---|---|
| sociedade_id | FK sociedades cascade |
| socio_parte_id | FK partes restrict (PF ou PJ; pode ser a Parte de outra Sociedade) |
| percentual | decimal 8,4 |
| quantidade_quotas | unsigned bigint nullable |
| valor_participacao | decimal 15,2 nullable |
| data_inicio | date |
| data_fim | date nullable |
| ato_origem_id | FK atos_societarios nullable nullOnDelete |
| ato_encerramento_id | FK atos_societarios nullable nullOnDelete |
| status | enum `vigente`, `encerrada` |
| observacoes | text nullable |

Índices: (sociedade_id, status), (socio_parte_id, status). **Regra:** `status = vigente`
⇔ `data_fim IS NULL`. A soma dos percentuais vigentes de uma sociedade é validável em
100,0000 (tolerância 0,01): a API devolve `quadro_fecha: bool` e `soma_percentual`; o
cadastro manual **não bloqueia** (posições intermediárias existem), a validação de um ato
registrado que resulte em quadro ≠ 100% **bloqueia** com mensagem.

### `administracoes_societarias` (registro temporal — §6.3, §20.2)

| Coluna | Tipo |
|---|---|
| sociedade_id | FK cascade |
| pessoa_parte_id | FK partes restrict |
| cargo | enum `administrador`, `diretor`, `diretor_presidente`, `conselheiro`, `presidente_conselho`, `procurador`, `outro` |
| cargo_descricao | string 120 nullable (obrigatório se `outro`) |
| data_nomeacao | date nullable |
| data_inicio | date |
| data_fim | date nullable |
| mandato_indeterminado | bool default true |
| forma_representacao | enum `isolada`, `conjunta`, `conjunta_com_procurador`, `outra` nullable |
| poderes | text nullable |
| restricoes | text nullable |
| ato_nomeacao_id / ato_destituicao_id | FK atos nullable nullOnDelete |
| status | enum `vigente`, `encerrada` |

Mesma regra vigente ⇔ `data_fim IS NULL`. Mandato com prazo: `data_fim` prevista pode
existir com `status = vigente` até ser encerrada por ato ou pela data (a fatia B usa isso
para "renovação de mandato").

### `atos_societarios` (§8.1–8.3, §20.3)

| Coluna | Tipo |
|---|---|
| sociedade_id | FK cascade |
| tipo_ato | enum: `constituicao`, `alteracao_contratual`, `ata_reuniao`, `assembleia`, `aumento_capital`, `reducao_capital`, `cessao_quotas`, `nomeacao_destituicao`, `transformacao`, `incorporacao`, `fusao`, `cisao`, `dissolucao`, `distribuicao_lucros`, `aprovacao_contas`, `outro` |
| numero | string 20 — `ATO-{ano}-{seq:04d}` por empresa (padrão de `Procuracao::codigo_controle`) |
| ordem | unsigned int — sequência dentro da sociedade (1ª, 2ª alteração…) |
| titulo | string 200 |
| descricao | text nullable |
| data_assinatura | date nullable |
| data_registro | date nullable |
| orgao_registro | string 120 nullable |
| protocolo | string 80 nullable |
| status | enum ordem: `rascunho`, `em_preparacao`, `em_revisao`, `aguardando_assinatura`, `assinado`, `aguardando_registro`, `registrado`, `concluido`, e `cancelado` |
| versao_base_id | FK versoes_societarias nullable — a versão vigente no momento da criação |
| versao_resultante_id | FK versoes_societarias nullable — preenchida na validação |
| criado_por / validado_por | FK users nullable |
| validado_em | datetime nullable |
| cancelado_em / cancelado_por / motivo_cancelamento | trilha de cancelamento |

**Workflow:** transições permitidas só para o próximo estado ou de volta (exceto de
`concluido`); qualquer estado (exceto `concluido`) pode ir a `cancelado` com motivo.
Guardas: `registrado` exige `data_registro` e um documento de papel `registrado`;
`concluido` só pela ação **validar** (abaixo). Toda transição gera `AtoEvento`
(append-only, como `NotificacaoExtrajudicialEvento`): tipo, user, de → para, descrição.

### `ato_documentos` (§11, §20.5)

| Coluna | Tipo |
|---|---|
| ato_id | FK cascade |
| papel | enum `minuta`, `assinado`, `registrado`, `anexo` |
| documento_id | FK documentos nullable — para `minuta` (o Word editável **é** um Documento do módulo Documentos: ganha OnlyOffice, PDF, assinatura) |
| arquivo | string nullable — para uploads (assinado/registrado/anexo) |
| nome_original, mime, tamanho | metadados |
| hash_sha256 | string 64 nullable — dos uploads |
| versao | unsigned int default 1 — reenvio do mesmo papel incrementa, nunca substitui |
| origem | enum `upload`, `gerado`, `ia` |
| uploaded_by | FK users |

Um ato tem no máximo um `minuta` **ativo** (o de maior `versao`); os anteriores ficam
como histórico. Substituir = nova linha com `versao + 1`.

### `versoes_societarias` (§11)

| Coluna | Tipo |
|---|---|
| sociedade_id | FK cascade |
| numero | unsigned int — V1, V2… |
| ato_id | FK atos restrict |
| situacao | enum `vigente`, `historica` |
| vigente_desde / vigente_ate | date / date nullable |
| validada_por / validada_em | trilha |

Invariante: **uma** versão `vigente` por sociedade (unique parcial garantida em serviço +
teste). A constituição gera V1 ao ser validada.

### `alteracoes_societarias` (§19, §15)

| Coluna | Tipo |
|---|---|
| ato_id | FK cascade |
| tipo | enum `endereco`, `capital`, `quadro_societario`, `administracao`, `objeto_social`, `razao_social`, `nome_fantasia`, `outro` |
| dados_antes | json nullable — snapshot no momento do cadastro |
| dados_depois | json — o que o ato produz |
| aplicada_em | datetime nullable |
| origem | enum `manual`, `ia` default `manual` (fatia C usa `ia`) |

Formato de `dados_depois` por tipo (contrato usado pelo aplicador e, na fatia C, pela IA):
- `endereco`: `{cep, logradouro, numero, complemento, bairro, cidade, uf}` → atualiza a Parte da sociedade.
- `capital`: `{capital_social, capital_integralizado, quantidade_quotas, valor_nominal}`.
- `quadro_societario`: `{participacoes: [{socio_parte_id, percentual, quantidade_quotas, valor_participacao}]}` — a lista **completa** vigente após o ato.
- `administracao`: `{administracoes: [{pessoa_parte_id, cargo, cargo_descricao, data_nomeacao, mandato_indeterminado, data_fim, forma_representacao, poderes, restricoes}]}` — lista completa após o ato.
- `objeto_social`: `{objeto_social}`; `razao_social`: `{razao_social}`; `nome_fantasia`: `{nome_fantasia}`.
- `outro`: `{descricao}` — sem aplicação automática.

### `ato_eventos` — trilha append-only do ato (tipo_evento, user_id, de, para, descricao, dados json, created_at).

### Partes — mudanças mínimas
Nenhuma coluna nova. Papéis derivados por consulta: sócio (participação vigente),
administrador/diretor/conselheiro (administração vigente por cargo), representante
(`representante_legal_*` da própria Parte PJ), procurador (outorgado em `procuracoes`
ativas). A ficha da pessoa (§7) é uma leitura cruzada, não uma tabela.

## Validação do ato registrado (§15 — o núcleo)

`POST atos/{id}/validar` (habilidade `societario.validar_registros`), pré-condições:
status `registrado`, documento `registrado` presente, sociedade ativa. Em **uma
transação**:
1. Para cada `alteracao` do ato, em ordem fixa (razao_social, nome_fantasia, endereco,
   objeto_social, capital, quadro_societario, administracao): aplica. Quadro e
   administração encerram (`data_fim = data_registro`, `status = encerrada`,
   `ato_encerramento_id = ato`) todos os registros vigentes e criam os novos com
   `data_inicio = data_registro`, `ato_origem_id = ato`. Nunca deleta nem edita linha
   histórica.
2. Quadro resultante deve fechar em 100% (±0,01) — senão a transação aborta com 422
   `quadro_nao_fecha` e a soma.
3. Versão vigente atual → `historica` (`vigente_ate = data_registro`); cria nova
   `vigente` (`numero + 1`, `vigente_desde = data_registro`), grava
   `versao_resultante_id`, `validado_por/em`, status `concluido`, evento `validado`.
4. Snapshot `dados_antes` é preenchido no momento da validação se estava nulo.

Ato sem nenhuma alteração estruturada (ex.: ata de aprovação de contas) valida do mesmo
jeito e gera versão nova **só se** `tipo_ato` for `constituicao`, `alteracao_contratual`,
`transformacao`, `incorporacao`, `fusao`, `cisao` (atos que alteram o contrato social);
os demais concluem sem nova versão.

## API (grupo `empresa`, middleware `empresa.contexto`, prefixo `societario/`)

| Método/rota | Habilidade | Nota |
|---|---|---|
| GET visao-geral | visualizar | indicadores (§4.1 sem obrigações) + tabela de sociedades + últimos atos |
| GET/POST sociedades, GET/PUT/DELETE sociedades/{id} | visualizar/cadastrar/editar/excluir | index paginado com busca por razão/CNPJ/sócio/administrador, filtro status; DELETE só sem atos (senão inativar) |
| GET sociedades/{id}/ficha | visualizar | aba Visão Geral: dados + capital + sócios vigentes + administradores vigentes + último ato + versão vigente |
| GET/POST sociedades/{id}/participacoes, PUT/DELETE participacoes/{id}, POST participacoes/{id}/encerrar | editar | manuais (sem ato) permitidos; `?historico=1` inclui encerradas; resposta traz `soma_percentual`, `quadro_fecha` |
| idem para administracoes | editar | |
| GET/POST sociedades/{id}/atos, GET/PUT atos/{id}, POST atos/{id}/transicao {para, motivo?}, POST atos/{id}/cancelar | editar | transição valida guardas |
| POST atos/{id}/documentos (multipart papel+arquivo) / POST atos/{id}/minuta {documento_id \| gerar_de_modelo_id} / GET .../download / DELETE (só `anexo`) | editar | hash, versão |
| GET/POST/PUT/DELETE atos/{id}/alteracoes | editar | DELETE bloqueado após validação |
| POST atos/{id}/validar | validar_registros | §15 |
| GET sociedades/{id}/versoes, GET versoes/{id} | visualizar | |
| GET pessoas, GET pessoas/{parteId} | visualizar | Partes com papéis derivados; ficha cruzada |
| GET sociedades/{id}/posicao?data=YYYY-MM-DD | visualizar | reconstrução na data (§10.3) — só quadro+administração nesta fatia |

Escopo por `empresa_id` em toda query; 404 para id de outra empresa (padrão da casa).

## Permissões (§21)

`Plano::MODULOS_DISPONIVEIS` += `societario`; form de planos do admin lista o módulo;
`PermissaoService::MAPA_MODULO_PLANO['societario'] = 'societario'`; `HabilidadeSeeder`
gera `societario.visualizar/cadastrar/editar/excluir` + extras `societario.gerar_documentos`
(usado na fatia C), `societario.aprovar_minutas` (transição para `aguardando_assinatura`),
`societario.validar_registros`. Owner sempre pode. `CatalogoDeModulosTest` cobre o prefixo.

## Telas (front, padrão da casa, `Tabs` da UI)

Menu "SOCIETÁRIO" (moduloPlano `societario`) com filhos: Visão Geral, Sociedades,
Pessoas, Atos. Organograma e Obrigações entram na fatia B.

- **Visão Geral**: 4 indicadores (sociedades, sócios distintos, administradores
  distintos, atos em andamento) — "obrigações pendentes/pendências críticas" ficam
  como cards desabilitados "em breve"; tabela de sociedades (capital, sócios, admins,
  último ato, status); lista dos 10 últimos atos; botão "+ Nova Sociedade". Exportar
  XLSX client-side (padrão `xlsx`).
- **Sociedades**: tabela §5 com busca e filtros; linha abre a Ficha.
- **Ficha da Sociedade**: abas Visão Geral, Sócios (vigentes + toggle histórico + adicionar/encerrar), Administração (idem), Atos e Versões (linha do tempo de versões V1..Vn com o ato de cada uma; lista de atos com status), Documentos (todos os `ato_documentos` da sociedade por papel). Abas Obrigações/Regras aparecem desabilitadas "fatia B".
- **Ato (detalhe)**: cabeçalho com workflow (stepper dos 8 estados, botões de transição conforme guarda e habilidade), documentos por papel (upload; minuta abre no editor de Documentos), alterações estruturadas (formulário por tipo), botão **Validar registro** (modal com resumo do que será aplicado + soma do quadro), linha do tempo (`Timeline` componente novo reutilizável, extraído do padrão da notificação extrajudicial).
- **Pessoas**: lista de Partes com chips de papéis e contagem de sociedades; ficha com sociedades/percentuais/cargos/atos relacionados.

## Fora de escopo (fatia A)

Obrigações, regras, checklists, organograma, relatório PDF da Visão Geral, IA (geração,
conferência, chat), participação indireta, alertas. Edição de dados históricos.

## Critérios de aceitação

**Módulo e permissões**
1. Empresa sem `societario` no plano não vê o menu e recebe 403 nas rotas; com o módulo, usuário sem habilidade recebe 403 por rota conforme tabela; owner passa em tudo.
2. `CatalogoDeModulosTest` cobre o prefixo `societario`.

**Sociedades e pessoas**
3. Criar sociedade com CNPJ de Parte PJ existente vincula (não duplica); CNPJ novo cria a Parte junto.
4. Sociedade cadastrada aparece como candidata a sócia de outra (é uma Parte PJ).
5. Busca por nome de sócio/administrador encontra a sociedade.
6. Ficha da pessoa lista as sociedades em que participa com percentual vigente, cargos e atos relacionados; papéis derivados corretos (sócio/administrador/representante/procurador).

**Participações e administração**
7. Participações vigentes somam 100% → `quadro_fecha = true`; ao encerrar uma, a linha ganha `data_fim` e `status = encerrada` e continua listada com `?historico=1`.
8. Nenhum endpoint edita `data_inicio`/`ato_origem_id` de registro encerrado (422).
9. `posicao?data=` reconstrói quadro e administração numa data passada usando início/fim.

**Atos, documentos, versões**
10. Numeração `ATO-2026-0001` sequencial por empresa e `ordem` por sociedade.
11. Transição fora da ordem → 422; `registrado` sem documento registrado → 422; `concluido` por transição direta → 422 (só via validar).
12. Upload de documento registrado grava hash SHA-256 e `versao`; segundo upload do mesmo papel vira `versao 2` e o anterior permanece.
13. Minuta vinculada é um `Documento` do módulo Documentos (abre no editor); ato pode ter minuta gerada de um modelo da empresa.
14. Cancelar ato exige motivo, grava trilha e impede novas transições; ato `concluido` não pode ser cancelado nem excluído (422).

**Validação (§15)**
15. Validar ato de constituição com quadro 100% cria V1 vigente e participações/administrações com `ato_origem_id`.
16. Validar alteração de quadro: registros anteriores encerrados na `data_registro` com `ato_encerramento_id`, novos criados, V(n) histórica com `vigente_ate`, V(n+1) vigente — tudo numa transação; quadro resultante ≠ 100% aborta com 422 e nada muda.
17. Alteração de endereço/razão social aplicada na Parte da sociedade; capital aplicado na sociedade; `dados_antes` preenchido.
18. Ata de aprovação de contas validada conclui sem criar versão.
19. Sempre existe no máximo uma versão vigente por sociedade (teste força concorrência lógica: duas validações seguidas).

**Auditoria**
20. Toda transição e validação gera `ato_eventos` com usuário; models societários têm `Auditable`.

**Regressão**
21. Suíte verde; nada muda para empresas sem o módulo.
