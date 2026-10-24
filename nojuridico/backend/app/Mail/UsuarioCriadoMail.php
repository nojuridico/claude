<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class UsuarioCriadoMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $nomeUsuario;
    public string $email;
    public string $senha;
    public ?string $nomeEmpresa;

    // Dados processados do template
    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(string $nomeUsuario, string $email, string $senha, ?string $nomeEmpresa = null)
    {
        $this->nomeUsuario = $nomeUsuario;
        $this->email = $email;
        $this->senha = $senha;
        $this->nomeEmpresa = $nomeEmpresa;

        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        // Buscar template global
        $template = EmailTemplate::obterTemplate(EmailTemplate::TIPO_USUARIO_CRIADO);

        // Preparar variáveis para substituição
        $variaveis = [
            '{{NOME_EMPRESA}}' => $this->nomeEmpresa ?? 'NoJurídico',
            '{{NOME_USUARIO}}' => $this->nomeUsuario,
            '{{EMAIL}}' => $this->email,
            '{{SENHA}}' => $this->senha,
            '{{URL_SISTEMA}}' => config('app.url'),
            '{{DATA_ATUAL}}' => now()->format('d/m/Y'),
            '{{ANO}}' => date('Y'),
        ];

        $resultado = $template->substituirVariaveis($variaveis);
        $this->assuntoProcessado = $resultado['assunto'];
        $this->corpoProcessado = $resultado['corpo'];
        $this->rodapeProcessado = $resultado['rodape'];
    }

    private function getTemplatePadrao(): EmailTemplate
    {
        $template = new EmailTemplate();
        $template->assunto = EmailTemplate::TEMPLATES_PADRAO[EmailTemplate::TIPO_USUARIO_CRIADO]['assunto'];
        $template->corpo = EmailTemplate::TEMPLATES_PADRAO[EmailTemplate::TIPO_USUARIO_CRIADO]['corpo'];
        $template->rodape = EmailTemplate::TEMPLATES_PADRAO[EmailTemplate::TIPO_USUARIO_CRIADO]['rodape'];
        return $template;
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->assuntoProcessado,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.template-dinamico',
            with: [
                'assunto' => $this->assuntoProcessado,
                'corpo' => $this->corpoProcessado,
                'rodape' => $this->rodapeProcessado,
                'nomeEmpresa' => $this->nomeEmpresa ?? 'NoJurídico',
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
