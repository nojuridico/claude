<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use ZipArchive;

/**
 * Servico para edicao de TEXTO em arquivos .docx preservando 100% do layout.
 *
 * Estrategia: trabalhar no XML word/document.xml dentro do .docx (que e um ZIP),
 * substituindo apenas o conteudo dos elementos <w:t> (texto), sem tocar em
 * <w:rPr> (formatacao do run), tabelas, imagens, headers, footers, sections, etc.
 */
class DocxRunsService
{
    private const W_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    /**
     * Extrai blocks (paragrafos e tabelas) do .docx para edicao de texto,
     * preservando a estrutura visual (tabelas com linhas e celulas).
     *
     * IDs dos paragrafos sao posicionais (p0, p1, ...) seguindo a ordem
     * de //w:p — assim continuam validos no applyEdits que faz a mesma busca.
     */
    public function extract(string $relativePath): ?array
    {
        $absPath = Storage::disk('public')->path($relativePath);
        if (!file_exists($absPath)) {
            Log::error('DocxRuns: arquivo nao encontrado', ['path' => $absPath]);
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($absPath) !== true) {
            Log::error('DocxRuns: nao foi possivel abrir o .docx (zip)', ['path' => $absPath]);
            return null;
        }

        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        if (!$xml) {
            Log::error('DocxRuns: word/document.xml nao encontrado dentro do docx');
            return null;
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        if (!$loaded) {
            Log::error('DocxRuns: word/document.xml com XML invalido');
            return null;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::W_NS);

        // Walk recursivo do <w:body> respeitando ordem de documento.
        // Conta paragrafos globalmente para gerar IDs compativeis com //w:p.
        $body = $xpath->query('/w:document/w:body')->item(0);
        if (!$body) {
            return [];
        }

        $pCounter = 0;
        $tableCounter = 0;
        return $this->walkBlocks($xpath, $body, $pCounter, $tableCounter);
    }

    /**
     * Caminha pelos filhos de um container (body ou cell) e devolve uma lista
     * de blocks (paragraph | table). Recursivo para suportar tabelas aninhadas.
     */
    private function walkBlocks(\DOMXPath $xpath, \DOMNode $container, int &$pCounter, int &$tableCounter): array
    {
        $blocks = [];
        foreach ($container->childNodes as $child) {
            if (!$child instanceof \DOMElement) continue;
            if ($child->namespaceURI !== self::W_NS) continue;

            if ($child->localName === 'p') {
                $pId = "p{$pCounter}";
                $pCounter++;
                $blocks[] = $this->buildParagraphBlock($xpath, $child, $pId);
            } elseif ($child->localName === 'tbl') {
                $tableId = "tbl{$tableCounter}";
                $tableCounter++;

                // Larguras de coluna em twips (1 twip = 1/1440 inch)
                $gridCols = [];
                foreach ($xpath->query('w:tblGrid/w:gridCol', $child) as $gc) {
                    $w = $gc instanceof \DOMElement ? (int) $gc->getAttributeNS(self::W_NS, 'w') : 0;
                    if ($w > 0) {
                        $gridCols[] = $w;
                    }
                }

                $rows = [];
                $rIdx = 0;
                foreach ($xpath->query('w:tr', $child) as $tr) {
                    $cells = [];
                    $cIdx = 0;
                    foreach ($xpath->query('w:tc', $tr) as $tc) {
                        // Largura individual da celula (override do grid se houver)
                        $tcW = $xpath->query('w:tcPr/w:tcW', $tc)->item(0);
                        $cellWidth = null;
                        if ($tcW instanceof \DOMElement) {
                            $type = $tcW->getAttributeNS(self::W_NS, 'type');
                            $w = (int) $tcW->getAttributeNS(self::W_NS, 'w');
                            if ($type === 'dxa' && $w > 0) {
                                $cellWidth = $w; // twips
                            }
                        }
                        // gridSpan (celula que ocupa N colunas)
                        $gridSpan = 1;
                        $gs = $xpath->query('w:tcPr/w:gridSpan', $tc)->item(0);
                        if ($gs instanceof \DOMElement) {
                            $gridSpan = max(1, (int) $gs->getAttributeNS(self::W_NS, 'val'));
                        }

                        $cells[] = [
                            'id' => "{$tableId}_r{$rIdx}_c{$cIdx}",
                            'width' => $cellWidth,
                            'colspan' => $gridSpan,
                            'blocks' => $this->walkBlocks($xpath, $tc, $pCounter, $tableCounter),
                        ];
                        $cIdx++;
                    }
                    $rows[] = [
                        'id' => "{$tableId}_r{$rIdx}",
                        'cells' => $cells,
                    ];
                    $rIdx++;
                }
                $blocks[] = [
                    'type' => 'table',
                    'id' => $tableId,
                    'gridCols' => $gridCols,
                    'rows' => $rows,
                ];
            }
        }
        return $blocks;
    }

    /**
     * Constroi a estrutura de um paragraph com seus runs.
     */
    private function buildParagraphBlock(\DOMXPath $xpath, \DOMNode $p, string $pId): array
    {
        $align = $this->getAlign($xpath, $p);
        $style = $this->getStyle($xpath, $p);
        $runs = [];

        $tNodes = $xpath->query('.//w:t', $p);
        foreach ($tNodes as $tIdx => $t) {
            $runEl = $this->findAncestor($t, 'r');
            $rPr = $runEl ? $xpath->query('w:rPr', $runEl)->item(0) : null;
            $runs[] = [
                'id' => "{$pId}_r{$tIdx}",
                'text' => $t->textContent ?? '',
                'bold' => $this->hasBoolFlag($xpath, $rPr, 'b'),
                'italic' => $this->hasBoolFlag($xpath, $rPr, 'i'),
                'underline' => $this->hasUnderline($xpath, $rPr),
                'color' => $this->getValAttr($xpath, $rPr, 'color'),
                'font_size' => $this->getIntValAttr($xpath, $rPr, 'sz'),
                'font_family' => $this->getFontFamily($xpath, $rPr),
            ];
        }

        return [
            'type' => 'paragraph',
            'id' => $pId,
            'align' => $align,
            'style' => $style,
            'runs' => $runs,
        ];
    }

    /**
     * Aplica edicoes de texto e/ou formatacao, mantendo todo o resto do .docx intacto.
     * Sobrescreve o arquivo original e devolve o caminho relativo.
     *
     * @param array<string, string> $runEdits Mapa de id_do_run => novo_texto
     * @param array<string, array{bold?:bool, italic?:bool, underline?:bool}> $runFormats Mapa de id_do_run => formatacao a aplicar
     */
    public function applyEdits(string $relativePath, array $runEdits, array $runFormats = []): ?string
    {
        $absSrc = Storage::disk('public')->path($relativePath);
        if (!file_exists($absSrc)) {
            Log::error('DocxRuns(save): arquivo nao encontrado', ['path' => $absSrc]);
            return null;
        }

        // Trabalhar numa copia temporaria para nao corromper o original ate validar
        $tmpPath = tempnam(sys_get_temp_dir(), 'docx_') . '.docx';
        if (!copy($absSrc, $tmpPath)) {
            @unlink($tmpPath);
            return null;
        }

        $zip = new ZipArchive();
        if ($zip->open($tmpPath) !== true) {
            @unlink($tmpPath);
            return null;
        }

        $xml = $zip->getFromName('word/document.xml');
        if (!$xml) {
            $zip->close();
            @unlink($tmpPath);
            return null;
        }

        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $loaded = $dom->loadXML($xml);
        libxml_clear_errors();
        if (!$loaded) {
            $zip->close();
            @unlink($tmpPath);
            return null;
        }

        $xpath = new \DOMXPath($dom);
        $xpath->registerNamespace('w', self::W_NS);

        $pNodes = $xpath->query('//w:p');
        $changed = 0;
        foreach ($pNodes as $pIdx => $p) {
            $pId = "p{$pIdx}";
            $tNodes = $xpath->query('.//w:t', $p);
            foreach ($tNodes as $tIdx => $t) {
                $runId = "{$pId}_r{$tIdx}";

                // 1) Edicao de texto
                if (array_key_exists($runId, $runEdits)) {
                    $newText = (string) $runEdits[$runId];

                    // Remover filhos antigos
                    while ($t->firstChild) {
                        $t->removeChild($t->firstChild);
                    }

                    $t->appendChild($dom->createTextNode($newText));

                    // Preservar espacos no inicio/fim ou texto vazio
                    if ($newText === '' || preg_match('/^\s|\s$/', $newText)) {
                        $t->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    }
                    $changed++;
                }

                // 2) Edicao de formatacao (bold/italic/underline) do run que contem este <w:t>
                if (array_key_exists($runId, $runFormats)) {
                    $runEl = $this->findAncestor($t, 'r');
                    if ($runEl instanceof \DOMElement) {
                        $this->applyRunFormat($dom, $xpath, $runEl, $runFormats[$runId]);
                        $changed++;
                    }
                }
            }
        }

        if ($changed === 0) {
            $zip->close();
            @unlink($tmpPath);
            return $relativePath;
        }

        $newXml = $dom->saveXML();
        $zip->deleteName('word/document.xml');
        $zip->addFromString('word/document.xml', $newXml);
        $zip->close();

        // Substituir o arquivo original
        if (!@copy($tmpPath, $absSrc)) {
            @unlink($tmpPath);
            return null;
        }
        @unlink($tmpPath);

        return $relativePath;
    }

    /**
     * Aplica formatacao (b/i/u) ao <w:rPr> de um <w:r>. Cria <w:rPr> se nao existir.
     * Cada flag pode ser true (adiciona/define), false (remove) ou ausente (nao mexe).
     *
     * @param array{bold?:bool, italic?:bool, underline?:bool} $format
     */
    private function applyRunFormat(\DOMDocument $dom, \DOMXPath $xpath, \DOMElement $runEl, array $format): void
    {
        // Localizar ou criar <w:rPr>
        $rPr = $xpath->query('w:rPr', $runEl)->item(0);
        if (!$rPr instanceof \DOMElement) {
            $rPr = $dom->createElementNS(self::W_NS, 'w:rPr');
            // <w:rPr> deve ser o primeiro filho do <w:r>
            if ($runEl->firstChild) {
                $runEl->insertBefore($rPr, $runEl->firstChild);
            } else {
                $runEl->appendChild($rPr);
            }
        }

        // Helper para garantir/remover uma tag boolean dentro de rPr
        $setFlag = function (string $tag, bool $on) use ($dom, $xpath, $rPr) {
            $existing = $xpath->query("w:{$tag}", $rPr)->item(0);
            if ($on) {
                if (!$existing) {
                    $rPr->appendChild($dom->createElementNS(self::W_NS, "w:{$tag}"));
                } elseif ($existing instanceof \DOMElement && $existing->hasAttributeNS(self::W_NS, 'val')) {
                    // Forca true (caso esteja com val="false")
                    $existing->setAttributeNS(self::W_NS, 'w:val', 'true');
                }
            } else {
                if ($existing) {
                    $rPr->removeChild($existing);
                }
            }
        };

        if (array_key_exists('bold', $format)) {
            $setFlag('b', (bool) $format['bold']);
            // Tambem setar <w:bCs/> (bold complex script) para consistencia
            $setFlag('bCs', (bool) $format['bold']);
        }
        if (array_key_exists('italic', $format)) {
            $setFlag('i', (bool) $format['italic']);
            $setFlag('iCs', (bool) $format['italic']);
        }
        if (array_key_exists('underline', $format)) {
            // Underline e diferente: usa <w:u w:val="single"/> ou remove
            $existingU = $xpath->query('w:u', $rPr)->item(0);
            if ($format['underline']) {
                if (!$existingU) {
                    $u = $dom->createElementNS(self::W_NS, 'w:u');
                    $u->setAttributeNS(self::W_NS, 'w:val', 'single');
                    $rPr->appendChild($u);
                } elseif ($existingU instanceof \DOMElement) {
                    $existingU->setAttributeNS(self::W_NS, 'w:val', 'single');
                }
            } elseif ($existingU) {
                $rPr->removeChild($existingU);
            }
        }
    }

    private function getAlign(\DOMXPath $xpath, \DOMNode $p): ?string
    {
        $jc = $xpath->query('w:pPr/w:jc', $p)->item(0);
        if (!$jc instanceof \DOMElement) {
            return null;
        }
        $val = $jc->getAttributeNS(self::W_NS, 'val');
        return match ($val) {
            'center' => 'center',
            'right' => 'right',
            'both', 'distribute', 'justify' => 'justify',
            default => 'left',
        };
    }

    private function getStyle(\DOMXPath $xpath, \DOMNode $p): ?string
    {
        $pStyle = $xpath->query('w:pPr/w:pStyle', $p)->item(0);
        if (!$pStyle instanceof \DOMElement) {
            return 'normal';
        }
        $val = strtolower($pStyle->getAttributeNS(self::W_NS, 'val'));
        if ($val === '') {
            return 'normal';
        }
        if (str_contains($val, 'heading1') || str_contains($val, 'titulo1') || $val === 'titulo') return 'h1';
        if (str_contains($val, 'heading2') || str_contains($val, 'titulo2')) return 'h2';
        if (str_contains($val, 'heading3') || str_contains($val, 'titulo3')) return 'h3';
        return 'normal';
    }

    private function findAncestor(\DOMNode $node, string $localName): ?\DOMNode
    {
        $cur = $node->parentNode;
        while ($cur && $cur->nodeType === XML_ELEMENT_NODE) {
            if ($cur->localName === $localName && $cur->namespaceURI === self::W_NS) {
                return $cur;
            }
            $cur = $cur->parentNode;
        }
        return null;
    }

    private function hasBoolFlag(\DOMXPath $xpath, ?\DOMNode $rPr, string $tag): bool
    {
        if (!$rPr) {
            return false;
        }
        $node = $xpath->query("w:{$tag}", $rPr)->item(0);
        if (!$node instanceof \DOMElement) {
            return false;
        }
        if (!$node->hasAttributeNS(self::W_NS, 'val')) {
            return true;
        }
        $val = strtolower($node->getAttributeNS(self::W_NS, 'val'));
        return !in_array($val, ['0', 'false', 'off'], true);
    }

    private function hasUnderline(\DOMXPath $xpath, ?\DOMNode $rPr): bool
    {
        if (!$rPr) {
            return false;
        }
        $u = $xpath->query('w:u', $rPr)->item(0);
        if (!$u instanceof \DOMElement) {
            return false;
        }
        $val = strtolower($u->getAttributeNS(self::W_NS, 'val'));
        return $val !== 'none' && $val !== '';
    }

    private function getValAttr(\DOMXPath $xpath, ?\DOMNode $rPr, string $tag): ?string
    {
        if (!$rPr) {
            return null;
        }
        $node = $xpath->query("w:{$tag}", $rPr)->item(0);
        if (!$node instanceof \DOMElement) {
            return null;
        }
        $val = $node->getAttributeNS(self::W_NS, 'val');
        return $val !== '' ? $val : null;
    }

    private function getIntValAttr(\DOMXPath $xpath, ?\DOMNode $rPr, string $tag): ?int
    {
        $v = $this->getValAttr($xpath, $rPr, $tag);
        return ($v !== null && is_numeric($v)) ? (int) $v : null;
    }

    private function getFontFamily(\DOMXPath $xpath, ?\DOMNode $rPr): ?string
    {
        if (!$rPr) {
            return null;
        }
        $node = $xpath->query('w:rFonts', $rPr)->item(0);
        if (!$node instanceof \DOMElement) {
            return null;
        }
        return $node->getAttributeNS(self::W_NS, 'ascii')
            ?: $node->getAttributeNS(self::W_NS, 'hAnsi')
            ?: null;
    }
}
