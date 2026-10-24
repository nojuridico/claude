<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class PdfConverterService
{
    /**
     * Converte DOCX→PDF via OnlyOffice Conversion API.
     * Retorna o path relativo do PDF no storage, ou null se falhar.
     */
    public function convertWordToPdfViaOnlyOffice(string $inputPath): ?string
    {
        // S22: lia ONLYOFFICE_SERVER_URL/ONLYOFFICE_BACKEND_URL via env() direto,
        // fora do config('services.onlyoffice.*') — exposto ao mesmo gotcha do
        // env() (chave presente e vazia no .env não cai no default) que motivou
        // o fix em config/services.php. Lendo via config() daqui em diante herda
        // aquele fix automaticamente.
        $serverUrl = rtrim((string) config('services.onlyoffice.server_url', ''), '/');
        if (!$serverUrl) return null;

        $appUrl     = rtrim((string) config('app.url', ''), '/');
        $backendUrl = rtrim((string) (config('services.onlyoffice.backend_url') ?: $appUrl), '/');
        $fileUrl    = $backendUrl . '/storage/' . ltrim($inputPath, '/');
        $key        = 'conv_' . md5($inputPath) . '_' . time();

        $payload = [
            'async'      => false,
            'filetype'   => strtolower(pathinfo($inputPath, PATHINFO_EXTENSION)),
            'key'        => $key,
            'outputtype' => 'pdf',
            'url'        => $fileUrl,
        ];

        try {
            $response = Http::timeout(120)
                ->acceptJson()
                ->asJson()
                ->post($serverUrl . '/ConvertService.ashx', $payload);

            if (!$response->successful()) {
                Log::warning('OnlyOffice conversion HTTP error', [
                    'status' => $response->status(),
                    'body'   => $response->body(),
                ]);
                return null;
            }

            $data = $response->json();
            if (!($data['endConvert'] ?? false) || empty($data['fileUrl'])) {
                Log::warning('OnlyOffice conversion not ready', ['data' => $data]);
                return null;
            }

            // Baixa o PDF convertido
            $pdfResponse = Http::timeout(60)->get($data['fileUrl']);
            if (!$pdfResponse->successful()) return null;

            $dir      = dirname($inputPath);
            $basename = pathinfo($inputPath, PATHINFO_FILENAME);
            $pdfPath  = ($dir !== '.' ? $dir . '/' : '') . $basename . '.pdf';

            Storage::disk('public')->put($pdfPath, $pdfResponse->body());
            Log::info('OnlyOffice PDF conversion success', ['input' => $inputPath, 'output' => $pdfPath]);

            return $pdfPath;

        } catch (\Throwable $e) {
            Log::warning('OnlyOffice PDF conversion exception', ['error' => $e->getMessage()]);
            return null;
        }
    }

    /**
     * Converte um arquivo DOCX para PDF.
     * Tenta OnlyOffice primeiro, depois LibreOffice como fallback.
     *
     * @param string $inputPath Caminho do arquivo Word (relativo ao storage)
     * @param string|null $outputPath Caminho de saída (se null, gera automaticamente)
     * @return string|null Caminho do PDF gerado ou null se falhar
     */
    public function convertWordToPdf(string $inputPath, ?string $outputPath = null): ?string
    {
        // Tenta OnlyOffice primeiro (mesma qualidade do editor)
        $result = $this->convertWordToPdfViaOnlyOffice($inputPath);
        if ($result) return $result;
        $userProfile = null;
        try {
            // Caminho absoluto do arquivo de entrada
            $absoluteInputPath = Storage::disk('public')->path($inputPath);

            if (!file_exists($absoluteInputPath)) {
                Log::error('PdfConverter: Arquivo não encontrado', ['path' => $absoluteInputPath]);
                return null;
            }

            // Diretório de saída
            $outputDir = dirname($absoluteInputPath);

            // Nome do arquivo PDF
            $baseName = pathinfo($absoluteInputPath, PATHINFO_FILENAME);
            $pdfFileName = $baseName . '.pdf';
            $absoluteOutputPath = $outputDir . DIRECTORY_SEPARATOR . $pdfFileName;

            // Tentar converter usando LibreOffice
            $libreOfficePath = $this->getLibreOfficePath();

            if (!$libreOfficePath) {
                Log::error('PdfConverter: LibreOffice não encontrado no servidor');
                return null;
            }

            // Perfil de usuario isolado por chamada (evita lock quando duas requisicoes
            // rodam ao mesmo tempo e evita problemas com HOME do www-data).
            $userProfile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_profile_' . uniqid('', true);
            @mkdir($userProfile, 0775, true);
            $userProfileUri = 'file://' . str_replace('\\', '/', $userProfile);

            // HOME gravavel (fallback caso o usuario do PHP nao tenha HOME configurado)
            $envHome = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lo_home_' . uniqid('', true);
            @mkdir($envHome, 0775, true);

            $envPrefix = PHP_OS_FAMILY === 'Windows'
                ? sprintf('set "HOME=%s" && ', $envHome)
                : sprintf('HOME=%s ', escapeshellarg($envHome));

            $command = $envPrefix . sprintf(
                '%s --headless --norestore --nologo --nofirststartwizard ' .
                '"-env:UserInstallation=%s" --convert-to pdf --outdir %s %s 2>&1',
                escapeshellarg($libreOfficePath),
                $userProfileUri,
                escapeshellarg($outputDir),
                escapeshellarg($absoluteInputPath)
            );

            exec($command, $output, $returnCode);

            if ($returnCode !== 0) {
                Log::error('PdfConverter: Erro na conversão LibreOffice', [
                    'command' => $command,
                    'output' => implode("\n", $output),
                    'return_code' => $returnCode,
                ]);
                return null;
            }

            // Verificar se o PDF foi criado
            if (!file_exists($absoluteOutputPath)) {
                Log::error('PdfConverter: PDF não foi criado', [
                    'expected_path' => $absoluteOutputPath,
                    'output' => implode("\n", $output),
                ]);
                return null;
            }

            // Retornar caminho relativo ao storage
            $relativePath = str_replace(
                Storage::disk('public')->path(''),
                '',
                $absoluteOutputPath
            );

            return ltrim($relativePath, '/\\');

        } catch (\Exception $e) {
            Log::error('PdfConverter: Exceção', [
                'message' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return null;
        } finally {
            // Limpar perfil temporario do LibreOffice
            if ($userProfile && is_dir($userProfile)) {
                $this->removeDirectory($userProfile);
            }
        }
    }

    /**
     * Remove um diretorio recursivamente (best-effort).
     */
    private function removeDirectory(string $path): void
    {
        if (!is_dir($path)) return;
        $items = @scandir($path);
        if ($items === false) return;
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') continue;
            $full = $path . DIRECTORY_SEPARATOR . $item;
            if (is_dir($full)) {
                $this->removeDirectory($full);
            } else {
                @unlink($full);
            }
        }
        @rmdir($path);
    }

    /**
     * Encontra o caminho do LibreOffice instalado
     */
    protected function getLibreOfficePath(): ?string
    {
        // Caminhos comuns do LibreOffice
        $paths = [
            // Windows
            'C:\Program Files\LibreOffice\program\soffice.exe',
            'C:\Program Files (x86)\LibreOffice\program\soffice.exe',
            // Linux
            '/usr/bin/libreoffice',
            '/usr/bin/soffice',
            '/usr/local/bin/libreoffice',
            // macOS
            '/Applications/LibreOffice.app/Contents/MacOS/soffice',
        ];

        foreach ($paths as $path) {
            if (file_exists($path)) {
                return $path;
            }
        }

        // Tentar encontrar pelo comando which/where
        if (PHP_OS_FAMILY === 'Windows') {
            $result = shell_exec('where soffice 2>nul');
        } else {
            $result = shell_exec('which libreoffice 2>/dev/null || which soffice 2>/dev/null');
        }

        if ($result) {
            $path = trim($result);
            if (file_exists($path)) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Verifica se ha suporte para conversao de Word -> PDF (depende do LibreOffice).
     */
    public function isConversionAvailable(): bool
    {
        return $this->getLibreOfficePath() !== null;
    }

    /**
     * Retorna informacoes sobre o metodo de conversao disponivel.
     */
    public function getConversionMethod(): array
    {
        $path = $this->getLibreOfficePath();
        if ($path) {
            return [
                'method' => 'libreoffice',
                'path' => $path,
                'quality' => 'high',
            ];
        }

        return [
            'method' => 'none',
            'quality' => null,
        ];
    }
}
