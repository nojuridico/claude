<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class EmailTemplate extends Model
{
    use HasFactory;

    protected $fillable = [
        'tipo',
        'assunto',
        'corpo',
        'rodape',
        'ativo',
    ];

    protected $casts = [
        'ativo' => 'boolean',
    ];

    // Tipos de templates disponíveis
    const TIPO_USUARIO_CRIADO = 'usuario_criado';
    const TIPO_RECUPERACAO_SENHA = 'recuperacao_senha';
    const TIPO_ALERTA_DIGEST = 'alerta_digest';
    const TIPO_PARTE_CADASTRADA = 'parte_cadastrada';
    const TIPO_OBRIGACAO_CADASTRADA = 'obrigacao_cadastrada';
    const TIPO_CONFIRMACAO_EMAIL = 'confirmacao_email';
    const TIPO_EMAIL_CONFIRMADO = 'email_confirmado';
    const TIPO_CONTA_BLOQUEADA = 'conta_bloqueada';
    const TIPO_EXCLUSAO_CODIGO = 'exclusao_conta_codigo';
    const TIPO_EXCLUSAO_CONCLUIDA = 'exclusao_conta_concluida';
    const TIPO_EXCLUSAO_AVISO_OWNER = 'exclusao_conta_aviso_owner';

    // Labels para os tipos
    public static function getTiposDisponiveis(): array
    {
        return [
            self::TIPO_USUARIO_CRIADO => 'Usuário Criado',
            self::TIPO_RECUPERACAO_SENHA => 'Recuperação de Senha',
            self::TIPO_ALERTA_DIGEST => 'Alerta de Vencimentos (Digest Diário)',
            self::TIPO_PARTE_CADASTRADA => 'Parte Cadastrada (formulário público)',
            self::TIPO_OBRIGACAO_CADASTRADA => 'Obrigação Cadastrada (documento)',
            self::TIPO_CONFIRMACAO_EMAIL => 'Confirmação de e-mail (cadastro)',
            self::TIPO_EMAIL_CONFIRMADO => 'E-mail confirmado',
            self::TIPO_CONTA_BLOQUEADA => 'Conta bloqueada por tentativas de login',
            self::TIPO_EXCLUSAO_CODIGO => 'Exclusão de conta — código de confirmação',
            self::TIPO_EXCLUSAO_CONCLUIDA => 'Exclusão de conta — concluída',
            self::TIPO_EXCLUSAO_AVISO_OWNER => 'Exclusão de conta — aviso ao responsável',
        ];
    }

    // Variáveis disponíveis por tipo
    const VARIAVEIS = [
        self::TIPO_USUARIO_CRIADO => [
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'Email do usuário',
            '{{SENHA}}' => 'Senha gerada',
            '{{URL_SISTEMA}}' => 'URL do sistema',
        ],
        self::TIPO_RECUPERACAO_SENHA => [
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'Email do usuário',
            '{{SENHA_TEMPORARIA}}' => 'Senha temporária gerada',
            '{{URL_SISTEMA}}' => 'URL do sistema',
        ],
        self::TIPO_ALERTA_DIGEST => [
            '{{NOME_EMPRESA}}' => 'Nome da empresa do destinatário',
            '{{NOME_USUARIO}}' => 'Nome do usuário destinatário',
            '{{NOME_SISTEMA}}' => 'Nome do sistema (configuração SaaS)',
            '{{QTD_AVISOS}}' => 'Quantidade de avisos do dia',
            '{{PLURAL_AVISOS}}' => 'Letra "s" quando houver mais de um aviso',
            '{{LISTA_AVISOS}}' => 'Bloco HTML com a lista de avisos (substituído automaticamente)',
        ],
        self::TIPO_PARTE_CADASTRADA => [
            '{{NOME_EMPRESA}}' => 'Nome da empresa que recebe o aviso',
            '{{NOME_PARTE}}' => 'Nome / Razão Social da parte cadastrada',
            '{{TIPO_PARTE}}' => 'Tipo da parte (PF ou PJ)',
            '{{DOCUMENTO}}' => 'CPF ou CNPJ informado',
            '{{EMAIL_PARTE}}' => 'E-mail informado pela parte',
            '{{TELEFONE_PARTE}}' => 'Telefone informado pela parte',
            '{{CIDADE_UF}}' => 'Cidade/UF informados',
            '{{DATA_CADASTRO}}' => 'Data e hora do cadastro',
            '{{URL_SISTEMA}}' => 'URL do sistema',
        ],
        self::TIPO_OBRIGACAO_CADASTRADA => [
            '{{NOME_EMPRESA}}' => 'Nome da empresa que recebe o aviso',
            '{{NOME_USUARIO}}' => 'Nome do usuário destinatário',
            '{{DOCUMENTO_TITULO}}' => 'Título do documento vinculado',
            '{{OBRIGACAO_DESCRICAO}}' => 'Descrição da obrigação cadastrada',
            '{{DATA_VALIDADE}}' => 'Data de vencimento da obrigação',
            '{{ALERTA_DIAS}}' => 'Dias configurados para alerta',
            '{{DATA_CADASTRO}}' => 'Data e hora do cadastro',
            '{{URL_DOCUMENTO}}' => 'Link para abrir o documento no sistema',
            '{{URL_SISTEMA}}' => 'URL do sistema',
        ],
        self::TIPO_CONFIRMACAO_EMAIL => [
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'E-mail a confirmar',
            '{{URL_CONFIRMACAO}}' => 'Link de confirmação',
            '{{CODIGO}}' => 'Código de 6 dígitos',
            '{{HORAS_EXPIRACAO}}' => 'Horas até expirar',
            '{{NOME_SISTEMA}}' => 'Nome do sistema',
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
        ],
        self::TIPO_EMAIL_CONFIRMADO => [
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'E-mail confirmado',
            '{{URL_SISTEMA}}' => 'URL do sistema',
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
        ],
        self::TIPO_CONTA_BLOQUEADA => [
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'E-mail da conta',
            '{{IP}}' => 'IP da tentativa',
            '{{DATA_HORA}}' => 'Data e hora do bloqueio',
            '{{MINUTOS_BLOQUEIO}}' => 'Duração do bloqueio em minutos',
            '{{TENTATIVAS}}' => 'Número de tentativas falhas',
            '{{URL_RECUPERAR_SENHA}}' => 'Link de recuperação de senha',
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
        ],
        self::TIPO_EXCLUSAO_CODIGO => [
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'E-mail da conta',
            '{{CODIGO}}' => 'Código de 6 dígitos',
            '{{MINUTOS_EXPIRACAO}}' => 'Minutos até o código expirar',
            '{{NOME_SISTEMA}}' => 'Nome do sistema',
        ],
        self::TIPO_EXCLUSAO_CONCLUIDA => [
            '{{NOME_USUARIO}}' => 'Nome do usuário',
            '{{EMAIL}}' => 'E-mail da conta excluída',
            '{{DATA_HORA}}' => 'Data e hora da exclusão',
            '{{NOME_SISTEMA}}' => 'Nome do sistema',
        ],
        self::TIPO_EXCLUSAO_AVISO_OWNER => [
            '{{NOME_OWNER}}' => 'Nome do responsável avisado',
            '{{NOME_USUARIO}}' => 'Nome de quem excluiu a conta',
            '{{NOME_EMPRESA}}' => 'Nome da empresa',
            '{{DATA_HORA}}' => 'Data e hora da exclusão',
            '{{URL_SISTEMA}}' => 'URL do sistema',
            '{{NOME_SISTEMA}}' => 'Nome do sistema',
        ],
    ];

    // Templates padrão
    const TEMPLATES_PADRAO = [
        self::TIPO_USUARIO_CRIADO => [
            'assunto' => 'Seu acesso foi criado — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Acesso à plataforma</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Bem-vindo ao {{NOME_SISTEMA}}</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Seu acesso foi criado para <strong>{{NOME_EMPRESA}}</strong>.</p>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Use as credenciais abaixo para entrar:</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">E-mail<br><span style="color:#111827; font-size:14px; font-weight:600;">{{EMAIL}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Senha provisória<br><span style="color:#111827; font-size:14px; font-weight:600;">{{SENHA}}</span></p>
    </div>
    <p style="margin:0 0 0; color:#4b5563; font-size:15px; line-height:1.65;">Por segurança, troque a senha no primeiro acesso.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Acessar a plataforma</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. E-mail automático — não responda.',
        ],
        self::TIPO_RECUPERACAO_SENHA => [
            'assunto' => 'Recuperação de senha — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Segurança</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Recuperação de senha</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Geramos uma senha provisória para o seu acesso.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">E-mail<br><span style="color:#111827; font-size:14px; font-weight:600;">{{EMAIL}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Senha provisória<br><span style="color:#111827; font-size:14px; font-weight:600;">{{SENHA_TEMPORARIA}}</span></p>
    </div>
    <p style="margin:0 0 0; color:#4b5563; font-size:15px; line-height:1.65;">Troque a senha logo após entrar. Se não foi você quem pediu, avise o administrador da sua conta.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Entrar e trocar a senha</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Se você não solicitou, entre em contato conosco.',
        ],
        self::TIPO_ALERTA_DIGEST => [
            'assunto' => '[{{NOME_EMPRESA}}] {{QTD_AVISOS}} aviso{{PLURAL_AVISOS}} do dia',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Resumo do dia</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Avisos de {{NOME_EMPRESA}}</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Você tem <strong>{{QTD_AVISOS}}</strong> aviso{{PLURAL_AVISOS}} pendente{{PLURAL_AVISOS}} hoje.</p>
    {{LISTA_AVISOS}}
</div>',
            'rodape' => 'Resumo enviado uma vez por dia. Para parar de receber, ajuste suas permissões em Notificações.',
        ],
        self::TIPO_PARTE_CADASTRADA => [
            'assunto' => 'Nova parte cadastrada — {{NOME_PARTE}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Cadastro de partes</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Uma nova parte concluiu o cadastro</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Os dados abaixo foram preenchidos por <strong>{{NOME_PARTE}}</strong> no formulário público de cadastro.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Tipo<br><span style="color:#111827; font-size:14px; font-weight:600;">{{TIPO_PARTE}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Documento<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DOCUMENTO}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">E-mail<br><span style="color:#111827; font-size:14px; font-weight:600;">{{EMAIL_PARTE}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Telefone<br><span style="color:#111827; font-size:14px; font-weight:600;">{{TELEFONE_PARTE}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Cidade / UF<br><span style="color:#111827; font-size:14px; font-weight:600;">{{CIDADE_UF}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Cadastrado em<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_CADASTRO}}</span></p>
    </div>
    <p style="margin:0 0 0; color:#4b5563; font-size:15px; line-height:1.65;">Acesse a plataforma para revisar e aprovar os dados informados.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Revisar cadastro</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Aviso automático do formulário público de cadastro.',
        ],
        self::TIPO_OBRIGACAO_CADASTRADA => [
            'assunto' => 'Nova obrigação — {{DOCUMENTO_TITULO}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Obrigações</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Nova obrigação cadastrada</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Uma obrigação foi vinculada ao documento <strong>{{DOCUMENTO_TITULO}}</strong>.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Obrigação<br><span style="color:#111827; font-size:14px; font-weight:600;">{{OBRIGACAO_DESCRICAO}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Vencimento<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_VALIDADE}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Alertar com<br><span style="color:#111827; font-size:14px; font-weight:600;">{{ALERTA_DIAS}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Cadastrada em<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_CADASTRO}}</span></p>
    </div>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_DOCUMENTO}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Abrir documento</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Aviso automático enviado após o cadastro de obrigação.',
        ],
        self::TIPO_CONFIRMACAO_EMAIL => [
            'assunto' => 'Confirme seu e-mail — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Confirmação de e-mail</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Confirme seu e-mail</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Recebemos um cadastro com o endereço <strong>{{EMAIL}}</strong>. Confirme que ele é seu para liberar todos os recursos da conta.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_CONFIRMACAO}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Confirmar meu e-mail</a>
    </div>
    <table role="presentation" style="width:100%; border-collapse:collapse; margin:28px 0 18px;">
        <tr>
            <td style="width:44%; border-bottom:1px solid #ececf0; font-size:0; line-height:0;">&nbsp;</td>
            <td style="padding:0 12px; color:#9096a2; font-size:10px; font-weight:700; letter-spacing:0.18em; white-space:nowrap;">OU USE O CÓDIGO</td>
            <td style="width:44%; border-bottom:1px solid #ececf0; font-size:0; line-height:0;">&nbsp;</td>
        </tr>
    </table>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:20px; margin:0 0 20px; text-align:center;">
        <span style="font-family:Courier,monospace; font-size:31px; font-weight:700; color:#0b0b0f; letter-spacing:9px; text-indent:9px;">{{CODIGO}}</span>
    </div>
    <p style="margin:0; color:#9096a2; font-size:13px; line-height:1.6;">O link e o código expiram em <strong>{{HORAS_EXPIRACAO}} horas</strong>. Se não foi você quem criou esta conta, ignore este e-mail.</p>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. E-mail automático — não responda.',
        ],
        self::TIPO_EMAIL_CONFIRMADO => [
            'assunto' => 'E-mail confirmado — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Tudo certo</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">E-mail confirmado</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Pronto, <strong>{{NOME_USUARIO}}</strong>. O endereço <strong>{{EMAIL}}</strong> foi confirmado e sua conta está com todos os recursos liberados.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0; color:#4b5563; font-size:14px; line-height:1.65;">Agora você pode convidar usuários para a sua equipe, enviar documentos para assinatura e disparar AR digital.</p>
    </div>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Acessar a plataforma</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. E-mail automático — não responda.',
        ],
        self::TIPO_CONTA_BLOQUEADA => [
            'assunto' => 'Acesso bloqueado temporariamente — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Alerta de segurança</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Acesso bloqueado temporariamente</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Registramos <strong>{{TENTATIVAS}}</strong> tentativas de login sem sucesso na conta <strong>{{EMAIL}}</strong>. Por segurança, o acesso fica bloqueado por <strong>{{MINUTOS_BLOQUEIO}} minutos</strong>.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Data e hora<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_HORA}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Endereço IP<br><span style="color:#111827; font-size:14px; font-weight:600;">{{IP}}</span></p>
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Tentativas<br><span style="color:#111827; font-size:14px; font-weight:600;">{{TENTATIVAS}}</span></p>
    </div>
    <div style="background-color:#fff7ed; border-left:3px solid #f97316; border-radius:0 8px 8px 0; padding:14px 16px; margin:20px 0;">
        <p style="margin:0; color:#9a3412; font-size:14px; line-height:1.6;"><strong>Foi você?</strong> Aguarde o prazo acima e tente novamente. Se esqueceu a senha, use a recuperação abaixo.</p>
    </div>
    <p style="margin:0 0 0; color:#4b5563; font-size:15px; line-height:1.65;"><strong>Não foi você?</strong> Alguém pode estar tentando adivinhar sua senha. Recomendamos trocá-la assim que o bloqueio terminar.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_RECUPERAR_SENHA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Recuperar minha senha</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Você recebeu este alerta porque houve tentativas de acesso à sua conta.',
        ],
        self::TIPO_EXCLUSAO_CODIGO => [
            'assunto' => 'Código para excluir sua conta — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Exclusão de conta</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Confirme a exclusão da sua conta</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. Recebemos um pedido para excluir a conta <strong>{{EMAIL}}</strong>. Digite o código abaixo na tela de exclusão para concluir.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0; text-align:center;">
        <span style="font-family:Courier,monospace; font-size:30px; font-weight:700; color:#0A05A1; letter-spacing:10px; text-indent:10px; line-height:1;">{{CODIGO}}</span>
    </div>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">O código expira em <strong>{{MINUTOS_EXPIRACAO}} minutos</strong>.</p>
    <div style="background-color:#fff7ed; border-left:3px solid #f97316; border-radius:0 8px 8px 0; padding:14px 16px; margin:20px 0;">
        <p style="margin:0; color:#9a3412; font-size:14px; line-height:1.6;"><strong>A exclusão não tem volta.</strong> Seu nome e seu e-mail são substituídos de forma definitiva e você perde o acesso. Os documentos, modelos e horas que você registrou continuam com a empresa, sem identificar você.</p>
    </div>
    <p style="margin:0; color:#4b5563; font-size:15px; line-height:1.65;">Se não foi você quem pediu, <strong>ignore este e-mail</strong> e troque sua senha: nada acontece sem o código.</p>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Você recebeu este código porque alguém pediu a exclusão desta conta.',
        ],
        self::TIPO_EXCLUSAO_CONCLUIDA => [
            'assunto' => 'Sua conta foi excluída — {{NOME_SISTEMA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Exclusão de conta</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Sua conta foi excluída</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_USUARIO}}</strong>. A conta <strong>{{EMAIL}}</strong> foi excluída e seus dados pessoais foram anonimizados. Esta é a última mensagem que enviamos para este endereço.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Data e hora<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_HORA}}</span></p>
        <p style="margin:0; color:#6b7280; font-size:12px;">Conta<br><span style="color:#111827; font-size:14px; font-weight:600;">{{EMAIL}}</span></p>
    </div>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;"><strong>O que foi apagado:</strong> seu nome, seu e-mail, sua senha, seu avatar, suas notificações e o endereço de IP das suas ações registradas.</p>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;"><strong>O que a empresa mantém:</strong> os documentos e modelos que você criou, as horas lançadas e os chamados abertos — agora sem identificar você. São registros da empresa, que ela tem obrigação de guardar.</p>
    <p style="margin:0; color:#4b5563; font-size:15px; line-height:1.65;">Nossas cópias de segurança guardam 7 dias de histórico, então o dado original desaparece por completo nesse prazo. O endereço <strong>{{EMAIL}}</strong> está livre para um novo cadastro a partir de agora.</p>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Este é um e-mail automático — por favor, não responda.',
        ],
        self::TIPO_EXCLUSAO_AVISO_OWNER => [
            'assunto' => 'Um usuário excluiu a conta — {{NOME_EMPRESA}}',
            'corpo' => '<div style="background-color:#ffffff; padding:26px 28px 22px; border-bottom:1px solid #ececf0;">
    <img src="{{URL_LOGO}}" alt="{{NOME_SISTEMA}}" width="152" style="display:block; width:152px; max-width:152px; height:auto; border:0;">
    <p style="margin:12px 0 0; color:#9096a2; font-size:10px; font-weight:600; letter-spacing:0.18em; text-transform:uppercase;">Gestão jurídica operacional</p>
</div>
<div style="padding:32px 28px;">
    <p style="margin:0 0 10px; color:#6b7280; font-size:10px; font-weight:700; letter-spacing:0.18em; text-transform:uppercase;">Aviso ao responsável</p>
    <h1 style="margin:0 0 18px; color:#0b0b0f; font-size:25px; font-weight:700; letter-spacing:-0.02em; line-height:1.25;">Um usuário excluiu a própria conta</h1>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Olá, <strong>{{NOME_OWNER}}</strong>. <strong>{{NOME_USUARIO}}</strong> excluiu a própria conta e não tem mais acesso a <strong>{{NOME_EMPRESA}}</strong>.</p>
    <div style="background-color:#f6f6f8; border:1px solid #ececf0; border-radius:10px; padding:16px 18px; margin:20px 0;">
        <p style="margin:0 0 8px; color:#6b7280; font-size:12px;">Data e hora<br><span style="color:#111827; font-size:14px; font-weight:600;">{{DATA_HORA}}</span></p>
        <p style="margin:0; color:#6b7280; font-size:12px;">Empresa<br><span style="color:#111827; font-size:14px; font-weight:600;">{{NOME_EMPRESA}}</span></p>
    </div>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Nada foi perdido: documentos, modelos, horas lançadas e chamados continuam onde estavam. A autoria deles agora aparece como usuário removido, porque o nome foi anonimizado a pedido do titular.</p>
    <p style="margin:0 0 16px; color:#4b5563; font-size:15px; line-height:1.65;">Vale conferir se alguma pasta sigilosa, obrigação ou demanda dependia só dessa pessoa.</p>
    <div style="margin:26px 0 4px;">
        <a href="{{URL_SISTEMA}}" style="display:inline-block; background-color:#0A05A1; color:#ffffff; text-decoration:none; padding:13px 26px; border-radius:9px; font-weight:600; font-size:14px;">Abrir o sistema</a>
    </div>
</div>',
            'rodape' => '© {{ANO}} {{NOME_SISTEMA}}. Você recebeu este aviso por ser responsável pela empresa.',
        ],
    ];

    /**
     * Obter template global ou padrão
     */
    public static function obterTemplate(string $tipo): self
    {
        $template = self::where('tipo', $tipo)->where('ativo', true)->first();

        if (!$template) {
            // Retornar template padrão
            $template = new self();
            $template->tipo = $tipo;
            $template->assunto = self::TEMPLATES_PADRAO[$tipo]['assunto'] ?? '';
            $template->corpo = self::TEMPLATES_PADRAO[$tipo]['corpo'] ?? '';
            $template->rodape = self::TEMPLATES_PADRAO[$tipo]['rodape'] ?? '';
        }

        return $template;
    }

    /**
     * Substituir variáveis no template
     */
    public function substituirVariaveis(array $variaveis): array
    {
        // Adicionar variáveis globais
        $variaveis['{{DATA_ATUAL}}'] = now()->format('d/m/Y');
        $variaveis['{{ANO}}'] = date('Y');
        // Nome do produto (nao da empresa cliente): usado no cabecalho de
        // marca de todo template. Só consulta a config quando o Mailable
        // nao passou o valor, para nao gerar query desnecessaria.
        $variaveis['{{NOME_SISTEMA}}'] ??= ConfiguracaoSaas::getConfig()?->nome_sistema ?: 'NoJurídico';

        $variaveis['{{URL_LOGO}}'] ??= rtrim(config('app.frontend_url', config('app.url')), '/') . '/brand/logo-nojuridico.png';

        $assunto = $this->assunto;
        $corpo = $this->corpo;
        $rodape = $this->rodape ?? '';

        foreach ($variaveis as $chave => $valor) {
            $assunto = str_replace($chave, $valor ?? '', $assunto);
            $corpo = str_replace($chave, $valor ?? '', $corpo);
            $rodape = str_replace($chave, $valor ?? '', $rodape);
        }

        return [
            'assunto' => $assunto,
            'corpo' => $corpo,
            'rodape' => $rodape,
        ];
    }
}
