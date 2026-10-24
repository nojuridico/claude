<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use App\Models\Obrigacao;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ObrigacaoCadastradaMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    public function __construct(
        public Obrigacao $obrigacao,
        public string $nomeEmpresa,
        public string $nomeUsuario,
        public string $urlDocumento,
    ) {
        $this->obrigacao->loadMissing('documento');
        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        $template = EmailTemplate::obterTemplate(EmailTemplate::TIPO_OBRIGACAO_CADASTRADA);
        $alertaDias = $this->formatarAlertaDias($this->obrigacao->alerta_dias ?? []);

        $variaveis = [
            '{{NOME_EMPRESA}}' => $this->nomeEmpresa,
            '{{NOME_USUARIO}}' => $this->nomeUsuario,
            '{{DOCUMENTO_TITULO}}' => $this->obrigacao->documento?->titulo ?? 'Documento',
            '{{OBRIGACAO_DESCRICAO}}' => $this->obrigacao->descricao ?? 'Obrigação sem descrição',
            '{{DATA_VALIDADE}}' => optional($this->obrigacao->data_validade)->format('d/m/Y') ?? '—',
            '{{ALERTA_DIAS}}' => $alertaDias,
            '{{DATA_CADASTRO}}' => optional($this->obrigacao->created_at)->format('d/m/Y H:i') ?? now()->format('d/m/Y H:i'),
            '{{URL_DOCUMENTO}}' => $this->urlDocumento,
            '{{URL_SISTEMA}}' => config('app.frontend_url', config('app.url')),
        ];

        $resultado = $template->substituirVariaveis($variaveis);
        $this->assuntoProcessado = $resultado['assunto'];
        $this->corpoProcessado = $resultado['corpo'];
        $this->rodapeProcessado = $resultado['rodape'];
    }

    private function formatarAlertaDias(array $alertaDias): string
    {
        $dias = array_values(array_filter(array_map('intval', $alertaDias), fn ($dia) => $dia > 0));

        if (empty($dias)) {
            return '—';
        }

        return implode(', ', $dias) . ' dia' . (count($dias) === 1 && $dias[0] === 1 ? '' : 's') . ' antes';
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
                'nomeEmpresa' => $this->nomeEmpresa,
            ],
        );
    }

    public function attachments(): array
    {
        return [];
    }
}
