/**
 * Corrige um crash conhecido do React ("Failed to execute 'insertBefore'/
 * 'removeChild' on 'Node'") quando algo FORA do controle do React mexe
 * direto na árvore do DOM — no nosso caso, o editor OnlyOffice embutido
 * (ele manipula o próprio container por fora do React), mas o mesmo
 * problema é conhecido com extensões de tradução do navegador e outros
 * widgets de terceiros.
 *
 * O React guarda um "mapa mental" de onde cada nó está. Se um terceiro já
 * moveu/removeu o nó antes do React tentar mexer nele, o insertBefore/
 * removeChild nativo lança um erro que o React não trata — isso derruba a
 * árvore inteira (tela em branco). Esse guard detecta exatamente esse caso
 * (nó já não é mais filho do pai esperado) e degrada com segurança
 * (ignora ou usa appendChild) em vez de deixar o erro estourar. Não muda
 * nada do comportamento normal do React quando a árvore está consistente.
 */
export function instalarProtecaoContraMutacaoExternaDoDom(): void {
    if (typeof Node === 'undefined' || typeof window === 'undefined') return;
    if ((window as any).__domMutationGuardInstalado) return;
    (window as any).__domMutationGuardInstalado = true;

    const originalRemoveChild = Node.prototype.removeChild;
    Node.prototype.removeChild = function <T extends Node>(this: Node, child: T): T {
        if (child.parentNode !== this) {
            // O no ja nao e filho deste pai (alguem de fora ja mexeu) —
            // ignora em vez de lancar, o resultado desejado (o filho sumir
            // daqui) ja e verdade.
            return child;
        }
        return originalRemoveChild.call(this, child) as T;
    };

    const originalInsertBefore = Node.prototype.insertBefore;
    Node.prototype.insertBefore = function <T extends Node>(this: Node, newNode: T, referenceNode: Node | null): T {
        if (referenceNode && referenceNode.parentNode !== this) {
            // O no de referencia nao esta mais onde o React esperava —
            // anexa no final em vez de travar. Visualmente pode ficar 1px
            // fora de ordem por um instante, mas nao derruba o app.
            return this.appendChild(newNode) as T;
        }
        return originalInsertBefore.call(this, newNode, referenceNode) as T;
    };
}
