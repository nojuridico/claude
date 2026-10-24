# Landing page — conteúdo original (extraído antes do redesign)

Extraído de `frontend/src/LandingPage.tsx` em 2026-08-20, antes de reconstruir a
página do zero. Este arquivo preserva o texto real (copy) usado na landing,
para reaproveitar na nova versão. Campos marcados como **[dinâmico]** vêm da
API (`/configuracoes-saas`, `/planos`, `/videos`) e não são texto fixo.

`{{nome_sistema}}` = nome do SaaS, carregado dinamicamente (config.nome_sistema).

---

## Nav

- Logo / wordmark **[dinâmico: logo_url ou nome_sistema]**
- Link: "Entrar" → `/login`
- Botão: "Começar" → `#planos`

## Hero

- Badge: "7 dias grátis pelo site"
- H1: "O seu jurídico **em um só lugar.**" (a parte em itálico/script é "em um só lugar.")
- Parágrafo: "Crie documentos, organize contratos, acompanhe obrigações e tenha apoio de inteligência artificial para operar o jurídico com mais segurança, clareza e velocidade."
- CTA primário: "Começar" (com ícone seta) → `#planos`
- CTA secundário: "Entrar" → `/login`
- Microcopy: "Teste gratuito de 7 dias pelo site."

### Card visual do hero (mockup de produto)

- Kicker: "{{nome_sistema}} Documentos"
- Chips de exemplo de variável: "CLIENTE.NOME", "CPF/CNPJ", "VALOR"
- Lista de 3 benefícios (com check ✔):
  1. **Gere documentos em minutos** — com informações preenchidas uma única vez.
  2. **Centralize contratos e histórico** — sem perder versão, prazo ou contexto.
  3. **Use IA como assistente** — para leitura e acompanhamento de obrigações.

## Seção "O problema"

- Eyebrow: "O problema"
- H2: "O problema não é o jurídico. **É como você está fazendo ele hoje.**"
- Parágrafo: "Quando contratos e documentos dependem de cópia, ajustes manuais e memória, o risco aumenta e o controle desaparece."

4 cards:

1. **Retrabalho** — "Você perde tempo refazendo o que já deveria estar pronto." / "Copiar contratos antigos, corrigir dados e revisar tudo manualmente consome horas que poderiam estar sendo usadas no negócio."
2. **Erros invisíveis** — "Um campo errado pode comprometer o documento inteiro." / "Nome trocado, data incorreta, cláusula antiga ou valor desatualizado são falhas pequenas que geram problemas grandes."
3. **Falta de controle** — "Você não sabe quais contratos vencem nem quais obrigações estão pendentes." / "Sem sistema, o acompanhamento depende de planilha, e-mail, agenda ou memória. E isso falha."
4. **Risco real** — "Quando o jurídico é improvisado, o passivo aparece depois." / "O que parece economia de tempo hoje pode virar atraso, prejuízo ou discussão jurídica amanhã."

## Seção "{{nome_sistema}} Documentos"

- Eyebrow: "{{nome_sistema}} Documentos"
- H2: "Documentos são o **centro da operação.**"
- Parágrafo: "Para quem quer gerar, organizar e controlar documentos jurídicos com mais velocidade e menos risco."

4 cards (ícone + título + descrição):

1. **Geração automática de contratos** (ícone FileText) — "Use modelos padronizados e gere documentos completos em poucos minutos."
2. **Dados inteligentes** (ícone Sparkles) — "Preencha uma única vez e reaproveite informações em vários documentos."
3. **Organização por cliente** (ícone ShieldCheck) — "Centralize contratos, versões e histórico em um só lugar."
4. **Pronto para assinatura** (ícone FileSignature) — "Integre com assinadores digitais do mercado e mantenha seu fluxo mais rápido."

## Seção "Vídeo da plataforma" **[condicional — só aparece se houver vídeos cadastrados]**

- Eyebrow: "Vídeo da plataforma"
- H2: "Mostre a plataforma **funcionando na prática.**"
- Parágrafo: descrição do primeiro vídeo **[dinâmico]**, ou fallback: "Veja em poucos minutos como gerar contratos, gerenciar partes e acelerar o seu fluxo jurídico."
- Grid de vídeos do YouTube **[dinâmico: título + descrição + youtube_id por vídeo]**

## Seção "IA aplicada"

- Eyebrow: "IA aplicada"
- H2: "A IA também funciona como **assistente.**"
- Parágrafo: "Além de apoiar a leitura de contratos, a inteligência artificial ajuda no acompanhamento do que precisa ser feito depois que o documento é assinado."

2 cards:

1. **Leitura e apoio operacional** (ícone Bot) — "A plataforma analisa o contrato e identifica cláusulas, responsabilidades, prazos e eventos relevantes para facilitar a gestão."
   - Lista: "Leitura automática de contratos" / "Identificação de obrigações e vencimentos" / "Apoio na organização do fluxo jurídico"
2. **Alertas e acompanhamento** (ícone Bell) — "A IA transforma o contrato em acompanhamento prático dentro do sistema, reduzindo o risco de esquecimento."
   - Lista: "Avisos de expiração de contrato" / "Lembretes de envio de relatórios" / "Controle contínuo das obrigações cadastradas"

- Nota/disclaimer: "A inteligência artificial funciona por integração com chave própria do usuário."

## Seção "Duas soluções"

- Eyebrow: "Soluções separadas"
- H2: "Duas soluções. **Dois produtos distintos.**"
- Parágrafo: "{{nome_sistema}} Documentos e {{nome_sistema}} Certidões são ofertas separadas. Cada uma atende uma necessidade específica, com proposta e contratação próprias."

2 cards:

1. Kicker "{{nome_sistema}} Documentos" — "Para criar, organizar e acompanhar documentos jurídicos." / "Ideal para quem precisa estruturar contratos, centralizar informações e operar o jurídico do dia a dia com mais controle."
2. Kicker "{{nome_sistema}} Certidões" — "Para análise e consulta estruturada de certidões." / "Ideal para quem precisa de leitura, identificação de riscos e relatórios para apoiar decisões envolvendo certidões."

## Seção "Planos" (`#planos`)

- Eyebrow: "Planos"
- H2: "Escolha a solução que **faz sentido para você.**"
- Parágrafo: "Sem excesso de opções. Cada produto tem sua proposta, sua lógica de contratação e seu uso específico."
- Grid de planos **[dinâmico: nome, descrição, valor, recursos/módulos, duração, se é destaque]** — vindos da API `/planos`.
  - Estado de carregamento: "Carregando planos..."
  - Card em destaque tem o kicker "Plano em destaque"
  - Preço formatado em BRL, com sufixo "/mês" ou "/ano"
  - Botão de cada card: "Contratar agora" → `/cadastro?plano={id}`
- Nota abaixo da grade: "Precisa de mais usuários ou um produto específico para certidões? Temos planos sob consulta para equipes e operações com necessidades personalizadas."

## Seção "Integrações"

- Eyebrow: "Integrações"
- H2: "Sem promessas confusas. **Com transparência.**"
- Parágrafo: "O {{nome_sistema}} se conecta com ferramentas já utilizadas no mercado para assinatura digital e inteligência artificial."

2 cards:

1. **Assinatura digital** (ícone FileSignature) — "Integração com assinadores do mercado, como parte complementar do fluxo de documentos."
2. **Inteligência artificial** (ícone Bot) — "Uso por integração, com chave própria do usuário, para leitura, assistência operacional e apoio à gestão jurídica."

- Nota: "Assinatura digital e IA são serviços contratados separadamente."

## CTA final

- H2: "O seu jurídico **em um só lugar.**" (repete o H1 do hero)
- Parágrafo: "Comece com 7 dias grátis e conheça o {{nome_sistema}}. Estruture seus documentos, suas obrigações e seu acompanhamento em um único lugar."
- Botão: "Começar agora" → `#planos`

## Footer

- "© {{ano atual}} {{nome_sistema}}. O seu jurídico em um só lugar."
- Links condicionais **[dinâmico, só aparecem se a URL existir na config]**: "Termos de uso", "Privacidade", "Segurança", e-mail de contato (`mailto:`).

## Banner de cookies

- Texto: "Este site usa cookies para melhorar sua experiência. Ao continuar você concorda com nossa Política de Privacidade." (link para `politicas_privacidade_url` quando existir)
- Botão: "Aceitar" (grava `nj_cookies_accepted` no localStorage)

## Outros elementos funcionais (não são copy, mas afetam a reconstrução)

- Widget de chat do WhatsApp (`WhatsAppChat`), mostrado só se `config.telefone` existir — usa `telefone` e `nome_sistema`.
- Fontes usadas no visual antigo: Funnel Display (display) + Fraunces itálico (destaque em "script") — específicas da landing, não usadas no resto do app.
- Paleta antiga: ink `#18130f`, accent `#FE8330`, blue `#0A05A1`, paper `#f5eee8` — será substituída pela paleta do design system atual (token `--primary` = laranja mais sóbrio).
