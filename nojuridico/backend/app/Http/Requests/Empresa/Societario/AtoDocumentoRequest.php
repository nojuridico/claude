<?php

namespace App\Http\Requests\Empresa\Societario;

use App\Models\Societario\AtoDocumento;
use Illuminate\Http\UploadedFile;

/**
 * Regras dos documentos do ato (classe de regras estaticas, padrao da casa).
 *
 * `minuta` tem DOIS caminhos, de proposito -- o cliente apontou que a minuta
 * nem sempre nasce dentro da plataforma (vem do contador, do cartorio, de
 * outro escritorio, so um Word simples):
 *
 * 1. VINCULO (`POST atos/{id}/minuta`): a minuta E um `Documento` do modulo
 *    Documentos -- ganha OnlyOffice, PDF e assinatura de graca.
 * 2. UPLOAD (aqui, `PAPEIS_DE_UPLOAD`): a minuta e um arquivo externo, fixo,
 *    igual a `assinado`/`registrado`/`anexo` -- sem editor, sem assinatura
 *    eletronica pela casa. Serve para quem so precisa anexar a minuta pronta
 *    ao ato, sem criar um Documento interno so para isso.
 *
 * Os dois coexistem no mesmo papel: a versao "ativa" e sempre a de maior
 * `versao`, venha ela de vinculo ou de upload.
 */
class AtoDocumentoRequest
{
    /** 25 MB, em KB (o que a regra `max` do Laravel espera). */
    public const TAMANHO_MAXIMO_KB = 25 * 1024;

    public const EXTENSOES = ['pdf', 'docx', 'jpg', 'jpeg', 'png'];

    /**
     * MIME real -> extensao com que o arquivo e gravado.
     *
     * A extensao NAO sai do nome enviado pelo cliente: o nome e um campo de
     * texto qualquer, e um `.pdf` que na verdade e outra coisa (ou um `.php`
     * disfarcado) viraria um arquivo com extensao mentirosa no disco. O MIME
     * aqui e o mesmo que a regra `mimes` acabou de aprovar -- Symfony o deduz
     * do CONTEUDO, nao do nome.
     */
    public const EXTENSAO_POR_MIME = [
        'application/pdf' => 'pdf',
        'application/x-pdf' => 'pdf',
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
        'image/jpeg' => 'jpg',
        'image/pjpeg' => 'jpg',
        'image/png' => 'png',
    ];

    /**
     * Papeis que sobem por upload -- os quatro. `minuta` entrou aqui junto
     * porque a minuta externa (arquivo pronto, sem Documento vinculado) e
     * exatamente um upload como os demais; o que a diferencia dos outros
     * papeis nao e a rota, e a EXISTENCIA do caminho alternativo de vinculo.
     */
    public const PAPEIS_DE_UPLOAD = [
        AtoDocumento::PAPEL_MINUTA,
        AtoDocumento::PAPEL_ASSINADO,
        AtoDocumento::PAPEL_REGISTRADO,
        AtoDocumento::PAPEL_ANEXO,
    ];

    /** @return array<string, mixed> */
    public static function regrasUpload(): array
    {
        return [
            'papel' => ['required', 'string', 'in:' . implode(',', self::PAPEIS_DE_UPLOAD)],
            'arquivo' => [
                'required',
                'file',
                'mimes:' . implode(',', self::EXTENSOES),
                'max:' . self::TAMANHO_MAXIMO_KB,
            ],
        ];
    }

    /** @return array<string, mixed> */
    public static function regrasMinuta(): array
    {
        return [
            'documento_id' => ['required', 'integer'],
        ];
    }

    /**
     * A extensao com que o upload aprovado vai para o disco.
     *
     * Cai em `guessExtension()` (a mesma funcao que a regra `mimes` usa) para o
     * caso de um MIME valido que o mapa nao liste, e so entao em `bin` -- que e
     * inerte de proposito: melhor um arquivo sem extensao util do que um com
     * extensao executavel.
     */
    public static function extensaoDe(UploadedFile $arquivo): string
    {
        $mime = strtolower((string) $arquivo->getMimeType());

        if (isset(self::EXTENSAO_POR_MIME[$mime])) {
            return self::EXTENSAO_POR_MIME[$mime];
        }

        $adivinhada = strtolower((string) $arquivo->guessExtension());

        return in_array($adivinhada, self::EXTENSOES, true) ? $adivinhada : 'bin';
    }

    /** @return array<string, string> */
    public static function mensagens(): array
    {
        return [
            'papel.required' => 'Informe o papel do documento.',
            'papel.in' => 'Papel inválido.',
            'arquivo.required' => 'Selecione o arquivo.',
            'arquivo.file' => 'Envio inválido: selecione um arquivo.',
            'arquivo.mimes' => 'Formatos aceitos: ' . implode(', ', self::EXTENSOES) . '.',
            'arquivo.max' => 'O arquivo deve ter no máximo 25 MB.',
            'documento_id.required' => 'Informe o documento da minuta.',
        ];
    }
}
