<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmpresaClickSignConfig extends Model
{
    protected $table = 'empresa_clicksign_configs';

    protected $fillable = [
        'empresa_id',
        'access_token',
        'ambiente_producao',
        'ativo',
    ];

    protected $casts = [
        'ambiente_producao' => 'boolean',
        'ativo' => 'boolean',
    ];

    protected $hidden = [
        'access_token', // Não expor token na serialização
    ];

    /**
     * Empresa dona da configuração
     */
    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * Retorna a URL base da API baseado no ambiente
     */
    public function getApiBaseUrl(): string
    {
        return $this->ambiente_producao
            ? 'https://app.clicksign.com'
            : 'https://sandbox.clicksign.com';
    }

    /**
     * Retorna o token descriptografado
     */
    public function getDecryptedToken(): ?string
    {
        if (!$this->access_token) {
            return null;
        }

        try {
            return decrypt($this->access_token);
        } catch (\Exception $e) {
            return $this->access_token; // Fallback se não estiver criptografado
        }
    }

    /**
     * Define o token criptografado
     */
    public function setAccessTokenAttribute($value): void
    {
        $this->attributes['access_token'] = $value ? encrypt($value) : null;
    }
}
