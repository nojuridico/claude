<?php

namespace App\Http\Controllers;

use App\Mail\ParteCadastradaMail;
use App\Models\Parte;
use App\Models\ActivityLog;
use App\Services\AvisoService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Log;

class ParteCadastroExternoController extends Controller
{
    /**
     * Buscar dados pelo token (público)
     */
    public function buscarPorToken(string $token): JsonResponse
    {
        $parte = Parte::where('token_cadastro', $token)->first();

        if (!$parte) {
            return response()->json(['message' => 'Link inválido ou expirado'], 404);
        }

        if ($parte->tokenExpirado()) {
            return response()->json(['message' => 'Este link expirou. Solicite um novo link ao escritório.'], 410);
        }

        $empresa = $parte->empresa;

        $logoUrl = null;
        if ($empresa->logo) {
            $logoUrl = str_starts_with($empresa->logo, 'http')
                ? $empresa->logo
                : Storage::disk('public')->url($empresa->logo);
        }

        return response()->json([
            'empresa_nome' => $empresa->nome_fantasia ?? $empresa->razao_social ?? 'Escritório',
            'empresa_logo' => $logoUrl,
            'empresa_cor_primaria' => $empresa->cor_primaria ?? null,
            'empresa_cor_secundaria' => $empresa->cor_secundaria ?? null,
            'parte' => [
                'id' => $parte->id,
                'tipo' => $parte->tipo,
                'documento' => $parte->documento,
                'nome_fantasia' => $parte->nome_fantasia,
                'razao_social' => $parte->razao_social,
                'email' => $parte->email,
                'telefone' => $parte->telefone,
                'cep' => $parte->cep,
                'logradouro' => $parte->logradouro,
                'numero' => $parte->numero,
                'bairro' => $parte->bairro,
                'cidade' => $parte->cidade,
                'uf' => $parte->uf,
                'complemento' => $parte->complemento,
                'representante_legal_nome' => $parte->representante_legal_nome,
                'documento_representante_legal' => $parte->documento_representante_legal,
                'email_representante' => $parte->email_representante,
                'telefone_representante' => $parte->telefone_representante,
                'documento_rg_cnh' => $parte->documento_rg_cnh ? true : false,
                'documento_cartao_cnpj' => $parte->documento_cartao_cnpj ? true : false,
                'documento_contrato_social' => $parte->documento_contrato_social ? true : false,
                'documento_representante' => $parte->documento_representante ? true : false,
                'status_cadastro' => $parte->status_cadastro,
                'estado_civil' => $parte->estado_civil,
                'regime_casamento' => $parte->regime_casamento,
                'profissao' => $parte->profissao,
                'nacionalidade' => $parte->nacionalidade,
                'conjuge' => (bool) $parte->conjuge,
                'conjuge_nome' => $parte->conjuge_nome,
                'conjuge_documento' => $parte->conjuge_documento,
                'conjuge_telefone' => $parte->conjuge_telefone,
                'conjuge_email' => $parte->conjuge_email,
                'conjuge_endereco_diferente' => (bool) $parte->conjuge_endereco_diferente,
                'conjuge_cep' => $parte->conjuge_cep,
                'conjuge_logradouro' => $parte->conjuge_logradouro,
                'conjuge_numero' => $parte->conjuge_numero,
                'conjuge_complemento' => $parte->conjuge_complemento,
                'conjuge_bairro' => $parte->conjuge_bairro,
                'conjuge_cidade' => $parte->conjuge_cidade,
                'conjuge_uf' => $parte->conjuge_uf,
                'conjuge_nacionalidade' => $parte->conjuge_nacionalidade,
                'conjuge_profissao' => $parte->conjuge_profissao,
            ],
            'token_expira_em' => $parte->token_expira_em,
        ]);
    }

    /**
     * Salvar cadastro externo (público)
     */
    public function salvarCadastro(Request $request, string $token): JsonResponse
    {
        $parte = Parte::where('token_cadastro', $token)->first();

        if (!$parte) {
            return response()->json(['message' => 'Link inválido ou expirado'], 404);
        }

        if ($parte->tokenExpirado()) {
            return response()->json(['message' => 'Este link expirou. Solicite um novo link ao escritório.'], 410);
        }

        $validated = $request->validate([
            'tipo' => 'required|in:pf,pj',
            'documento' => 'nullable|string|max:20',
            'nome_fantasia' => 'required_without:razao_social|nullable|string|max:255',
            'razao_social' => 'required_without:nome_fantasia|nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'telefone' => 'nullable|string|max:20',
            'cep' => 'nullable|string|max:10',
            'logradouro' => 'nullable|string|max:255',
            'numero' => 'nullable|string|max:20',
            'bairro' => 'nullable|string|max:255',
            'cidade' => 'nullable|string|max:255',
            'uf' => 'nullable|string|max:2',
            'complemento' => 'nullable|string|max:255',
            'representante_legal_nome' => 'nullable|string|max:255',
            'documento_representante_legal' => 'nullable|string|max:20',
            'email_representante' => 'nullable|email|max:255',
            'telefone_representante' => 'nullable|string|max:20',
            'estado_civil' => 'nullable|string|max:40',
            'regime_casamento' => 'nullable|string|max:60',
            'profissao' => 'nullable|string|max:120',
            'nacionalidade' => 'nullable|string|max:60',
            'conjuge' => 'boolean',
            'conjuge_nome' => 'nullable|string|max:255',
            'conjuge_documento' => 'nullable|string|max:20',
            'conjuge_telefone' => 'nullable|string|max:20',
            'conjuge_email' => 'nullable|email|max:255',
            'conjuge_endereco_diferente' => 'boolean',
            'conjuge_cep' => 'nullable|string|max:10',
            'conjuge_logradouro' => 'nullable|string|max:255',
            'conjuge_numero' => 'nullable|string|max:20',
            'conjuge_complemento' => 'nullable|string|max:255',
            'conjuge_bairro' => 'nullable|string|max:255',
            'conjuge_cidade' => 'nullable|string|max:255',
            'conjuge_uf' => 'nullable|string|max:2',
            'conjuge_nacionalidade' => 'nullable|string|max:60',
            'conjuge_profissao' => 'nullable|string|max:120',
        ], [
            'nome_fantasia.required_without' => 'Informe o Nome Fantasia ou a Razão Social.',
            'razao_social.required_without' => 'Informe a Razão Social ou o Nome Fantasia.',
        ]);

        // Dados de rastreamento
        $validated['status_cadastro'] = 'pendente';
        $validated['ip_cadastro'] = $request->ip();
        $validated['user_agent_cadastro'] = substr($request->userAgent() ?? '', 0, 500);
        $validated['cadastro_externo_em'] = now();

        // Invalidar o token após uso
        $validated['token_cadastro'] = null;
        $validated['token_expira_em'] = null;

        $dadosAntes = $parte->toArray();
        $parte->update($validated);

        // Registrar no log (sem user autenticado)
        ActivityLog::create([
            'acao' => $dadosAntes['nome_fantasia'] || $dadosAntes['razao_social'] ? 'updated' : 'created',
            'entidade' => 'Parte',
            'entidade_id' => $parte->id,
            'user_id' => null,
            'empresa_id' => $parte->empresa_id,
            'ip_address' => $request->ip(),
            'user_agent' => substr($request->userAgent() ?? '', 0, 255),
            'dados_antes' => $dadosAntes,
            'dados_depois' => $parte->fresh()->toArray(),
            'descricao' => "Cadastro externo da parte '{$parte->nome_exibicao}' via formulário público — IP: {$request->ip()}",
        ]);

        // O aviso sai pelos DOIS canais: o e-mail para o endereco institucional
        // da empresa (como sempre foi) e a linha no sino para quem cuida de
        // partes. Ate aqui so havia o e-mail — foi exatamente este caso que o
        // cliente reclamou de "nao indica na plataforma".
        $emailAvisoEnviado = false;
        try {
            $empresa = $parte->empresa;
            $parteFresca = $parte->fresh();
            $nomeEmpresa = $empresa?->nome_fantasia ?? $empresa?->razao_social ?? null;
            $nomeParte = $parteFresca->nome_exibicao;

            $emailAvisoEnviado = AvisoService::despachar(
                tipo: 'parte_cadastrada',
                titulo: "Parte cadastrada: {$nomeParte}",
                mensagem: "{$nomeParte} preencheu o cadastro pelo link enviado pelo escritório. "
                    . 'Confira os dados e os documentos antes de aprovar.',
                empresaId: $parte->empresa_id,
                vinculo: ['parte_id' => $parte->id],
                // Quem CUIDA de partes, nao quem apenas as visualiza: o cadastro
                // chega pendente e precisa de conferencia. Quem gerou o link
                // esta nesta lista — `partes.cadastrar` e o que ele usou para
                // gera-lo.
                sino: AvisoService::equipeQuePode(
                    (int) $parte->empresa_id,
                    'partes.cadastrar',
                    'partes.editar',
                ),
                email: $empresa?->email
                    ? [['email' => $empresa->email, 'mailable' => new ParteCadastradaMail($parteFresca, $nomeEmpresa)]]
                    : [],
            ) > 0;
        } catch (\Throwable $e) {
            Log::warning('Falha ao avisar sobre parte cadastrada', [
                'parte_id' => $parte->id,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'message' => 'Cadastro enviado com sucesso! O escritório irá analisar seus dados.',
            'email_aviso_enviado' => $emailAvisoEnviado,
        ]);
    }

    /**
     * Upload de documento (público)
     */
    public function uploadDocumento(Request $request, string $token): JsonResponse
    {
        $parte = Parte::where('token_cadastro', $token)->first();

        if (!$parte) {
            return response()->json(['message' => 'Link inválido ou expirado'], 404);
        }

        if ($parte->tokenExpirado()) {
            return response()->json(['message' => 'Este link expirou.'], 410);
        }

        $request->validate([
            'arquivo' => 'required|file|max:102400', // 100MB
            'tipo_documento' => 'required|in:documento_rg_cnh,documento_cartao_cnpj,documento_contrato_social,documento_representante',
        ]);

        $tipoDocumento = $request->input('tipo_documento');
        $file = $request->file('arquivo');

        // Validar tipo
        $allowedMimes = ['application/pdf', 'image/jpeg', 'image/png', 'image/jpg'];
        if (!in_array($file->getMimeType(), $allowedMimes)) {
            return response()->json(['message' => 'Tipo de arquivo inválido. Use PDF, JPG ou PNG.'], 422);
        }

        // Remover arquivo anterior se existir
        if ($parte->$tipoDocumento) {
            Storage::disk('public')->delete($parte->$tipoDocumento);
        }

        // Salvar novo arquivo
        $path = $file->store("partes/{$parte->id}/documentos", 'public');
        $parte->update([$tipoDocumento => $path]);

        Log::info("Documento '{$tipoDocumento}' enviado via cadastro externo para parte #{$parte->id} — IP: {$request->ip()}");

        return response()->json([
            'message' => 'Documento enviado com sucesso!',
            'url' => $path,
        ]);
    }
}
