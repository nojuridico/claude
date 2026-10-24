<?php

namespace App\Mail;

use App\Models\EmailTemplate;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Email diario consolidando todas as notificacoes pendentes da empresa
 * para um usuario, com link direto para cada item (e redirect pos-login).
 *
 * O template (assunto/corpo/rodape) e' editavel pelo admin atraves de
 * EmailTemplate::TIPO_ALERTA_DIGEST. A lista de avisos e' renderizada
 * em HTML e injetada no placeholder {{LISTA_AVISOS}}.
 */
class DigestDiarioMail extends Mailable
{
    use Queueable, SerializesModels;

    private string $assuntoProcessado;
    private string $corpoProcessado;
    private string $rodapeProcessado;

    /**
     * @param string $nomeUsuario
     * @param string $nomeEmpresa
     * @param string $nomeSistema
     * @param string $frontendUrl Base URL do frontend (sem trailing slash)
     * @param array $itens Lista de itens do digest, cada um:
     *                     ['categoria','titulo','detalhes','dias','vencimento','deep_link']
     */
    public function __construct(
        public string $nomeUsuario,
        public string $nomeEmpresa,
        public string $nomeSistema,
        public string $frontendUrl,
        public array $itens,
    ) {
        $this->frontendUrl = rtrim($frontendUrl, '/');
        $this->processarTemplate();
    }

    private function processarTemplate(): void
    {
        $template = EmailTemplate::obterTemplate(EmailTemplate::TIPO_ALERTA_DIGEST);

        $qtd = count($this->itens);
        $variaveis = [
            '{{NOME_EMPRESA}}' => $this->nomeEmpresa,
            '{{NOME_USUARIO}}' => $this->nomeUsuario,
            '{{NOME_SISTEMA}}' => $this->nomeSistema,
            '{{QTD_AVISOS}}' => (string) $qtd,
            '{{PLURAL_AVISOS}}' => $qtd > 1 ? 's' : '',
            '{{LISTA_AVISOS}}' => $this->renderizarListaAvisos(),
        ];

        $resultado = $template->substituirVariaveis($variaveis);
        $this->assuntoProcessado = $resultado['assunto'];
        $this->corpoProcessado = $resultado['corpo'];
        $this->rodapeProcessado = $resultado['rodape'];
    }

    private function renderizarListaAvisos(): string
    {
        $rows = '<table style="width:100%; border-collapse:collapse;">';
        foreach ($this->itens as $item) {
            $dias = $item['dias'] ?? 99;
            $cor = $dias <= 3 ? '#dc2626' : ($dias <= 10 ? '#d97706' : '#0A05A1');
            $href = $this->frontendUrl . '/login?redirect=' . urlencode($item['deep_link'] ?? '/');

            $categoria = htmlspecialchars($item['categoria'] ?? 'Aviso');
            $titulo = htmlspecialchars($item['titulo'] ?? '');
            $detalhes = !empty($item['detalhes']) ? htmlspecialchars($item['detalhes']) : null;
            $vencimentoStr = !empty($item['vencimento']) ? ' · vence em ' . htmlspecialchars($item['vencimento']) : '';
            $diasStr = isset($item['dias']) ? ' · ' . (int) $item['dias'] . ' dia' . ((int) $item['dias'] === 1 ? '' : 's') : '';

            $rows .= '<tr><td style="padding:12px 0; border-bottom:1px solid #eef0f5;">';
            $rows .= '<p style="margin:0; font-size:11px; letter-spacing:.12em; color:#6b7280; text-transform:uppercase;">' . $categoria . $vencimentoStr . $diasStr . '</p>';
            $rows .= '<p style="margin:4px 0 0; font-size:15px; font-weight:bold; color:#111;">' . $titulo . '</p>';
            if ($detalhes) {
                $rows .= '<p style="margin:4px 0 0; font-size:13px; color:#4b5563;">' . $detalhes . '</p>';
            }
            $rows .= '<p style="margin:8px 0 0;"><a href="' . htmlspecialchars($href) . '" style="display:inline-block; background:' . $cor . '; color:#fff; padding:6px 14px; border-radius:6px; font-size:12px; font-weight:bold; text-decoration:none;">Acessar item</a></p>';
            $rows .= '</td></tr>';
        }
        $rows .= '</table>';
        return $rows;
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
            view: 'emails.digest-diario',
            with: [
                'corpo' => $this->corpoProcessado,
                'rodape' => $this->rodapeProcessado,
                'nomeEmpresa' => $this->nomeEmpresa,
            ],
        );
    }
}
