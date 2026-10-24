# IA que lê e busca dentro dos documentos — especificação

Branch: `ia-busca-documentos`. Modelo: **OpenAI `gpt-5.6-luna`**.

## Pedido

"O usuário deve conseguir perguntar sobre tudo no documento, informações detalhadas, pedir para
buscar se nesse contrato tem uma cláusula X."

## Decisão central: sem embeddings na primeira versão

"Esse contrato tem a cláusula X?" é uma pergunta de **ausência**. Busca vetorial devolve os N
trechos mais parecidos; quando nenhum bate, o modelo não distingue "não existe" de "não veio na
busca" — e responde "não consta" com uma confiança que não tem. Em contrato, a falsa ausência é o
erro mais caro. Com contexto de 1.050.000 tokens, o documento inteiro cabe na pergunta.

- **Um documento** → texto completo no contexto, resposta com citação literal e página.
- **Vários documentos** → busca FULLTEXT no MySQL para localizar candidatos, e o modelo **lê** os
  candidatos para confirmar e citar.
- Embeddings só se a busca por palavra se provar insuficiente (fora deste escopo).

## Contrato compartilhado entre as partes

### Tabela `documento_textos` (parte B cria; C e D só leem)

| coluna | tipo | observação |
|---|---|---|
| `id` | bigint | |
| `documento_id` | FK `documentos`, cascade, **unique** | uma linha por documento (arquivo atual) |
| `empresa_id` | FK `empresas`, cascade | desnormalizado para a busca já filtrar por empresa |
| `texto` | LONGTEXT null | com marcadores de página `[[PÁGINA n]]` quando a origem tem páginas |
| `metodo` | string(20) null | `html`, `docx`, `pdf_texto`, `ocr_ia` |
| `status` | string(20) | `pendente`, `pronto`, `sem_texto`, `falhou` |
| `erro` | text null | motivo legível quando `falhou`/`sem_texto` |
| `hash_origem` | string(64) null | sha256 do arquivo (ou do `conteudo_html`) — re-extrai quando muda |
| `paginas` | int null | |
| `tokens_estimados` | int null | `ceil(mb_strlen(texto) / 4)` |
| `extraido_em` | timestamp null | |
| timestamps | | |

Índice **FULLTEXT** em `texto`. Índice em (`empresa_id`, `status`).

Model `App\Models\DocumentoTexto`; `Documento` ganha `texto(): HasOne`.

### Serviço `App\Services\Documentos\TextoDocumentoService` (parte B)

- `marcarPendente(Documento $d): void` — barato, chamado quando o arquivo/conteúdo muda.
- `extrair(Documento $d, bool $permitirOcr = true): DocumentoTexto` — idempotente pelo hash.
- `pronto(Documento $d): ?DocumentoTexto` — só devolve quando `status = pronto`.

Origem do texto, em ordem: `conteudo_html` (tira tags, preserva parágrafos) → DOCX (PhpWord) →
PDF com camada de texto confiável → **OCR pelo próprio Luna** (o PDF vai como `file` input, já
suportado por `AiService::callOpenAIWithFile`), transcrição fiel com `[[PÁGINA n]]`.

A extração de PDF **reaproveita a lógica cuidadosa que já existe** em
`Services/Societario/ContextoSocietarioService` (`textoDeDocx`, `textoDePdf`,
`temFonteCidSemToUnicode`): fonte CID sem `ToUnicode` produz texto com cara de texto e conteúdo
errado. Essa lógica vai para um lugar compartilhado e o societário passa a delegar a ela, sem
mudar comportamento — os 407 testes do societário protegem isso.

### Processamento: comando agendado, nunca na requisição

Produção **não tem worker de fila** (armadilha em `docs/DEPLOY.md`). Então:

- `documentos:extrair-textos {--limite=20}` agendado a cada 5 minutos com `withoutOverlapping()`,
  processando `pendente` e documentos sem linha (serve de backfill).
- Upload, geração e nova versão só chamam `marcarPendente()`.

### Custo em créditos

- OCR de ingestão: ação `ocr_documento`, **0 crédito**. É custo da plataforma (~R$ 0,006/página no
  Luna), registrado no ledger para a margem, sem cobrar do cliente por algo que ele não disparou.
- Perguntar a um documento: ação `perguntar_documento`, **1 crédito**. No Luna, até um documento de
  centenas de páginas custa menos que o valor de um crédito, então preço fixo basta.
- Busca entre documentos: acontece no chat com ferramentas (`chat_com_ferramentas`, já 2 créditos).

## Segurança — inegociável

- `empresa_id` vem sempre do contexto autenticado, nunca do modelo.
- Sigilo de pasta: toda leitura de `documento_textos` passa por `Documento` (que tem o global scope
  `PastaSigilosaScope`) ou reaplica o mesmo crivo. **Texto de documento que a pessoa não pode ver
  não chega ao modelo.**
- Permissão: `arquivos.visualizar` para perguntar/buscar.

## Partes

| | Parte | Depende de |
|---|---|---|
| A | Trocar para `gpt-5.6-luna` no `AiService` | — |
| B | Extração, tabela, comando, OCR | A (só a interface do OCR) |
| C | Perguntar a um documento (endpoint + painel) | A, B |
| D | Buscar entre documentos (ferramentas do chat) | A, B |
