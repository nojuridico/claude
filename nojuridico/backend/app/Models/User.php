<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use App\Services\PermissaoService;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable, HasApiTokens;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'google_id',
        'avatar',
        'tipo',
        'subtipo',
        'ativo',
        'ver_todos_tickets',
        'setores_ids',
        'valor_hora',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Campos calculados incluidos na serializacao.
     *
     * @var list<string>
     */
    protected $appends = [
        'email_verificado',
        'anonimizado',
    ];

    /**
     * Conta excluida pelo proprio titular (LGPD). A linha continua existindo
     * para nao levar junto horas, tickets e autoria de documento — ver
     * AnonimizacaoService.
     */
    public function getAnonimizadoAttribute(): bool
    {
        return $this->anonimizado_em !== null;
    }

    /**
     * Contas que ainda representam uma pessoa. Usar em qualquer lugar que
     * escolha destinatario ou ofereca usuario para selecao: a conta anonimizada
     * tem endereco @anonimizado.invalid e nome generico.
     */
    public function scopeNaoAnonimizados($query)
    {
        return $query->whereNull('anonimizado_em');
    }

    /**
     * Se o usuario ja confirmou a posse do e-mail. Exposto como accessor (e
     * nao atribuido a mao no controller) porque um atributo dinamico setado
     * no model entra em $attributes: bastaria alguem acrescentar um save()
     * depois da atribuicao para o Eloquent tentar gravar uma coluna
     * "email_verificado" que nao existe, quebrando o login em producao.
     * Como accessor, e sempre derivado e nunca gravavel.
     */
    public function getEmailVerificadoAttribute(): bool
    {
        return $this->email_verified_at !== null;
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'anonimizado_em' => 'datetime',
            'password' => 'hashed',
            'ativo' => 'boolean',
            'ver_todos_tickets' => 'boolean',
            'setores_ids' => 'array',
            'valor_hora' => 'decimal:2',
            'bloqueado_ate' => 'datetime',
            'ultima_tentativa_falha' => 'datetime',
        ];
    }

    /**
     * Empresas vinculadas ao usuário
     */
    public function empresas()
    {
        return $this->belongsToMany(Empresa::class, 'user_empresas')
            ->withPivot('is_owner', 'grupo_id')
            ->withTimestamps();
    }

    public function notificacoesExtrajudiciaisResponsavel()
    {
        return $this->hasMany(\App\Models\NotificacaoExtrajudicial::class, 'responsavel_id');
    }

    /**
     * Retorna as habilidades do usuário para uma empresa específica
     */
    public function getHabilidadesParaEmpresa(int $empresaId): array
    {
        return PermissaoService::getHabilidades($this, $empresaId);
    }

    /**
     * Verifica se o usuário tem uma habilidade específica para uma empresa
     */
    public function temHabilidade(int $empresaId, string $habilidade): bool
    {
        return PermissaoService::temHabilidade($this, $empresaId, $habilidade);
    }

    /**
     * Verifica se o usuário é owner de uma empresa
     */
    public function isOwnerDaEmpresa(int $empresaId): bool
    {
        return $this->empresas()
            ->where('empresa_id', $empresaId)
            ->wherePivot('is_owner', true)
            ->exists();
    }
}

