# Rodando os testes do backend

Os testes rodam em **MySQL**, não em SQLite.

## Por quê não SQLite

O histórico de migrations usa recursos exclusivos do MySQL que o SQLite não
consegue executar, então qualquer teste com `RefreshDatabase` falha durante o
`migrate:fresh`, antes de chegar no que está sendo testado:

- `ALTER TABLE ... MODIFY COLUMN ... ENUM(...)` — sintaxe que o SQLite não parseia.
  Em: `2026_01_24_183500_add_assinatura_tipo_to_modelo_campos`,
  `2026_01_25_200849_add_new_status_to_documentos`,
  `2026_01_26_180000_add_pendente_status_to_tickets`,
  `2026_01_28_094000_add_revisado_status_to_documentos`.
- Drop de coluna que ainda tem índice (`obrigacoes.contrato_id`) — o SQLite recusa.

Rodar no mesmo banco de produção também deixa os testes mais fiéis: tipos ENUM,
colação e comportamento de índice passam a ser os reais.

Isso ficou latente por muito tempo porque nenhum teste do projeto usava
`RefreshDatabase` — `tests/Feature/ExampleTest.php` tem o trait comentado.

## Subindo o banco de teste

```bash
docker run -d \
  --name nojuridico-test-mysql \
  -e MYSQL_ROOT_PASSWORD=root \
  -e MYSQL_DATABASE=nojuridico_test \
  -p 3307:3306 \
  mysql:8
```

A porta 3307 evita conflito com um MySQL local na 3306. As credenciais e a porta
estão fixadas em `backend/phpunit.xml`.

Conferir que subiu:

```bash
docker exec nojuridico-test-mysql mysqladmin ping -uroot -proot --silent
```

## Rodando

```bash
cd backend
./vendor/bin/phpunit                    # suíte inteira
./vendor/bin/phpunit tests/Feature/Seguranca   # só um diretório
```

Pré-requisitos, uma vez só:

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
```

`.env` é gitignored e serve só para o `APP_KEY` — a configuração de banco dos
testes vem do `phpunit.xml`, não do `.env`.

## Parando

```bash
docker rm -f nojuridico-test-mysql
```

O container é descartável: o `RefreshDatabase` recria o schema a cada execução.

## Quando o Docker local não sobe

Se o engine do Docker Desktop não iniciar (a UI abre, mas
`/Users/<você>/.docker/run/docker.sock` nunca aparece), dá para rodar a suíte no
VPS, em diretório e banco próprios, sem encostar em staging nem em produção:

```bash
# sandbox isolado — nada disso vive em /var/www
ssh root@76.13.175.17 'mkdir -p /root/nojuridico-testes'
ssh root@76.13.175.17 'mysql -u root -e "CREATE DATABASE IF NOT EXISTS nojuridico_ci CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;"'

rsync -az --delete --exclude vendor/ --exclude node_modules/ --exclude .env \
  --exclude 'bootstrap/cache/*' --exclude 'storage/logs/*' --exclude phpunit.ci.xml \
  backend/ root@76.13.175.17:/root/nojuridico-testes/

ssh root@76.13.175.17 'cd /root/nojuridico-testes && COMPOSER_ALLOW_SUPERUSER=1 composer install && php artisan key:generate --force'
ssh root@76.13.175.17 'cd /root/nojuridico-testes && ./vendor/bin/phpunit -c phpunit.ci.xml'
```

`phpunit.ci.xml` é o `phpunit.xml` com o banco trocado: porta 3306, base
`nojuridico_ci`, usuário `nojci`. O `root` do MySQL do servidor usa autenticação
por socket e não aceita conexão TCP, por isso o usuário dedicado:

```sql
CREATE USER IF NOT EXISTS 'nojci'@'127.0.0.1' IDENTIFIED BY '...';
GRANT ALL PRIVILEGES ON `nojuridico\_ci`.* TO 'nojci'@'127.0.0.1';
```

O `_` escapado no GRANT importa: sem a barra ele é curinga. Com o grant assim, o
usuário só enxerga `nojuridico_ci` — `SHOW DATABASES` nem lista `nojuridico` ou
`nojuridico_staging`, então um `RefreshDatabase` distraído não tem como alcançá-los.

## Uma rodada por vez na sandbox

`backend/testar.sh` faz `rsync --delete` do working tree inteiro para **um** diretório no VPS e
roda o phpunit lá. Duas rodadas ao mesmo tempo se pisam: o rsync de uma troca o código que a
outra está testando, e o resultado não vale nada.

Por isso o script tem um lock local (`/tmp/nojuridico-testar.lock`, por `mkdir` — `flock` não
existe no macOS). Quem chegar segundo imprime "aguardando a vez" e espera. Isso é normal.

O que o lock **não** resolve: duas pessoas (ou dois agentes) editando o mesmo working tree sem
comitar. A rodada de A leva o código não comitado de B. Regra prática: **commit antes de rodar
a suíte inteira**, e uma tarefa de backend por vez enquanto a sandbox for compartilhada.

Isso aconteceu de verdade em 29/08: três tarefas paralelas, três suítes concorrentes, nenhuma
confiável. Registrado aqui para não repetir.
