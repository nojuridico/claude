<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ExclusaoContaAvisoOwnerMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(
        public string $nomeOwner,
        public string $nomeUsuario,
        public string $nomeEmpresa,
        public string $dataHora,
        public string $urlSistema,
        public string $nomeSistema = 'NoJurídico',
    ) {
        $processado = EmailTemplate::obterTemplate(EmailTemplate::TIPO_EXCLUSAO_AVISO_OWNER)
            ->substituirVariaveis([
                '{{NOME_OWNER}}' => htmlspecialchars($this->nomeOwner, ENT_QUOTES),
                '{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
                '{{NOME_EMPRESA}}' => htmlspecialchars($this->nomeEmpresa, ENT_QUOTES),
                '{{DATA_HORA}}' => $this->dataHora,
                '{{URL_SISTEMA}}' => $this->urlSistema,
                '{{NOME_SISTEMA}}' => $this->nomeSistema,
            ]);

        $this->assuntoProcessado = $processado['assunto'];
        $this->corpoProcessado = $processado['corpo'];
        $this->rodapeProcessado = $processado['rodape'];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->assuntoProcessado);
    }

    public function content(): Content
    {
        return new Content(view: 'emails.template-dinamico', with: [
            'assunto' => $this->assuntoProcessado,
            'corpo' => $this->corpoProcessado,
            'rodape' => $this->rodapeProcessado,
            'nomeEmpresa' => $this->nomeEmpresa,
        ]);
    }
}
