<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Credencial GreenSign (AR digital) de um cliente especifico. A GreenSign libera
 * um client_id/secret por CNPJ registrado — gerenciado pelo Admin em nome do cliente.
 */
class EmpresaGreenSignConfig extends Model
{
    protected $table = 'empresa_greensign_configs';

    protected $fillable = [
        'empresa_id',
        'client_id',
        'client_secret',
        'user_id',
        'email_remetente',
        'nome_remetente',
        'ambiente_producao',
        'ativo',
    ];

    protected $casts = [
        'ambiente_producao' => 'boolean',
        'ativo' => 'boolean',
    ];

    protected $hidden = [
        'client_id',
        'client_secret',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    public function getApiBaseUrl(): string
    {
        // URL de producao a confirmar com a GreenSign; QA usa ardigital.digital
        return 'https://ardigital.digital/APIGreenMail';
    }

    public function isConfigurado(): bool
    {
        return $this->client_id
            && $this->client_secret
            && $this->user_id
            && $this->email_remetente;
    }

    public function getDecryptedClientId(): ?string
    {
        return $this->safeDecrypt($this->client_id);
    }

    public function getDecryptedClientSecret(): ?string
    {
        return $this->safeDecrypt($this->client_secret);
    }

    public function setClientIdAttribute($value): void
    {
        $this->attributes['client_id'] = $value ? encrypt($value) : null;
    }

    public function setClientSecretAttribute($value): void
    {
        $this->attributes['client_secret'] = $value ? encrypt($value) : null;
    }

    protected function safeDecrypt(?string $value): ?string
    {
        if (!$value) {
            return null;
        }
        try {
            return decrypt($value);
        } catch (\Exception $e) {
            return $value;
        }
    }
}
