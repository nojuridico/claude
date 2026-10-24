<?php

namespace App\Traits;

use App\Models\ActivityLog;

/**
 * Trait para adicionar auditoria automática aos models
 * 
 * Use: use Auditable; no model
 */
trait Auditable
{
    /**
     * Boot do trait - registrar eventos
     */
    public static function bootAuditable(): void
    {
        // Ao criar
        static::created(function ($model) {
            ActivityLog::registrar(
                ActivityLog::ACAO_CREATED,
                class_basename($model),
                $model->id,
                null,
                $model->toArray(),
                class_basename($model) . ' criado'
            );
        });

        // Ao atualizar
        static::updated(function ($model) {
            $original = $model->getOriginal();
            $changes = $model->getChanges();

            // Não logar se só mudou updated_at
            if (count($changes) === 1 && isset($changes['updated_at'])) {
                return;
            }

            ActivityLog::registrar(
                ActivityLog::ACAO_UPDATED,
                class_basename($model),
                $model->id,
                $original,
                $model->toArray(),
                class_basename($model) . ' atualizado'
            );
        });

        // Ao excluir
        static::deleted(function ($model) {
            ActivityLog::registrar(
                ActivityLog::ACAO_DELETED,
                class_basename($model),
                $model->id,
                $model->toArray(),
                null,
                class_basename($model) . ' excluído'
            );
        });
    }
}
