<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmpresaZapSignConfig extends Model
{
    protected $table = 'empresa_zapsign_configs';

    protected $fillable = [
        'empresa_id',
        'api_token',
        'ambiente_producao',
        'ativo',
    ];

    protected $casts = [
        'ambiente_producao' => 'boolean',
        'ativo' => 'boolean',
    ];

    protected $hidden = [
        'api_token',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * URL base — ZapSign nao tem sandbox separado, ambiente eh controlado pelo proprio token
     * https://docs.zapsign.com.br
     */
    public function getApiBaseUrl(): string
    {
        return 'https://api.zapsign.com.br/api/v1';
    }

    public function getDecryptedToken(): ?string
    {
        if (!$this->api_token) {
            return null;
        }
        try {
            return decrypt($this->api_token);
        } catch (\Exception $e) {
            return $this->api_token;
        }
    }

    public function setApiTokenAttribute($value): void
    {
        $this->attributes['api_token'] = $value ? encrypt($value) : null;
    }
}
