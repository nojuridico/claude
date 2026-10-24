<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use App\Models\Parte;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ParteCadastradaMail extends Mailable
{
    use Queueable, SerializesModels;

    public Parte $parte;
    public ?string $nomeEmpresa;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(Parte $parte, ?string $nomeEmpresa = null)
    {
        $this->parte = $parte;
        $this->nomeEmpresa = $nomeEmpresa;
        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        $template = EmailTemplate::obterTemplate(EmailTemplate::TIPO_PARTE_CADASTRADA);

        $cidadeUf = trim(implode('/', array_filter([$this->parte->cidade, $this->parte->uf])));

        $variaveis = [
            '{{NOME_EMPRESA}}' => $this->nomeEmpresa ?? 'NoJurídico',
            '{{NOME_PARTE}}' => $this->parte->nome_fantasia ?? $this->parte->razao_social ?? 'Parte sem nome',
            '{{TIPO_PARTE}}' => strtoupper($this->parte->tipo ?? ''),
            '{{DOCUMENTO}}' => $this->parte->documento ?? '—',
            '{{EMAIL_PARTE}}' => $this->parte->email ?? '—',
            '{{TELEFONE_PARTE}}' => $this->parte->telefone ?? '—',
            '{{CIDADE_UF}}' => $cidadeUf !== '' ? $cidadeUf : '—',
            '{{DATA_CADASTRO}}' => optional($this->parte->cadastro_externo_em)->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i'),
            '{{URL_SISTEMA}}' => config('app.url'),
        ];

        $resultado = $template->substituirVariaveis($variaveis);
        $this->assuntoProcessado = $resultado['assunto'];
        $this->corpoProcessado = $resultado['corpo'];
        $this->rodapeProcessado = $resultado['rodape'];
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: $this->assuntoProcessado);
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
