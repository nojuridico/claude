#!/usr/bin/env python3
"""OCR local de PDF digitalizado com PP-OCRv6 (PaddlePaddle), em CPU.

Chamado pelo TextoDocumentoService quando o PDF nao tem texto nativo
confiavel. Imprime o texto em UTF-8 no stdout, com um marcador
`[[PÁGINA n]]` antes de cada pagina -- o mesmo formato que a extracao nativa
usa, para a pergunta ao documento citar a pagina certa nos dois casos.

Por que PP-OCRv6: suporta portugues com diacriticos e, no benchmark do
artigo (arXiv 2606.13108), reconhece melhor que VLMs de centenas de bilhoes
de parametros. O servidor tem 2 vCPUs e nenhuma GPU, e roda producao e
staging; os modelos do topo dos rankings (~1B de parametros, feitos para GPU)
nao caberiam aqui.

Por que `small` a 150 dpi por padrao, medido no proprio servidor contra o
texto nativo de um contrato (gabarito objetivo), com 2 threads:
  medium 200 dpi: 36 s/pag (1 thread), 3,0 GB, 99,2% das palavras, 9/10 numeros
  medium 150 dpi: 16 s/pag, 2,4 GB, 99,6% das palavras
  small  150 dpi:  5 s/pag, 1,5 GB, 99,6% das palavras, 10/10 numeros
Os "numeros criticos" sao CPF, CNPJ, OAB, valores em reais, CEP e datas: em
contrato, errar um digito e pior que errar pontuacao. O medium trocou o zero
de um CEP pela letra O; o small acertou todos, 7x mais rapido e com metade
da memoria.

Uso:  ocr_pdf.py <arquivo.pdf> [--dpi 150] [--modelo small]
Saida: 0 com o texto no stdout; != 0 com o motivo no stderr.
"""
import argparse
import sys


def agrupar_em_linhas(caixas, textos):
    """Junta os trechos detectados em linhas de leitura.

    O detector devolve pedaços de linha soltos e sem ordem garantida. Ordena
    por altura e junta os que estão na mesma faixa vertical (tolerância de
    meia altura de linha), da esquerda para a direita -- sem isso, uma
    cláusula de duas colunas de texto saía com as palavras embaralhadas.
    """
    itens = []
    for caixa, texto in zip(caixas, textos):
        texto = (texto or "").strip()
        if not texto:
            continue
        xs = [p[0] for p in caixa]
        ys = [p[1] for p in caixa]
        itens.append({"x": min(xs), "topo": min(ys), "base": max(ys), "texto": texto})

    itens.sort(key=lambda i: (i["topo"], i["x"]))
    linhas = []
    for item in itens:
        centro = (item["topo"] + item["base"]) / 2
        altura = max(1.0, item["base"] - item["topo"])
        if linhas:
            ultima = linhas[-1]
            if abs(centro - ultima["centro"]) <= max(altura, ultima["altura"]) / 2:
                ultima["itens"].append(item)
                continue
        linhas.append({"centro": centro, "altura": altura, "itens": [item]})

    return "\n".join(
        " ".join(i["texto"] for i in sorted(linha["itens"], key=lambda i: i["x"]))
        for linha in linhas
    )


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("pdf")
    parser.add_argument("--dpi", type=int, default=150)
    parser.add_argument("--modelo", choices=["tiny", "small", "medium"], default="small")
    args = parser.parse_args()

    try:
        import numpy as np
        import pypdfium2 as pdfium
        from paddleocr import PaddleOCR
    except ImportError as e:
        print(f"dependencia ausente: {e}", file=sys.stderr)
        return 3

    try:
        pdf = pdfium.PdfDocument(args.pdf)
    except Exception as e:  # noqa: BLE001 -- qualquer falha de abertura vira motivo legivel
        print(f"nao foi possivel abrir o PDF: {e}", file=sys.stderr)
        return 4

    # Orientacao e "desentortar" pagina desligados: documento juridico
    # digitalizado vem de pe, e esses dois modelos a mais dobrariam o tempo
    # por pagina num servidor de 2 CPUs.
    ocr = PaddleOCR(
        text_detection_model_name=f"PP-OCRv6_{args.modelo}_det",
        text_recognition_model_name=f"PP-OCRv6_{args.modelo}_rec",
        engine="onnxruntime",
        use_doc_orientation_classify=False,
        use_doc_unwarping=False,
        use_textline_orientation=False,
    )

    escala = args.dpi / 72
    for indice in range(len(pdf)):
        pagina = pdf[indice]
        imagem = pagina.render(scale=escala).to_pil().convert("RGB")
        resultado = ocr.predict(np.array(imagem))
        texto = ""
        for r in resultado or []:
            caixas = r.get("rec_polys") if hasattr(r, "get") else None
            textos = r.get("rec_texts") if hasattr(r, "get") else None
            if caixas is not None and textos is not None:
                texto = agrupar_em_linhas([[tuple(p) for p in c] for c in caixas], textos)
        sys.stdout.write(f"[[PÁGINA {indice + 1}]]\n{texto}\n\n")
        sys.stdout.flush()

    return 0


if __name__ == "__main__":
    sys.exit(main())
