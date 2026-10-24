<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use App\Models\Societario\AdministracaoSocietaria;
use App\Models\Societario\ParticipacaoSocietaria;
use App\Models\Societario\Sociedade;
use Illuminate\Support\Str;
use App\Traits\Auditable;

class Parte extends Model
{
    use HasFactory, Auditable;

    protected $fillable = [
        'empresa_id',
        'tipo',
        'documento',
        'nome_fantasia',
        'razao_social',
        'representante_legal_nome',
        'documento_representante_legal',
        'email_representante',
        'telefone_representante',
        'cep',
        'logradouro',
        'numero',
        'bairro',
        'cidade',
        'uf',
        'complemento',
        'email',
        'telefone',
        'estado_civil',
        'regime_casamento',
        'profissao',
        'nacionalidade',
        'conjuge',
        'conjuge_nome',
        'conjuge_documento',
        'conjuge_telefone',
        'conjuge_email',
        'conjuge_endereco_diferente',
        'conjuge_cep',
        'conjuge_logradouro',
        'conjuge_numero',
        'conjuge_complemento',
        'conjuge_bairro',
        'conjuge_cidade',
        'conjuge_uf',
        'conjuge_nacionalidade',
        'conjuge_profissao',
        'documento_rg_cnh',
        'documento_cartao_cnpj',
        'documento_contrato_social',
        'documento_representante',
        'ativo',
        'status_cadastro',
        'token_cadastro',
        'token_expira_em',
        'observacao_status',
        'ip_cadastro',
        'user_agent_cadastro',
        'cadastro_externo_em',
    ];

    protected function casts(): array
    {
        return [
            'ativo' => 'boolean',
            'conjuge' => 'boolean',
            'conjuge_endereco_diferente' => 'boolean',
            'token_expira_em' => 'datetime',
            'cadastro_externo_em' => 'datetime',
        ];
    }

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function notificacoesExtrajudiciais(): HasMany
    {
        return $this->hasMany(NotificacaoExtrajudicial::class);
    }

    /**
     * A Sociedade que esta Parte E, quando ela e uma PJ do modulo Societario.
     * Null para toda Parte que nao foi cadastrada como sociedade -- os papeis
     * societarios sao DERIVADOS das relacoes, nunca colunas na Parte.
     */
    public function sociedade(): HasOne
    {
        return $this->hasOne(Sociedade::class, 'parte_id');
    }

    /** Participacoes desta Parte como socia (vigentes e historicas). */
    public function participacoes(): HasMany
    {
        return $this->hasMany(ParticipacaoSocietaria::class, 'socio_parte_id');
    }

    /** Cargos de administracao desta Parte (vigentes e historicos). */
    public function administracoes(): HasMany
    {
        return $this->hasMany(AdministracaoSocietaria::class, 'pessoa_parte_id');
    }

    /**
     * Procuracoes em que esta Parte e a OUTORGADA -- quem recebeu poderes.
     * E de onde sai o papel `procurador` da ficha de pessoas (secao 7).
     */
    public function procuracoesRecebidas(): HasMany
    {
        return $this->hasMany(Procuracao::class, 'parte_outorgado_id');
    }

    /**
     * Gera um token único.
     * Se $horasValidade for null, o token nao expira.
     */
    public function gerarToken(?int $horasValidade = 48): string
    {
        $this->token_cadastro = Str::random(64);
        $this->token_expira_em = $horasValidade === null ? null : now()->addHours($horasValidade);
        $this->save();
        return $this->token_cadastro;
    }

    /**
     * Verifica se o token está expirado.
     * token_expira_em = null significa SEM expiracao (nunca expira).
     */
    public function tokenExpirado(): bool
    {
        if ($this->token_expira_em === null) return false;
        return $this->token_expira_em->isPast();
    }

    /**
     * O nome com que esta Parte aparece na tela -- a UNICA fonte de verdade.
     *
     * As duas colunas trocam de papel conforme o tipo, do jeito que o
     * formulario de Partes as rotula (`ParteFormPage`):
     *
     * - PF: `nome_fantasia` e o "Nome Completo" (obrigatorio) e `razao_social`
     *   e o "Nome Alternativo" (apelido, opcional);
     * - PJ: `razao_social` e a razao social (obrigatoria) e `nome_fantasia` e o
     *   nome fantasia.
     *
     * Por isso a ordem do fallback se inverte: exibir o apelido de uma pessoa
     * fisica no lugar do nome completo dela seria mostrar o dado errado.
     *
     * Quem usa isto precisa da coluna `tipo` carregada -- um `select` parcial
     * sem ela faz a Parte ser tratada como PF.
     */
    public function nomeExibicao(): string
    {
        $nome = $this->isPessoaJuridica()
            ? ($this->razao_social ?: $this->nome_fantasia)
            : ($this->nome_fantasia ?: $this->razao_social);

        return $nome ?: 'Sem nome';
    }

    /** Acessor do mesmo nome de exibicao, para uso em string/blade. */
    public function getNomeExibicaoAttribute(): string
    {
        return $this->nomeExibicao();
    }

    /**
     * Verifica se é pessoa física
     */
    public function isPessoaFisica(): bool
    {
        return $this->tipo === 'pf';
    }

    /**
     * Verifica se é pessoa jurídica
     */
    public function isPessoaJuridica(): bool
    {
        return $this->tipo === 'pj';
    }
}

