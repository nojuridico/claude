<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ExclusaoContaCodigoMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(
        public string $nomeUsuario,
        public string $email,
        public string $codigo,
        public int $minutosExpiracao,
        public string $nomeSistema = 'NoJurídico',
    ) {
        $processado = EmailTemplate::obterTemplate(EmailTemplate::TIPO_EXCLUSAO_CODIGO)
            ->substituirVariaveis([
                '{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
                '{{EMAIL}}' => htmlspecialchars($this->email, ENT_QUOTES),
                '{{CODIGO}}' => $this->codigo,
                '{{MINUTOS_EXPIRACAO}}' => (string) $this->minutosExpiracao,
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
            'nomeEmpresa' => $this->nomeSistema,
        ]);
    }
}
