<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Notificacao extends Model
{
    protected $table = 'notificacoes';

    protected $fillable = [
        'user_id',
        'empresa_id',
        'ticket_id',
        'procuracao_id',
        'certidao_id',
        'obrigacao_id',
        'documento_id',
        'obrigacao_societaria_id',
        'notificacao_extrajudicial_id',
        'parte_id',
        'user_empresa_id',
        'dias_antes_vencimento',
        'admin',
        'tipo',
        'titulo',
        'mensagem',
        'lida',
        'email_enviado',
        'email_enviado_em',
    ];

    protected $casts = [
        'admin' => 'boolean',
        'lida' => 'boolean',
        'email_enviado' => 'boolean',
        'email_enviado_em' => 'datetime',
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    protected $appends = ['deep_link'];

    /**
     * Devolve o caminho frontend (relativo) para o item da notificacao.
     * Ex.: /procuracoes/123, /certidoes/45, /tickets/9, /contratos/77.
     * Se nao houver item especifico, devolve null.
     */
    public function getDeepLinkAttribute(): ?string
    {
        if ($this->ticket_id) {
            return "/tickets/{$this->ticket_id}";
        }
        if ($this->procuracao_id) {
            return "/procuracoes/{$this->procuracao_id}";
        }
        if ($this->certidao_id) {
            return "/certidoes/{$this->certidao_id}";
        }
        if ($this->obrigacao_id) {
            // Tenta achar o documento dono dessa obrigacao
            $obrigacao = $this->relationLoaded('obrigacao') ? $this->obrigacao : Obrigacao::find($this->obrigacao_id);
            if ($obrigacao && $obrigacao->documento_id) {
                return "/arquivos?documento={$obrigacao->documento_id}";
            }
            return '/contratos';
        }
        if ($this->documento_id) {
            return "/arquivos?documento={$this->documento_id}";
        }
        // Obrigacao SOCIETARIA -- outra coisa da `obrigacao_id` acima, que e a
        // obrigacao contratual do modulo Documentos.
        if ($this->obrigacao_societaria_id) {
            return "/societario/obrigacoes/{$this->obrigacao_societaria_id}";
        }
        // Notificacao EXTRAJUDICIAL -- a tela de Detalhes, onde o prazo, o
        // retorno e o cumprimento sao tratados.
        if ($this->notificacao_extrajudicial_id) {
            return "/notificacoes-extrajudiciais/{$this->notificacao_extrajudicial_id}";
        }
        // Parte cadastrada pelo formulario publico: a tela de Detalhes, onde o
        // cadastro pendente e conferido e aprovado.
        if ($this->parte_id) {
            return "/partes/{$this->parte_id}";
        }
        // VINCULO do usuario com a empresa (nao o usuario): e o id que
        // `/usuarios/:id` recebe, e ele sobrevive -- inativo -- a anonimizacao
        // da conta, que e quando o aviso ao responsavel e emitido.
        if ($this->user_empresa_id) {
            return "/usuarios/{$this->user_empresa_id}";
        }
        return null;
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function empresa()
    {
        return $this->belongsTo(Empresa::class);
    }

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function obrigacao()
    {
        return $this->belongsTo(Obrigacao::class);
    }

    public function obrigacaoSocietaria()
    {
        return $this->belongsTo(\App\Models\Societario\ObrigacaoSocietaria::class, 'obrigacao_societaria_id');
    }

    public function notificacaoExtrajudicial()
    {
        return $this->belongsTo(NotificacaoExtrajudicial::class, 'notificacao_extrajudicial_id');
    }

    public function certidao()
    {
        return $this->belongsTo(Certidao::class);
    }

    public function procuracao()
    {
        return $this->belongsTo(Procuracao::class);
    }

    public function parte()
    {
        return $this->belongsTo(Parte::class);
    }

    public function userEmpresa()
    {
        return $this->belongsTo(UserEmpresa::class, 'user_empresa_id');
    }

    /**
     * Notificar empresa sobre resposta do admin no ticket
     */
    public static function notificarEmpresa(int $userId, int $empresaId, int $ticketId, string $titulo, string $mensagem)
    {
        return self::create([
            'user_id' => $userId,
            'empresa_id' => $empresaId,
            'ticket_id' => $ticketId,
            'admin' => false,
            'tipo' => 'ticket_resposta_admin',
            'titulo' => $titulo,
            'mensagem' => $mensagem,
            'lida' => false,
        ]);
    }

    /**
     * Notificar admin sobre nova mensagem da empresa no ticket
     */
    public static function notificarAdmin(int $ticketId, string $titulo, string $mensagem)
    {
        return self::create([
            'user_id' => null,
            'empresa_id' => null,
            'ticket_id' => $ticketId,
            'admin' => true,
            'tipo' => 'ticket_nova_mensagem',
            'titulo' => $titulo,
            'mensagem' => $mensagem,
            'lida' => false,
        ]);
    }
}
