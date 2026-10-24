<?php

namespace App\Services;

use App\Models\Modelo;
use App\Models\ModeloAdmin;
use App\Models\ModeloCampo;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/**
 * Copia uma minuta da biblioteca para o acervo de uma empresa.
 *
 * Existe um caminho so de proposito. O admin empurrando (enviarParaEmpresas) e
 * a empresa puxando (biblioteca/adotar) chamam este mesmo codigo — duas rotas
 * de copia em paralelo divergiriam na primeira correcao, e a que a empresa
 * usasse seria a que esqueceu de copiar os campos preenchiveis.
 */
class AdocaoModeloService
{
    /**
     * Cópia da minuta que a empresa já tem, ou null.
     */
    public static function jaAdotado(ModeloAdmin $modelo, int $empresaId): ?Modelo
    {
        return Modelo::where('empresa_id', $empresaId)
            ->where('modelo_admin_id', $modelo->id)
            ->first();
    }

    /**
     * Adota a minuta. Se a empresa já tem cópia, devolve a que existe — adotar
     * duas vezes é o erro mais provável do fluxo, e criar a segunda deixaria a
     * pessoa com dois modelos iguais sem saber qual editar.
     */
    public static function adotar(ModeloAdmin $modelo, int $empresaId, ?User $autor = null): Modelo
    {
        if ($existente = self::jaAdotado($modelo, $empresaId)) {
            return $existente;
        }

        $modelo->loadMissing('campos');

        return DB::transaction(function () use ($modelo, $empresaId, $autor) {
            $arquivo = self::copiarArquivo($modelo->arquivo_docx, $empresaId);

            $copia = Modelo::create([
                'empresa_id' => $empresaId,
                'modelo_admin_id' => $modelo->id,
                'nome' => $modelo->nome,
                'categoria' => $modelo->categoria,
                'descricao' => $modelo->descricao,
                'partes_labels' => $modelo->partes_labels,
                'arquivo_docx' => $arquivo,
                'tamanho_bytes' => $arquivo ? Storage::disk('public')->size($arquivo) : null,
                'tipo_template' => $modelo->tipo_template,
                'conteudo_html' => $modelo->conteudo_html,
                'versao' => $modelo->versao,
                // Congela a versao de origem: `versao` acima o cliente pode editar.
                'origem_versao' => $modelo->versao,
                'ativo' => true,
                'created_by' => $autor?->id,
            ]);

            self::copiarCampos($modelo, $copia);

            return $copia;
        });
    }

    /**
     * Copia os campos preenchiveis da minuta para a cópia da empresa.
     *
     * Reutilizado tanto por `adotar` quanto pelo `propagarAtualizacao` do
     * admin — os dois precisam recriar os mesmos campos a partir da mesma
     * minuta de origem, e so deve existir um lugar que sabe quais colunas
     * copiar.
     */
    public static function copiarCampos(ModeloAdmin $modelo, Modelo $copia): void
    {
        foreach ($modelo->campos as $campo) {
            ModeloCampo::create([
                'empresa_id' => $copia->empresa_id,
                'modelo_id' => $copia->id,
                'variavel' => $campo->variavel,
                'label' => $campo->label,
                'texto_ajuda' => $campo->texto_ajuda,
                'tipo' => $campo->tipo,
                'mascara' => $campo->mascara,
                'tamanho' => $campo->tamanho,
                'obrigatorio' => $campo->obrigatorio,
                'origem' => $campo->origem,
                'tabela_origem' => $campo->tabela_origem,
                'campo_origem' => $campo->campo_origem,
                'papel_parte' => $campo->papel_parte,
                'opcoes' => $campo->opcoes,
                'formula' => $campo->formula,
                'valor_padrao' => $campo->valor_padrao,
                'ordem' => $campo->ordem,
            ]);
        }
    }

    /**
     * Copia o arquivo da minuta para o caminho da empresa.
     *
     * Grava o destino e confere o retorno antes de qualquer coisa depender
     * dele — a mesma ordem segura aprendida no OnlyOffice. Registrar a linha e
     * falhar a copia produz modelo que nao abre.
     */
    public static function copiarArquivo(?string $origem, int $empresaId): ?string
    {
        if (!$origem || !Storage::disk('public')->exists($origem)) {
            return null;
        }

        $extensao = pathinfo($origem, PATHINFO_EXTENSION) ?: 'docx';
        $nomeNovo = 'modelo_' . time() . '_' . uniqid() . '.' . $extensao;
        $destino = 'modelos/' . $empresaId . '/' . $nomeNovo;

        if (!Storage::disk('public')->put($destino, Storage::disk('public')->get($origem))) {
            Log::error('Adocao de modelo: falha ao copiar o arquivo', [
                'origem' => $origem,
                'destino' => $destino,
                'empresa_id' => $empresaId,
            ]);

            throw new \RuntimeException('Não foi possível copiar o arquivo do modelo.');
        }

        return $destino;
    }
}
