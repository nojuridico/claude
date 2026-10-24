<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ContaBloqueadaMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(
        public string $nomeUsuario,
        public string $email,
        public string $ip,
        public string $dataHora,
        public int $minutosBloqueio,
        public int $tentativas,
        public string $urlRecuperarSenha,
        public ?string $nomeEmpresa = null,
    ) {
        $this->nomeEmpresa = $nomeEmpresa ?: 'NoJurídico';
        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        $processado = EmailTemplate::obterTemplate(EmailTemplate::TIPO_CONTA_BLOQUEADA)
            ->substituirVariaveis([
                '{{NOME_USUARIO}}' => htmlspecialchars($this->nomeUsuario, ENT_QUOTES),
                '{{EMAIL}}' => htmlspecialchars($this->email, ENT_QUOTES),
                '{{IP}}' => htmlspecialchars($this->ip, ENT_QUOTES),
                '{{DATA_HORA}}' => $this->dataHora,
                '{{MINUTOS_BLOQUEIO}}' => (string) $this->minutosBloqueio,
                '{{TENTATIVAS}}' => (string) $this->tentativas,
                '{{URL_RECUPERAR_SENHA}}' => $this->urlRecuperarSenha,
                '{{NOME_EMPRESA}}' => $this->nomeEmpresa,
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
