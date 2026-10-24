<?php

use App\Models\Certidao;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Storage;

/**
 * Backfill de `hash_arquivo` (ver a migration de schema anterior) para toda
 * certidão do legado que já tem anexo -- sem isso, a checagem de "arquivo já
 * cadastrado" (`analisarArquivoComIa`) só funcionaria para anexos enviados
 * DEPOIS desta fatia.
 *
 * So calcula quando o arquivo de fato existe no disco `public` (o mesmo
 * texto de sempre: anexo apontando pra um arquivo apagado/movido so fica sem
 * hash, sem quebrar a migration). Idempotente -- roda de novo sem custo
 * extra em quem já tem hash.
 */
return new class extends Migration {
    public function up(): void
    {
        Certidao::whereNotNull('anexo')
            ->whereNull('hash_arquivo')
            ->orderBy('id')
            ->chunkById(200, function ($certidoes) {
                foreach ($certidoes as $certidao) {
                    $hash = $this->hashDoAnexo($certidao->anexo);
                    if ($hash !== null) {
                        $certidao->update(['hash_arquivo' => $hash]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Intencional: nao ha como distinguir um hash calculado por esta
        // migration de um calculado no upload normal depois dela -- desfazer
        // apagaria hash valido dos dois. `hash_arquivo` continua existindo
        // tal e qual antes desta fatia (a coluna em si e removida so pelo
        // `down()` da migration de schema).
    }

    /** Mesma derivacao (e mesma protecao contra travessia de diretorio) de `CertidaoController::pathRelativoDoAnexo`. */
    private function hashDoAnexo(?string $anexoUrl): ?string
    {
        if ($anexoUrl === null || $anexoUrl === '') {
            return null;
        }

        $posicao = strpos($anexoUrl, 'storage/');
        if ($posicao === false) {
            return null;
        }

        $relativo = ltrim(substr($anexoUrl, $posicao + strlen('storage/')), '/');
        if ($relativo === '') {
            return null;
        }

        $segmentos = explode('/', $relativo);
        if (in_array('..', $segmentos, true) || in_array('.', $segmentos, true)) {
            return null;
        }

        if (!Storage::disk('public')->exists($relativo)) {
            return null;
        }

        $hash = @hash_file('sha256', Storage::disk('public')->path($relativo));

        return $hash === false ? null : $hash;
    }
};
