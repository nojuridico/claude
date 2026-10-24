<?php

namespace Database\Seeders;

use App\Models\User;
use App\Models\Plano;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Executar seeders de habilidades
        $this->call([
            HabilidadeSeeder::class,
            AiConfigSeeder::class,
        ]);

        // Criar usuário Admin
        User::create([
            'name' => 'Administrador',
            'email' => 'admin@sistema.com',
            'password' => Hash::make('123456'),
            'tipo' => 'admin',
            'ativo' => true,
        ]);

        // Criar usuário Empresa de teste
        User::create([
            'name' => 'Empresa Teste',
            'email' => 'empresa@teste.com',
            'password' => Hash::make('123456'),
            'tipo' => 'empresa',
            'ativo' => true,
        ]);

        // Criar planos de exemplo
        $planoBasico = Plano::create([
            'nome' => 'Plano Básico',
            'valor' => 99.90,
            'duracao' => 30,
            'ativo' => true,
        ]);

        $planoBasico->itens()->createMany([
            ['descricao' => 'Até 50 documentos/mês'],
            ['descricao' => 'Suporte por e-mail'],
            ['descricao' => '1 usuário'],
        ]);

        $planoPro = Plano::create([
            'nome' => 'Plano Profissional',
            'valor' => 199.90,
            'duracao' => 30,
            'ativo' => true,
        ]);

        $planoPro->itens()->createMany([
            ['descricao' => 'Documentos ilimitados'],
            ['descricao' => 'Suporte prioritário'],
            ['descricao' => 'Até 5 usuários'],
            ['descricao' => 'Relatórios avançados'],
        ]);

        $planoEmpresa = Plano::create([
            'nome' => 'Plano Empresarial',
            'valor' => 499.90,
            'duracao' => 30,
            'ativo' => true,
        ]);

        $planoEmpresa->itens()->createMany([
            ['descricao' => 'Tudo do Profissional'],
            ['descricao' => 'Usuários ilimitados'],
            ['descricao' => 'API de integração'],
            ['descricao' => 'Suporte 24/7'],
            ['descricao' => 'Customização de marca'],
        ]);
    }
}
