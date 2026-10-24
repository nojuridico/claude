<?php

namespace App\Services;

use App\Models\Assinatura;
use App\Models\Certidao;
use App\Models\Documento;
use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\NotificacaoExtrajudicialAnexo;
use App\Models\Procuracao;
use App\Models\Societario\AtoDocumento;

/**
 * Limite de armazenamento (GB) por empresa. O limite vem do Plano ativo da
 * empresa, mas pode ser sobreposto por um valor customizado cadastrado
 * diretamente na empresa (excecao pontual). Soma o tamanho de todos os
 * arquivos armazenados (documentos, modelos, certidoes, procuracoes, anexos de
 * notificacao extrajudicial e documentos de ato societario).
 */
class StorageQuotaService
{
    private const BYTES_POR_GB = 1024 * 1024 * 1024;

    public function consultarUso(int $empresaId): array
    {
        $empresa = Empresa::find($empresaId);

        $assinatura = Assinatura::where('empresa_id', $empresaId)
            ->where('ativo', true)
            ->whereDate('data_fim', '>=', now())
            ->with('plano')
            ->first();

        $limiteGb = $empresa?->limite_armazenamento_gb_customizado
            ?? $assinatura?->plano?->limite_armazenamento_gb;

        $usadoBytes = $this->calcularBytesUsados($empresaId);

        $limiteBytes = $limiteGb !== null ? (int) round(((float) $limiteGb) * self::BYTES_POR_GB) : null;

        return [
            'limite_gb' => $limiteGb !== null ? (float) $limiteGb : null,
            'limite_bytes' => $limiteBytes,
            'usado_bytes' => $usadoBytes,
            'usado_gb' => round($usadoBytes / self::BYTES_POR_GB, 3),
            'disponivel_bytes' => $limiteBytes !== null ? max(0, $limiteBytes - $usadoBytes) : null,
            'atingiu_limite' => $limiteBytes !== null && $usadoBytes >= $limiteBytes,
        ];
    }

    /**
     * Verifica se um novo arquivo de $tamanhoBytes cabe no espaco disponivel da empresa.
     */
    public function verificarEspacoDisponivel(int $empresaId, int $tamanhoBytes): array
    {
        $uso = $this->consultarUso($empresaId);

        if ($uso['limite_bytes'] === null) {
            return ['permitido' => true, 'uso' => $uso];
        }

        $permitido = ($uso['usado_bytes'] + $tamanhoBytes) <= $uso['limite_bytes'];

        return [
            'permitido' => $permitido,
            'uso' => $uso,
            'mensagem' => $permitido ? null : sprintf(
                'Limite de armazenamento atingido (%.2f GB de %.2f GB usados). Livre espaço ou fale com o administrador para aumentar o limite.',
                $uso['usado_gb'],
                $uso['limite_gb']
            ),
        ];
    }

    /**
     * Soma os bytes de todo arquivo que a empresa gravou no disco.
     *
     * O tamanho sai sempre da coluna que o upload ja gravou -- nunca de
     * `Storage::size`. Medir pelo disco custaria um `stat` por arquivo a cada
     * abertura da tela e a cada upload, e quebraria em qualquer disco remoto;
     * a coluna e a fonte que o resto do sistema ja usa.
     *
     * Cada familia entra UMA vez. A regra que decide: conta quem tem arquivo
     * proprio no disco. Por isso a minuta do ato societario fica de fora --
     * ver o comentario em `atoDocumentos`.
     */
    private function calcularBytesUsados(int $empresaId): int
    {
        $documentos = (int) Documento::where('empresa_id', $empresaId)->sum('tamanho_arquivo');
        $modelos = (int) Modelo::where('empresa_id', $empresaId)->sum('tamanho_bytes');
        $certidoes = (int) Certidao::where('empresa_id', $empresaId)->sum('tamanho_bytes');
        $procuracoes = (int) Procuracao::where('empresa_id', $empresaId)->sum('tamanho_bytes');
        $anexosNotificacao = $this->anexosDeNotificacaoExtrajudicial($empresaId);
        $documentosDeAto = $this->atoDocumentos($empresaId);

        return $documentos
            + $modelos
            + $certidoes
            + $procuracoes
            + $anexosNotificacao
            + $documentosDeAto;
    }

    /**
     * Anexos de notificacao extrajudicial (resposta recebida, comprovante,
     * evidencia de cumprimento). Cada linha tem arquivo proprio no disco, sem
     * excecao: o controller so cria a linha depois de conferir o `put`.
     */
    private function anexosDeNotificacaoExtrajudicial(int $empresaId): int
    {
        return (int) NotificacaoExtrajudicialAnexo::where('empresa_id', $empresaId)->sum('tamanho');
    }

    /**
     * Documentos de ato societario -- so os que tem arquivo proprio.
     *
     * `arquivo` nulo e a minuta: ela NAO tem copia propria, ela E um
     * `Documento` do modulo Documentos (a linha de `ato_documentos` guarda so
     * o vinculo e uma copia do tamanho, para exibicao). Somar essas linhas
     * contaria o mesmo Word duas vezes -- e como cada revisao da minuta entra
     * como versao nova apontando para o mesmo documento, o engano se
     * multiplicaria a cada rodada de negociacao.
     *
     * Ja as versoes de `assinado`, `registrado` e `anexo` sao arquivos
     * distintos no disco (reenviar nunca substitui, cria `versao + 1` e a
     * anterior fica), entao todas contam.
     */
    private function atoDocumentos(int $empresaId): int
    {
        return (int) AtoDocumento::where('empresa_id', $empresaId)
            ->whereNotNull('arquivo')
            ->sum('tamanho');
    }
}
