<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\Habilidade;

class HabilidadeSeeder extends Seeder
{
    public function run(): void
    {
        $modulos = [
            'usuarios' => 'Usuários',
            'grupos' => 'Grupos',
            'contratos' => 'Contratos',
            'arquivos' => 'Arquivos Digitais',
            'modelos' => 'Modelos',
            'partes' => 'Partes',
            'procuracoes' => 'Procurações',
            'certidoes' => 'Certidões',
            'riscos' => 'Riscos',
            'ai_config' => 'Configuração de IA',
            'societario' => 'Societário',
        ];

        $acoes = [
            'visualizar' => 'Visualizar',
            'cadastrar' => 'Cadastrar',
            'editar' => 'Editar',
            'excluir' => 'Excluir',
        ];

        foreach ($modulos as $moduloSlug => $moduloNome) {
            foreach ($acoes as $acaoSlug => $acaoNome) {
                Habilidade::firstOrCreate(
                    ['nome' => "{$moduloSlug}.{$acaoSlug}"],
                    ['descricao' => "{$acaoNome} {$moduloNome}"]
                );
            }
        }

        // Habilidade avulsa: receber notificações
        Habilidade::firstOrCreate(
            ['nome' => 'notificacoes.receber'],
            ['descricao' => 'Receber Notificações']
        );

        // Societário: além do CRUD acima, quatro ações que não cabem no molde
        // módulo × ação porque separam responsabilidades distintas dentro do
        // mesmo módulo. `gerenciar` são as REGRAS da sociedade (fatia B): quem
        // mexe nelas decide o que o motor vai cobrar ano após ano, o que é
        // mais do que editar uma obrigação.
        //
        // Esta lista é fonte do catálogo tanto quanto `config/permissoes.php`:
        // quem lê aqui para saber "o que o societário tem" precisa ver o mesmo
        // conjunto. A migration aditiva cobre o banco que já existe; o seeder
        // cobre o banco que ainda vai nascer.
        $extrasSocietario = [
            'societario.gerar_documentos' => 'Gerar Documentos do Societário',
            'societario.aprovar_minutas' => 'Aprovar Minutas do Societário',
            'societario.validar_registros' => 'Validar Registros do Societário',
            'societario.gerenciar' => 'Gerenciar Regras do Societário',
        ];

        foreach ($extrasSocietario as $nome => $descricao) {
            Habilidade::firstOrCreate(['nome' => $nome], ['descricao' => $descricao]);
        }

        // Notificação extrajudicial: três níveis em vez do CRUD padrão, porque
        // o que separa os perfis aqui não é criar/editar/excluir e sim quem
        // apenas ACOMPANHA (visualizar), quem REGISTRA o que veio do
        // destinatário (editar: retorno, cumprimento, anexos) e quem DISPARA
        // ou ENCERRA (gerenciar: enviar, reenviar, encerrar, atribuir
        // responsável) — ações que saem da empresa e fecham o caso.
        //
        // Mesmo pareamento do societário: este seeder e config/permissoes.php
        // dizem a mesma coisa, e a migration aditiva cobre o banco que já
        // existe (a de sincronização do catálogo já rodou em produção).
        $notificacoesExtrajudiciais = [
            'notificacoes_extrajudiciais.visualizar' => 'Visualizar Notificações Extrajudiciais',
            'notificacoes_extrajudiciais.editar' => 'Registrar Retorno e Cumprimento das Notificações Extrajudiciais',
            'notificacoes_extrajudiciais.gerenciar' => 'Enviar, Reenviar e Encerrar Notificações Extrajudiciais',
        ];

        foreach ($notificacoesExtrajudiciais as $nome => $descricao) {
            Habilidade::firstOrCreate(['nome' => $nome], ['descricao' => $descricao]);
        }
    }
}
