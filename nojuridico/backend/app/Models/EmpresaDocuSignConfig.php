<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EmpresaDocuSignConfig extends Model
{
    protected $table = 'empresa_docusign_configs';

    protected $fillable = [
        'empresa_id',
        'integration_key',
        'user_id',
        'account_id',
        'private_key',
        'ambiente_producao',
        'ativo',
    ];

    protected $casts = [
        'ambiente_producao' => 'boolean',
        'ativo' => 'boolean',
    ];

    protected $hidden = [
        'integration_key',
        'user_id',
        'account_id',
        'private_key',
    ];

    public function empresa(): BelongsTo
    {
        return $this->belongsTo(Empresa::class);
    }

    /**
     * URL base do OAuth: account-d.docusign.com (demo) ou account.docusign.com (prod)
     */
    public function getOAuthBaseUrl(): string
    {
        return $this->ambiente_producao
            ? 'https://account.docusign.com'
            : 'https://account-d.docusign.com';
    }

    /**
     * URL base da REST API eSignature: depende do account_id (descoberta via userinfo).
     * Para demo, eh https://demo.docusign.net/restapi
     * Para producao, varia (na1/na2/eu1...). Por padrao retorna demo se sandbox.
     */
    public function getApiBaseUrl(): string
    {
        return $this->ambiente_producao
            ? 'https://www.docusign.net/restapi'
            : 'https://demo.docusign.net/restapi';
    }

    public function getDecryptedIntegrationKey(): ?string
    {
        return $this->safeDecrypt($this->integration_key);
    }

    public function getDecryptedUserId(): ?string
    {
        return $this->safeDecrypt($this->user_id);
    }

    public function getDecryptedAccountId(): ?string
    {
        return $this->safeDecrypt($this->account_id);
    }

    public function getDecryptedPrivateKey(): ?string
    {
        return $this->safeDecrypt($this->private_key);
    }

    public function setIntegrationKeyAttribute($value): void
    {
        $this->attributes['integration_key'] = $value ? encrypt($value) : null;
    }

    public function setUserIdAttribute($value): void
    {
        $this->attributes['user_id'] = $value ? encrypt($value) : null;
    }

    public function setAccountIdAttribute($value): void
    {
        $this->attributes['account_id'] = $value ? encrypt($value) : null;
    }

    public function setPrivateKeyAttribute($value): void
    {
        $this->attributes['private_key'] = $value ? encrypt($value) : null;
    }

    private function safeDecrypt(?string $value): ?string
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
