<?php

namespace App\Http\Controllers\Empresa;

use App\Http\Controllers\Concerns\AutorizaAcaoDaEmpresa;
use App\Http\Controllers\Controller;
use App\Models\Contrato;
use App\Models\Documento;
use App\Models\Obrigacao;
use App\Models\UserEmpresa;
use App\Services\ObrigacaoEmailService;
use App\Services\Obrigacoes\PrazoVinculadoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class ObrigacaoController extends Controller
{
    use AutorizaAcaoDaEmpresa;

    public function __construct(private PrazoVinculadoService $prazoVinculadoService)
    {
    }

    /**
     * Obter empresa_id do header ou session
     */
    /**
     * Empresa do contexto, ja validada pelo middleware `empresa.contexto`.
     *
     * Antes cada controller relia o header `X-Empresa-Id` por conta propria e
     * confiava nele. A resolucao e a checagem de vinculo agora acontecem uma
     * vez so, antes do controller rodar.
     */
    private function getEmpresaId(Request $request): ?int
    {
        return $request->attributes->get('empresa_id');
    }

    /**
     * Formato unico da obrigacao para o frontend.
     *
     * Existia copiado em seis lugares (duas listagens, dois cadastros, edicao e
     * a listagem por documento). Com `data_validade` podendo ser nula, cada
     * copia era um `->format()` em null esperando acontecer.
     *
     * `data_validade` nula e prazo indeterminado: a tela mostra "Sem prazo" em
     * vez de vencido, e nao ha dias a contar.
     */
    private function serializar(Obrigacao $obrigacao, bool $comDocumento = false): array
    {
        $dados = [
            'id' => $obrigacao->id,
            'descricao' => $obrigacao->descricao,
            'data_validade' => $obrigacao->data_validade?->format('Y-m-d'),
            'data_validade_formatada' => $obrigacao->data_validade?->format('d/m/Y'),
            'prazo_indeterminado' => $obrigacao->isPrazoIndeterminado(),
            'alerta_dias' => $obrigacao->alerta_dias ?? [],
            'destinatarios_extras' => $obrigacao->destinatarios_extras ?? [],
            'dias_restantes' => $obrigacao->dias_restantes,
            'vencida' => $obrigacao->isVencida(),
            'proxima_vencimento' => $obrigacao->isProximaVencimento(30),
            'concluido' => (bool) $obrigacao->concluido,
            'data_conclusao' => $obrigacao->data_conclusao?->toISOString(),
        ];

        if ($comDocumento) {
            $dados['documento_id'] = $obrigacao->documento_id;
            $dados['documento_titulo'] = $obrigacao->documento?->titulo;
        }

        $dados['depende_de_obrigacao_id'] = $obrigacao->depende_de_obrigacao_id;
        $dados['prazo_relativo_dias'] = $obrigacao->prazo_relativo_dias;
        $dados['depende_de'] = $obrigacao->dependeDe ? [
            'id' => $obrigacao->dependeDe->id,
            'descricao' => $obrigacao->dependeDe->descricao,
            'data_validade' => $obrigacao->dependeDe->data_validade?->format('Y-m-d'),
        ] : null;

        return $dados;
    }

    /**
     * Vencimento crescente com as sem prazo no fim.
     *
     * O MySQL ordena NULL primeiro: sem isso, as obrigacoes sem prazo tomariam
     * o topo da lista e empurrariam para baixo justamente as que tem data — o
     * mesmo defeito que ja apareceu na tela de certidoes.
     */
    private function ordenarPorVencimento($query)
    {
        return $query->orderByRaw('data_validade IS NULL')->orderBy('data_validade');
    }


    /**
     * Listar todas as obrigações da empresa
     */

    /**
     * Quem ja recebe o aviso de obrigacao automaticamente, por ter a
     * habilidade `obrigacoes.receber_aviso`. O formulario mostra esta lista
     * para quem cadastra saber a quem esta avisando antes de acrescentar
     * alguem.
     */
    public function destinatarios(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = (int) $this->getEmpresaId($request);
        $empresa = \App\Models\Empresa::with('usuarios')->find($empresaId);

        $lista = collect($empresa?->usuarios ?? [])
            ->filter(fn ($u) => !empty($u->email)
                && \App\Services\PermissaoService::pode($u, $empresaId, 'obrigacoes.receber_aviso'))
            ->map(fn ($u) => ['nome' => $u->name ?: $u->email, 'email' => $u->email])
            ->unique('email')
            ->values();

        return response()->json($lista);
    }

    public function indexEmpresa(Request $request): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $obrigacoes = $this->ordenarPorVencimento(
            Obrigacao::where('empresa_id', $empresaId)
                ->with(['documento:id,titulo', 'dependeDe:id,descricao,data_validade'])
        )
            ->get()
            ->map(fn ($obrigacao) => $this->serializar($obrigacao, comDocumento: true));

        return response()->json($obrigacoes);
    }

    /**
     * Listar obrigações de um contrato
     */
    public function indexContrato(Request $request, int $contratoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $contrato = Contrato::where('id', $contratoId)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        $obrigacoes = $this->ordenarPorVencimento(
            Obrigacao::where('contrato_id', $contrato->id)->with('dependeDe:id,descricao,data_validade')
        )
            ->get()
            ->map(fn ($obrigacao) => $this->serializar($obrigacao));

        return response()->json($obrigacoes);
    }

    /**
     * Criar obrigação para contrato
     */
    public function storeContrato(Request $request, int $contratoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $contrato = Contrato::where('id', $contratoId)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        $request->validate([
            'descricao' => 'required|string|max:500',
            'data_validade' => 'nullable|date',
            'alerta_dias' => 'nullable|array',
            'destinatarios_extras' => 'nullable|array',
            'destinatarios_extras.*' => 'email',
            'alerta_dias.*' => 'integer|min:1|max:365',
            'depende_de_obrigacao_id' => 'nullable|integer|exists:obrigacoes,id',
            'prazo_relativo_dias' => 'nullable|integer|min:1|max:3650',
        ]);

        $referencia = (new Obrigacao())->forceFill(['empresa_id' => $empresaId, 'contrato_id' => $contrato->id]);
        [$dependeDeId, $prazoDias, $dataValidade] = $this->resolverVinculoNaCriacao($request, $referencia);

        $obrigacao = Obrigacao::create([
            'empresa_id' => $empresaId,
            'contrato_id' => $contrato->id,
            'descricao' => $request->descricao,
            'data_validade' => $dataValidade,
            'alerta_dias' => $request->alerta_dias ?? [],
            'destinatarios_extras' => $request->destinatarios_extras ?: null,
            'depende_de_obrigacao_id' => $dependeDeId,
            'prazo_relativo_dias' => $prazoDias,
        ]);

        return response()->json([
            'message' => 'Obrigação criada com sucesso',
            'obrigacao' => $this->serializar($obrigacao),
        ], 201);
    }

    /**
     * Listar obrigações de um documento
     */
    public function indexDocumento(Request $request, int $documentoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.visualizar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        // Busca por documento_id direto OU por contrato_id do documento (fallback)
        $obrigacoes = Obrigacao::where(function ($query) use ($documento) {
            $query->where('documento_id', $documento->id);

            // Fallback: se o documento tem contrato_id, buscar também obrigações do contrato
            if ($documento->contrato_id) {
                $query->orWhere('contrato_id', $documento->contrato_id);
            }
        });

        $obrigacoes = $this->ordenarPorVencimento($obrigacoes)
            ->with('dependeDe:id,descricao,data_validade')
            ->get()
            ->map(fn ($obrigacao) => $this->serializar($obrigacao));

        return response()->json($obrigacoes);
    }

    /**
     * Criar obrigação para documento
     */
    public function storeDocumento(Request $request, int $documentoId): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $documento = Documento::where('id', $documentoId)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        $request->validate([
            'descricao' => 'required|string|max:500',
            'data_validade' => 'nullable|date',
            'alerta_dias' => 'nullable|array',
            'destinatarios_extras' => 'nullable|array',
            'destinatarios_extras.*' => 'email',
            'alerta_dias.*' => 'integer|min:1|max:365',
            'depende_de_obrigacao_id' => 'nullable|integer|exists:obrigacoes,id',
            'prazo_relativo_dias' => 'nullable|integer|min:1|max:3650',
        ]);

        $referencia = (new Obrigacao())->forceFill(['empresa_id' => $empresaId, 'documento_id' => $documento->id]);
        [$dependeDeId, $prazoDias, $dataValidade] = $this->resolverVinculoNaCriacao($request, $referencia);

        $obrigacao = Obrigacao::create([
            'empresa_id' => $empresaId,
            'documento_id' => $documento->id,
            'descricao' => $request->descricao,
            'data_validade' => $dataValidade,
            'alerta_dias' => $request->alerta_dias ?? [],
            'destinatarios_extras' => $request->destinatarios_extras ?: null,
            'depende_de_obrigacao_id' => $dependeDeId,
            'prazo_relativo_dias' => $prazoDias,
        ]);

        ObrigacaoEmailService::enviarCadastroDocumento($obrigacao);

        return response()->json([
            'message' => 'Obrigação criada com sucesso',
            'obrigacao' => $this->serializar($obrigacao),
        ], 201);
    }

    /**
     * Atualizar obrigação
     */
    public function update(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $obrigacao = Obrigacao::where('id', $id)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        $request->validate([
            'descricao' => 'sometimes|required|string|max:500',
            'data_validade' => 'sometimes|nullable|date',
            'alerta_dias' => 'nullable|array',
            'destinatarios_extras' => 'nullable|array',
            'destinatarios_extras.*' => 'email',
            'alerta_dias.*' => 'integer|min:1|max:365',
            'depende_de_obrigacao_id' => 'sometimes|nullable|integer|exists:obrigacoes,id',
            'prazo_relativo_dias' => 'sometimes|nullable|integer|min:1|max:3650',
        ]);

        $dados = $request->only(['descricao', 'alerta_dias', 'destinatarios_extras']);

        $dependeDeId = $request->has('depende_de_obrigacao_id')
            ? $request->input('depende_de_obrigacao_id')
            : $obrigacao->depende_de_obrigacao_id;
        $prazoDias = $request->has('prazo_relativo_dias')
            ? $request->input('prazo_relativo_dias')
            : $obrigacao->prazo_relativo_dias;

        if ($dependeDeId === null) {
            // Sem base, nao ha prazo relativo: ou nunca teve vinculo, ou o
            // vinculo acabou de ser desfeito.
            $prazoDias = null;
        } elseif ($prazoDias === null) {
            throw ValidationException::withMessages([
                'prazo_relativo_dias' => ['Informe quantos dias após o vencimento da obrigação base.'],
            ]);
        }

        if ($dependeDeId !== null) {
            $this->prazoVinculadoService->validarVinculo($obrigacao, (int) $dependeDeId);
        }

        $dados['depende_de_obrigacao_id'] = $dependeDeId !== null ? (int) $dependeDeId : null;
        $dados['prazo_relativo_dias'] = $prazoDias !== null ? (int) $prazoDias : null;

        if ($dependeDeId !== null) {
            // Vinculada: a data_validade enviada (se houver) e ignorada — o
            // vinculo manda. Isso vale tanto para quem acabou de vincular
            // quanto para quem so tocou noutro campo de uma obrigacao ja
            // vinculada: a data e sempre recalculada a partir da base atual.
            $obrigacao->depende_de_obrigacao_id = $dados['depende_de_obrigacao_id'];
            $obrigacao->prazo_relativo_dias = $dados['prazo_relativo_dias'];
            $dados['data_validade'] = $this->prazoVinculadoService->calcular($obrigacao);
        } elseif ($request->has('data_validade')) {
            // Data fixa enviada — inclusive o caso de desfazer um vinculo e
            // mandar, na mesma chamada, a data que deve ficar fixa a partir
            // de agora. Sem isso enviado, a data atual (calculada por ultimo,
            // se vinha vinculada) simplesmente fica congelada como fixa.
            $dados['data_validade'] = $request->input('data_validade');
        }

        $dataAnterior = $obrigacao->data_validade;

        $obrigacao->fill($dados);

        // A data mudou: o alerta antigo nao vale mais para a data nova, ou o
        // usuario que editou o prazo (a mao ou por recalculo) deixaria de
        // receber qualquer aviso sobre ele.
        if (array_key_exists('data_validade', $dados)
            && !$this->prazoVinculadoService->mesmaData($dataAnterior, $obrigacao->data_validade)) {
            $obrigacao->notificado = false;
        }

        $obrigacao->save();
        $obrigacao->refresh();

        $this->prazoVinculadoService->recalcularDependentes($obrigacao);

        return response()->json([
            'message' => 'Obrigação atualizada com sucesso',
            'obrigacao' => $this->serializar($obrigacao),
        ]);
    }

    /**
     * Concluir/reabrir obrigação
     */
    public function concluir(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.editar')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $obrigacao = Obrigacao::where('id', $id)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        $concluir = !$obrigacao->concluido;

        $obrigacao->update([
            'concluido' => $concluir,
            'data_conclusao' => $concluir ? now() : null,
        ]);

        return response()->json([
            'message' => $concluir ? 'Obrigação concluída com sucesso' : 'Obrigação reaberta com sucesso',
            'concluido' => $concluir,
            'data_conclusao' => $obrigacao->data_conclusao?->toISOString(),
        ]);
    }

    /**
     * Excluir obrigação
     */
    public function destroy(Request $request, int $id): JsonResponse
    {
        if ($erro = $this->negarSemPermissao($request, 'arquivos.excluir')) {
            return $erro;
        }

        $empresaId = $this->getEmpresaId($request);
        if (!$empresaId) {
            return response()->json(['message' => 'Empresa não identificada'], 400);
        }

        $obrigacao = Obrigacao::where('id', $id)
            ->where('empresa_id', $empresaId)
            ->firstOrFail();

        // Quem depende diretamente desta obrigacao perde o vinculo: o FK
        // `nullOnDelete` zera `depende_de_obrigacao_id` sozinho quando o
        // delete abaixo acontecer, mas nao sabe nada sobre
        // `prazo_relativo_dias` -- essa coluna nao tem vinculo de FK nenhum,
        // por isso zera a mao, ANTES do delete, para nao sobrar um
        // "30 dias depois de [nada]" travado na dependente. A ultima data
        // calculada permanece, agora como data fixa.
        Obrigacao::where('depende_de_obrigacao_id', $obrigacao->id)
            ->update(['prazo_relativo_dias' => null]);

        $obrigacao->delete();

        return response()->json(['message' => 'Obrigação excluída com sucesso']);
    }

    /**
     * Resolve o vínculo (base + prazo relativo) no CADASTRO de uma obrigação
     * nova. `$referencia` é um modelo ainda não persistido (id null) só com
     * `empresa_id` e `documento_id`/`contrato_id` preenchidos -- o suficiente
     * para `validarVinculo` conferir "mesmo documento/contrato" sem que
     * autovínculo ou ciclo façam sentido (nada pode apontar para um id que
     * ainda não existe).
     *
     * @return array{0: ?int, 1: ?int, 2: mixed} [depende_de_obrigacao_id, prazo_relativo_dias, data_validade]
     */
    private function resolverVinculoNaCriacao(Request $request, Obrigacao $referencia): array
    {
        $dependeDeId = $request->input('depende_de_obrigacao_id');
        $prazoDias = $request->input('prazo_relativo_dias');

        if ($dependeDeId === null) {
            return [null, null, $request->input('data_validade')];
        }

        if ($prazoDias === null) {
            throw ValidationException::withMessages([
                'prazo_relativo_dias' => ['Informe quantos dias após o vencimento da obrigação base.'],
            ]);
        }

        $this->prazoVinculadoService->validarVinculo($referencia, (int) $dependeDeId);

        $referencia->depende_de_obrigacao_id = (int) $dependeDeId;
        $referencia->prazo_relativo_dias = (int) $prazoDias;

        return [(int) $dependeDeId, (int) $prazoDias, $this->prazoVinculadoService->calcular($referencia)];
    }
}
