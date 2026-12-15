<?php
/**
 * Testes de integração da API: requisições HTTP de verdade contra a API
 * rodando (php -S no CI, ou o container Docker com Apache) e um
 * PostgreSQL de teste com o schema de produção (migrações 001-009).
 * Cada resultado gravado é conferido direto no banco, não só pela
 * resposta.
 *
 * Substitui tests/fluxo_ocorrencias_test.sh, que só rodava no ambiente
 * de quem o escreveu (porta, banco e usuários fixos) e quebrava o CI.
 * Os cenários dele continuam aqui (seção "App").
 *
 * APAGA TODOS OS DADOS do banco apontado. Por isso só roda com
 * BANCO_DE_TESTE=1 e banco local: localhost ou um nome de serviço do
 * Docker sem domínio (ex.: "db" em docker-compose.teste.yml). Endereços
 * do Supabase sempre têm domínio e são recusados.
 *
 * Variáveis (as mesmas usadas para subir a API no CI):
 *   API_URL                 http://127.0.0.1:8080
 *   DB_HOST/DB_PORT/DB_NAME/DB_USER/DB_PASSWORD
 *   JWT_SECRET_KEY          para montar um token expirado
 *   SITE_URL                endereço do site nos links dos e-mails
 *   CORS_ORIGENS            a primeira origem é usada nos testes de CORS
 *   WHATSAPP_LOG, EMAIL_LOG arquivos onde tests/mock_provedores.php registra os envios
 *   API_COBRANCA_URL        a mesma API com COBRANCA_ATIVA=1 (planos e cobrança)
 *   ASAAS_API_URL, ASAAS_API_KEY, ASAAS_WEBHOOK_TOKEN, ASAAS_CARTEIRA_SOCIO,
 *   ASAAS_LOG, ASAAS_ESTADO o Asaas falso (tests/mock_provedores.php), iguais aos da API
 *   EMAIL_API_TOKEN         token que a API manda ao provedor de e-mail (falso)
 *   APACHE=1                liga os testes que dependem do .htaccess
 *
 * Rodar: php tests/integracao_test.php
 */

// Feriados e dias letivos pelas mesmas regras da API (helpers/calendario.php,
// testada à parte em tests/helpers_test.php) e o PhpSpreadsheet, que gera as
// planilhas da importação: no CI o teste roda na raiz do repositório (depois
// do "composer install"); no Docker, ao lado do código da imagem.
$raizDoCodigo = is_file(__DIR__ . '/../helpers/calendario.php') ? __DIR__ . '/..' : '/var/www/html';
require_once $raizDoCodigo . '/helpers/calendario.php';
require_once $raizDoCodigo . '/helpers/plano.php';
if (!is_file($raizDoCodigo . '/vendor/autoload.php')) {
    fwrite(STDERR, "Falta o vendor/ (o PhpSpreadsheet gera as planilhas da importação): rode \"composer install\" antes deste teste.\n");
    exit(2);
}
require_once $raizDoCodigo . '/vendor/autoload.php';

$api = rtrim(getenv('API_URL') ?: 'http://127.0.0.1:8080', '/');
$dbHost = getenv('DB_HOST') ?: '127.0.0.1';
$apache = getenv('APACHE') === '1';
$jwtSecret = (string) getenv('JWT_SECRET_KEY');
$siteUrl = rtrim((string) getenv('SITE_URL'), '/');
$origens = array_map('trim', explode(',', (string) getenv('CORS_ORIGENS')));
$origem = $origens[0] ?? '';
$logWhatsapp = getenv('WHATSAPP_LOG') ?: sys_get_temp_dir() . '/whatsapp.log';
$logEmail = getenv('EMAIL_LOG') ?: sys_get_temp_dir() . '/email.log';
$logAsaas = getenv('ASAAS_LOG') ?: sys_get_temp_dir() . '/asaas.log';
$estadoAsaas = getenv('ASAAS_ESTADO') ?: sys_get_temp_dir() . '/asaas-estado.json';
// Segunda API, no mesmo banco, com COBRANCA_ATIVA=1 (seção "Planos").
$apiCobranca = rtrim((string) getenv('API_COBRANCA_URL'), '/');

$bancoLocal = in_array($dbHost, ['127.0.0.1', 'localhost'], true) || preg_match('/^[a-z0-9-]+$/i', $dbHost) === 1;
if (getenv('BANCO_DE_TESTE') !== '1' || !$bancoLocal) {
    fwrite(STDERR, "Recusado: este teste apaga o banco. Use BANCO_DE_TESTE=1 com um banco local (localhost ou serviço do Docker).\n");
    exit(2);
}
foreach (['JWT_SECRET_KEY' => $jwtSecret, 'SITE_URL' => $siteUrl, 'CORS_ORIGENS' => $origem, 'API_COBRANCA_URL' => $apiCobranca,
    'ASAAS_API_URL' => (string) getenv('ASAAS_API_URL'), 'ASAAS_WEBHOOK_TOKEN' => (string) getenv('ASAAS_WEBHOOK_TOKEN')] as $nome => $valor) {
    if ($valor === '') {
        fwrite(STDERR, "Defina $nome (o mesmo valor configurado na API).\n");
        exit(2);
    }
}

$pdo = new PDO(
    sprintf('pgsql:host=%s;port=%s;dbname=%s', $dbHost, getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: 'biofrequencia_ci'),
    getenv('DB_USER') ?: 'postgres',
    getenv('DB_PASSWORD') ?: 'postgres',
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
);
$pdo->exec("SET TIME ZONE 'UTC'");
$fuso = new DateTimeZone('America/Sao_Paulo');

// ------------------------------------------------------------ utilidades
$total = 0;
$falhas = [];

function secao(string $titulo): void {
    echo "\n=== $titulo ===\n";
}

function verificar(string $descricao, bool $ok, $detalhe = null): void {
    global $total, $falhas;
    $total++;
    if ($ok) {
        echo "  ✓ $descricao\n";
        return;
    }
    $falhas[] = $descricao;
    $texto = $detalhe === null ? '' : (is_string($detalhe) ? $detalhe : json_encode($detalhe, JSON_UNESCAPED_UNICODE));
    $texto = mb_substr($texto, 0, 400);
    echo "  ✗ $descricao" . ($texto !== '' ? " -> $texto" : '') . "\n";
    if (getenv('GITHUB_ACTIONS')) {
        // Anotação no resumo do workflow (visível sem abrir o log).
        echo '::error title=Integração::' . str_replace(["\r", "\n", '%'], [' ', ' ', '%25'], "$descricao $texto") . "\n";
    }
}

function req(string $metodo, string $caminho, $corpo = null, ?string $token = null, array $cabecalhos = []): array {
    global $api;
    $ch = curl_init($api . '/' . ltrim($caminho, '/'));
    if ($corpo !== null) {
        $cabecalhos[] = 'Content-Type: application/json';
    }
    if ($token !== null) {
        $cabecalhos[] = 'Authorization: Bearer ' . $token;
    }
    $recebidos = [];
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => $metodo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => $cabecalhos,
        CURLOPT_TIMEOUT        => 60,
        CURLOPT_HEADERFUNCTION => function ($c, $linha) use (&$recebidos) {
            $partes = explode(':', $linha, 2);
            if (count($partes) === 2) {
                $recebidos[strtolower(trim($partes[0]))] = trim($partes[1]);
            }
            return strlen($linha);
        },
    ]);
    if ($corpo !== null) {
        curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($corpo) ? $corpo : json_encode($corpo));
    }
    $texto = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ['status' => $status, 'h' => $recebidos, 'texto' => $texto, 'json' => json_decode($texto, true)];
}

function post(string $caminho, array $corpo = [], ?string $token = null, array $cabecalhos = []): array {
    return req('POST', $caminho, $corpo, $token, $cabecalhos);
}

/** Dispara várias requisições ao mesmo tempo (para testar corrida). */
function paralelo(array $pedidos): array {
    global $api;
    $multi = curl_multi_init();
    $handles = [];
    foreach ($pedidos as $i => [$caminho, $corpo, $token]) {
        $ch = curl_init($api . '/' . $caminho);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 60,
            CURLOPT_HTTPHEADER     => array_filter(['Content-Type: application/json', $token ? "Authorization: Bearer $token" : null]),
            CURLOPT_POSTFIELDS     => json_encode($corpo),
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$i] = $ch;
    }
    do {
        curl_multi_exec($multi, $ativos);
        curl_multi_select($multi, 1.0);
    } while ($ativos > 0);
    $respostas = [];
    foreach ($handles as $i => $ch) {
        $texto = (string) curl_multi_getcontent($ch);
        $respostas[$i] = ['status' => (int) curl_getinfo($ch, CURLINFO_HTTP_CODE), 'json' => json_decode($texto, true), 'texto' => $texto];
        curl_multi_remove_handle($multi, $ch);
        curl_close($ch);
    }
    curl_multi_close($multi);
    return $respostas;
}

function sql(string $consulta, array $parametros = []): array {
    global $pdo;
    $stmt = $pdo->prepare($consulta);
    $stmt->execute($parametros);
    return $stmt->columnCount() > 0 ? $stmt->fetchAll(PDO::FETCH_ASSOC) : [];
}

function valor(string $consulta, array $parametros = []) {
    $linhas = sql($consulta, $parametros);
    return $linhas ? array_values($linhas[0])[0] : null;
}

/** Expressão SQL da data local (fuso da escola) de uma coluna em UTC. */
function dia(string $coluna): string {
    return "(($coluna) AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')::date";
}

function jwtHs256(array $payload, string $segredo): string {
    $b64 = fn(string $s) => rtrim(strtr(base64_encode($s), '+/', '-_'), '=');
    $cabecalho = $b64(json_encode(['typ' => 'JWT', 'alg' => 'HS256']));
    $corpo = $b64(json_encode($payload));
    return "$cabecalho.$corpo." . $b64(hash_hmac('sha256', "$cabecalho.$corpo", $segredo, true));
}

/** CPF válido (com dígitos verificadores) diferente para cada $n. */
function gerarCpf(int $n): string {
    $cpf = sprintf('%09d', 123456000 + $n * 37);
    for ($posicao = 9; $posicao <= 10; $posicao++) {
        $soma = 0;
        for ($i = 0; $i < $posicao; $i++) {
            $soma += (int) $cpf[$i] * (($posicao + 1) - $i);
        }
        $cpf .= (string) (((10 * $soma) % 11) % 10);
    }
    return $cpf;
}

/** Últimos $n dias úteis (Y-m-d, fuso da escola), do mais recente para o mais antigo. */
function ultimosDiasUteis(int $n): array {
    global $fuso;
    $dias = [];
    $dia = new DateTimeImmutable('today', $fuso);
    while (count($dias) < $n) {
        if ((int) $dia->format('N') <= 5) {
            $dias[] = $dia->format('Y-m-d');
        }
        $dia = $dia->modify('-1 day');
    }
    return $dias;
}

function localParaUtcTeste(string $local): string {
    global $fuso;
    return (new DateTimeImmutable($local, $fuso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function assinado(string $uuid, string $segredo, string $tipo, ?string $timestamp = null): array {
    $timestamp = $timestamp ?? gmdate('Y-m-d\TH:i:s') . '.000Z';
    return [
        'device_uuid' => $uuid,
        'tipo'        => $tipo,
        'timestamp'   => $timestamp,
        'assinatura'  => hash_hmac('sha256', "$uuid|$tipo|$timestamp", $segredo),
    ];
}

function enviosWhatsapp(string $numero): array {
    global $logWhatsapp;
    if (!is_file($logWhatsapp)) return [];
    $linhas = array_filter(array_map(fn($l) => json_decode($l, true), file($logWhatsapp, FILE_IGNORE_NEW_LINES)));
    return array_values(array_filter($linhas, fn($l) => ($l['to'] ?? '') === $numero));
}

/** E-mails que o provedor falso recebeu para este endereço, na ordem. */
function emailsPara(string $email): array {
    global $logEmail;
    if (!is_file($logEmail)) return [];
    $linhas = array_filter(array_map(fn($l) => json_decode($l, true), file($logEmail, FILE_IGNORE_NEW_LINES)));
    return array_values(array_filter($linhas, fn($l) => in_array($email, $l['to'] ?? [], true)));
}

/** Código do último link de confirmação mandado para o endereço ('' se nenhum). */
function codigoDoLink(string $email): string {
    foreach (array_reverse(emailsPara($email)) as $mensagem) {
        if (preg_match('/confirmar-email\?codigo=([0-9a-f]{64})/', (string) ($mensagem['texto'] ?? ''), $m)) {
            return $m[1];
        }
    }
    return '';
}

/** Código do último link de senha nova mandado para o endereço ('' se nenhum). */
function codigoDaSenhaNova(string $email): string {
    foreach (array_reverse(emailsPara($email)) as $mensagem) {
        if (preg_match('/redefinir-senha\?codigo=([0-9a-f]{64})/', (string) ($mensagem['texto'] ?? ''), $m)) {
            return $m[1];
        }
    }
    return '';
}

/** Faz as chamadas de $chamada na API com a cobrança ligada (API_COBRANCA_URL). */
function naApiComCobranca(callable $chamada) {
    global $api, $apiCobranca;
    $antes = $api;
    $api = $apiCobranca;
    try {
        return $chamada();
    } finally {
        $api = $antes;
    }
}

/** Pedidos que o Asaas falso recebeu, na ordem. */
function pedidosAoAsaas(): array {
    global $logAsaas;
    if (!is_file($logAsaas)) return [];
    return array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($logAsaas, FILE_IGNORE_NEW_LINES))));
}

/** Rotas /_simular do Asaas falso: o que o Asaas faria sozinho (pagamento, vencimento, mensalidade nova). */
function simularNoAsaas(string $caminho, array $corpo = []): array {
    $ch = curl_init(rtrim((string) getenv('ASAAS_API_URL'), '/') . $caminho);
    curl_setopt_array($ch, [
        CURLOPT_CUSTOMREQUEST  => 'POST',
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_POSTFIELDS     => json_encode($corpo),
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json', 'access_token: ' . getenv('ASAAS_API_KEY')],
        CURLOPT_TIMEOUT        => 10,
    ]);
    $resposta = json_decode((string) curl_exec($ch), true);
    curl_close($ch);
    return is_array($resposta) ? $resposta : [];
}

/** E-mails para o endereço cujo assunto contém o trecho. */
function emailsComAssunto(string $email, string $trecho): array {
    return array_values(array_filter(emailsPara($email), fn($m) => str_contains((string) ($m['assunto'] ?? ''), $trecho)));
}

$hoje = (new DateTimeImmutable('today', $fuso))->format('Y-m-d');
$ontem = (new DateTimeImmutable('today', $fuso))->modify('-1 day')->format('Y-m-d');
$inicioMesLocal = (new DateTimeImmutable('first day of this month', $fuso))->format('Y-m-d');

// Dias de referência no fuso da escola, pelo calendário padrão: os últimos
// dias letivos ANTES de hoje (registros com horário de aula que já passou,
// para o teste não depender da hora em que roda), o último sábado e o
// último feriado num dia útil.
$diasLetivos = [];
for ($dia = (new DateTimeImmutable('today', $fuso))->modify('-1 day'); count($diasLetivos) < 6; $dia = $dia->modify('-1 day')) {
    if (situacaoDoDia($dia->format('Y-m-d'))['letivo']) {
        $diasLetivos[] = $dia->format('Y-m-d');
    }
}
[$d1, $d2, $d3, $d4, $d5] = $diasLetivos;
$sabado = (new DateTimeImmutable('last saturday', $fuso))->format('Y-m-d');
$feriado = null;
for ($dia = (new DateTimeImmutable('today', $fuso))->modify('-1 day'); $feriado === null; $dia = $dia->modify('-1 day')) {
    if ((int) $dia->format('N') <= 5 && !situacaoDoDia($dia->format('Y-m-d'))['letivo']) {
        $feriado = $dia->format('Y-m-d');
    }
}

// ------------------------------------------------------------ preparo
secao('Preparo (banco limpo)');
$pdo->exec("
    TRUNCATE tb_presenca, tb_identificacao_biometrica, tb_biometria_digital, tb_consentimento_biometria,
             tb_ocorrencia_pendente, tb_checkin_biometrico, tb_dispositivo_aluno, tb_codigo_vinculo,
             tb_notificacao, tb_alerta_nivel, tb_alerta_encerrado, tb_acompanhamento, tb_verificacao_facial,
             tb_biometria_facial, tb_aluno_responsavel, tb_responsavel, tb_falta, tb_atraso, tb_aluno,
             tb_sala, tb_sessao, tb_preferencia_coordenacao, tb_chamado_suporte, tb_coordenacao,
             tb_saida_antecipada, tb_aviso_limite, tb_calendario_escola, tb_configuracao_escola, tb_catalogo_escolas,
             tb_verificacao_email, tb_auditoria_registro, tb_canal_envio, tb_matricula, tb_backup_nome_aluno,
             tb_contato_comercial, tb_assinatura, tb_evento_pagamento, tb_codigo_familia, tb_pedido_codigo_familia,
             tb_sessao_familia, tb_uso_assistente_ia, tb_registro_offline, tb_log_acesso_dado, tb_conversa_assistente_ia,
             tb_aceite_documento, tb_descadastro_email, tb_evento_consentimento_biometria, tb_pedido_titular
             RESTART IDENTITY CASCADE
");
$pdo->exec("DELETE FROM tb_escola WHERE id_escola <> 1");
$pdo->exec("UPDATE tb_escola SET codigo_cie = NULL WHERE id_escola = 1");
@unlink($logWhatsapp);
@unlink($logEmail);
@unlink($logAsaas);
@unlink($estadoAsaas);
@unlink(getenv('IA_LOG') ?: sys_get_temp_dir() . '/ia.log');
$escola2 = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES ('Escola Vizinha') RETURNING id_escola");
$sala1 = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('1A', 'Matutino', 1) RETURNING id_sala");
$sala1b = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('1B', 'Vespertino', 1) RETURNING id_sala");
$sala2 = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('2A', 'Matutino', ?) RETURNING id_sala", [$escola2]);
echo "  escola 2 = $escola2; turmas 1A=$sala1, 1B=$sala1b, 2A=$sala2\n";

// ------------------------------------------------------------ saúde e CORS
secao('Saúde e CORS');
$r = req('GET', 'health.php');
verificar('health.php: 200 com banco e schema ok', $r['status'] === 200 && ($r['json']['dados']['schema'] ?? '') === 'ok', $r['texto']);

$preflight = fn(string $caminho, string $deOrigem) => req('OPTIONS', $caminho, null, null, [
    "Origin: $deOrigem", 'Access-Control-Request-Method: POST', 'Access-Control-Request-Headers: authorization, content-type',
]);
$r = $preflight('user/dashboard.php', $origem);
verificar('preflight de origem permitida: 204', $r['status'] === 204, $r['status']);
verificar('preflight devolve Allow-Origin igual à origem (regressão do .htaccess)', ($r['h']['access-control-allow-origin'] ?? null) === $origem, $r['h']);
verificar('preflight libera o cabeçalho Authorization', stripos($r['h']['access-control-allow-headers'] ?? '', 'authorization') !== false, $r['h']);
$r = $preflight('user/dashboard.php', 'https://site-git-ajuste-login-equipe-teste.vercel.app');
verificar('preflight de deploy de preview (padrão com *) é aceito', ($r['h']['access-control-allow-origin'] ?? null) === 'https://site-git-ajuste-login-equipe-teste.vercel.app', $r['h']);
$r = $preflight('user/dashboard.php', 'https://malicioso.example');
verificar('preflight de origem não permitida: sem Allow-Origin', !isset($r['h']['access-control-allow-origin']), $r['h']);
$r = post('user/selectCoord.php', ['email' => 'x@x.com', 'senha' => 'y'], null, ["Origin: $origem"]);
verificar('resposta de erro (401) também leva Allow-Origin', ($r['h']['access-control-allow-origin'] ?? null) === $origem, $r['h']);
if ($apache) {
    $r = post('caminho/que/nao/existe.php', [], null, ["Origin: $origem"]);
    verificar('URL inexistente: 404 em JSON com Allow-Origin (erro.php)', $r['status'] === 404 && ($r['json']['sucesso'] ?? null) === false
        && ($r['h']['access-control-allow-origin'] ?? null) === $origem, [$r['status'], $r['h'], $r['texto']]);
    $r = $preflight('caminho/que/nao/existe.php', $origem);
    verificar('preflight em URL inexistente: 204 com Allow-Origin', $r['status'] === 204 && ($r['h']['access-control-allow-origin'] ?? null) === $origem, [$r['status'], $r['h']]);
    $r = req('GET', 'config/config.php');
    verificar('config/config.php não é servido', in_array($r['status'], [403, 404], true) && !str_contains($r['texto'], 'DB_PASSWORD'), $r['status']);
    $r = req('GET', 'database/migracao-completa.sql');
    verificar('arquivos .sql não são servidos', in_array($r['status'], [403, 404], true), $r['status']);
}

// ------------------------------------------------------------ cadastro e login
secao('Cadastro aberto, confirmação do e-mail e aprovação');
// Sem código de acesso (migração 009): a conta nasce pendente, confirma o
// e-mail pelo link (lido aqui do provedor falso) e espera quem aprova.
$cadastrar = fn(string $email, array $extra = []) => post('user/addCoord.php',
    array_merge(['nome' => 'Coordenação Teste', 'email' => $email, 'senha' => 'Senha@123', 'cargo' => 'coordenacao'], $extra));
$confirmar = fn(string $email) => post('conta/confirmarEmail.php', ['codigo' => codigoDoLink($email)]);
$entrarComo = fn(string $email, string $senha = 'Senha@123') => post('user/selectCoord.php', ['email' => $email, 'senha' => $senha]);
$r = $cadastrar('Coord1@Escola.test');
verificar('cadastro sem código de acesso: 200, pendente e com o e-mail por confirmar', $r['status'] === 200
    && ($r['json']['dados']['situacao'] ?? '') === 'pendente' && ($r['json']['dados']['email_verificado'] ?? null) === false
    && ($r['json']['dados']['email_enviado'] ?? null) === true && ($r['json']['dados']['aprovacao'] ?? '') === 'equipe', $r['texto']);
verificar('email gravado em minúsculas', valor("SELECT email_coordenacao FROM tb_coordenacao WHERE lower(email_coordenacao) = 'coord1@escola.test'") === 'coord1@escola.test');
$emails = emailsPara('coord1@escola.test');
verificar('o link de confirmação sai pelo provedor de e-mail (falso), com o endereço do site', count($emails) === 1
    && str_contains((string) ($emails[0]['texto'] ?? ''), "$siteUrl/confirmar-email?codigo=") && codigoDoLink('coord1@escola.test') !== ''
    && ($emails[0]['auth'] ?? '') === 'Bearer ' . getenv('EMAIL_API_TOKEN') && str_contains((string) ($emails[0]['html'] ?? ''), 'Confirmar o e-mail'), $emails);
verificar('o banco guarda só o hash do código do link', valor("SELECT token_hash FROM tb_verificacao_email ORDER BY id_verificacao DESC LIMIT 1")
    === hash('sha256', codigoDoLink('coord1@escola.test')));
$r = $cadastrar('COORD1@escola.test', ['codigo_acesso' => 'qualquer']);
verificar('mesmo email (com outra caixa) aguardando a confirmação: 409', $r['status'] === 409, $r['texto']);
$r = $cadastrar('coord2@escola.test');
verificar('segunda conta: 200', $r['status'] === 200, $r['texto']);
$r = $cadastrar('fraca@escola.test', ['senha' => 'senha123']);
verificar('cadastro com senha fraca: 422 com a lista do que falta', $r['status'] === 422
    && ($r['json']['dados']['requisitos_senha'] ?? null) === ['uma letra maiúscula', 'um caractere especial (ex.: ! @ # $ %)']
    && str_contains($r['json']['mensagem'] ?? '', 'uma letra maiúscula e um caractere especial'), $r['texto']);
$r = $cadastrar('semcargo@escola.test', ['cargo' => null]);
verificar('cadastro sem cargo: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'cargo'), $r['texto']);
$r = $cadastrar('semcargo@escola.test', ['cargo' => 'diretor']);
verificar('cargo fora da lista: 422', $r['status'] === 422, $r['texto']);
verificar('nenhuma das contas recusadas ficou no banco', (int) valor("SELECT count(*) FROM tb_coordenacao WHERE email_coordenacao IN ('fraca@escola.test', 'semcargo@escola.test')") === 0);
$idCoord1 = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'coord1@escola.test'");
$escolaDaConta = (int) valor("SELECT id_escola FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]);
verificar('conta nova ganha escola própria (antes caía na escola 1 e via os alunos das outras)', $escolaDaConta !== 1
    && valor("SELECT nome_escola FROM tb_escola WHERE id_escola = ?", [$escolaDaConta]) === 'Escola de Coordenação Teste');
$idCoord2 = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'coord2@escola.test'");

$r = $entrarComo('coord1@escola.test', 'errada');
verificar('e-mail por confirmar e senha errada: 401 (não revela nada)', $r['status'] === 401, $r['texto']);
$r = $entrarComo('coord1@escola.test');
verificar('e-mail por confirmar não entra: 403 "email_nao_confirmado"', $r['status'] === 403
    && ($r['json']['dados']['situacao'] ?? '') === 'email_nao_confirmado', $r['texto']);
$r = post('conta/reenviarConfirmacao.php', ['email' => 'coord1@escola.test', 'senha' => 'errada']);
verificar('reenviar o link com a senha errada: 401', $r['status'] === 401, $r['texto']);
$r = post('conta/reenviarConfirmacao.php', ['email' => 'coord1@escola.test', 'senha' => 'Senha@123']);
verificar('reenviar logo depois do primeiro link: 429 (espera um minuto)', $r['status'] === 429, $r['texto']);
$codigoAntigo = codigoDoLink('coord1@escola.test');
sql("UPDATE tb_verificacao_email SET criado_em = criado_em - INTERVAL '2 minutes'");
$r = post('conta/reenviarConfirmacao.php', ['email' => 'coord1@escola.test', 'senha' => 'Senha@123']);
verificar('reenviar depois de um minuto: 200 e um link novo', $r['status'] === 200 && count(emailsPara('coord1@escola.test')) === 2
    && codigoDoLink('coord1@escola.test') !== $codigoAntigo, $r['texto']);
$r = post('conta/confirmarEmail.php', ['codigo' => $codigoAntigo]);
verificar('o link antigo vence quando sai um novo: 410', $r['status'] === 410, $r['texto']);
$r = post('conta/confirmarEmail.php', ['codigo' => 'abc']);
verificar('código malformado: 422', $r['status'] === 422, $r['texto']);
$r = post('conta/confirmarEmail.php', ['codigo' => str_repeat('0', 64)]);
verificar('código que não existe: 404', $r['status'] === 404, $r['texto']);
$r = $confirmar('coord1@escola.test');
verificar('o link confirma o e-mail; a conta segue pendente, à espera da equipe do sistema', $r['status'] === 200
    && ($r['json']['dados']['situacao'] ?? '') === 'pendente' && ($r['json']['dados']['aprovacao'] ?? '') === 'equipe'
    && (int) valor("SELECT count(*) FROM tb_coordenacao WHERE id_coordenacao = ? AND email_verificado_em IS NOT NULL", [$idCoord1]) === 1, $r['texto']);
$r = $confirmar('coord1@escola.test');
verificar('abrir o mesmo link de novo (recarregar a página): 200, "já estava confirmado"', $r['status'] === 200
    && str_contains($r['json']['mensagem'] ?? '', 'já estava'), $r['texto']);
$r = $entrarComo('coord1@escola.test');
verificar('confirmado, mas ainda sem aprovação: 403 dizendo que a equipe do sistema aprova', $r['status'] === 403
    && ($r['json']['dados']['situacao'] ?? '') === 'pendente' && str_contains($r['json']['mensagem'] ?? '', 'equipe do BioFrequência'), $r['texto']);
$confirmar('coord2@escola.test');

// A equipe do sistema (ADMIN_EMAILS) se cadastra como qualquer pessoa e,
// ao confirmar o e-mail, já entra: é ela quem aprova os outros.
$r = $cadastrar('admin@escola.test', ['nome_escola' => 'Equipe BioFrequência']);
verificar('conta da equipe do sistema: cadastro como qualquer outra', $r['status'] === 200 && ($r['json']['dados']['situacao'] ?? '') === 'pendente', $r['texto']);
$r = $entrarComo('admin@escola.test');
verificar('...que também não entra antes de confirmar o e-mail (saber o endereço não basta)', $r['status'] === 403
    && ($r['json']['dados']['situacao'] ?? '') === 'email_nao_confirmado', $r['texto']);
$r = $confirmar('admin@escola.test');
verificar('ao confirmar o e-mail, a equipe do sistema fica ativa', $r['status'] === 200 && ($r['json']['dados']['situacao'] ?? '') === 'ativo', $r['texto']);
$r = $entrarComo('admin@escola.test');
$tAdmin = $r['json']['dados']['token'] ?? '';
verificar('login informa que a conta é da equipe do sistema', ($r['json']['dados']['administrador'] ?? null) === true, $r['texto']);
$pedidos = emailsComAssunto('admin@escola.test', 'aguardando aprovação');
verificar('quem confirma o e-mail numa escola sem gestão avisa a equipe, com o link da tela de contas', count($pedidos) === 2
    && str_contains((string) ($pedidos[0]['texto'] ?? ''), "$siteUrl/admin?aba=contas") && str_contains((string) ($pedidos[0]['texto'] ?? ''), 'coord1@escola.test'), $pedidos);
$r = post('admin/resumo.php', [], $tAdmin);
verificar('o contador da equipe soma só os pendentes que já confirmaram o e-mail', ($r['json']['dados']['contas_pendentes'] ?? -1) === 2
    && ($r['json']['dados']['contas_sem_email'] ?? -1) === 0, $r['texto']);
foreach (['coord1' => $idCoord1, 'coord2' => $idCoord2] as $quem => $id) {
    $r = post('admin/atualizarConta.php', ['id_coordenacao' => $id, 'acao' => 'aprovar'], $tAdmin);
    verificar("a equipe aprova $quem, que vira a gestão da escola nova", $r['status'] === 200 && ($r['json']['dados']['situacao'] ?? '') === 'ativo'
        && ($r['json']['dados']['papel'] ?? '') === 'gestor', $r['texto']);
}
$aprovacao = emailsComAssunto('coord1@escola.test', 'aprovada');
verificar('quem é aprovado recebe um e-mail com o link do login', count($aprovacao) === 1
    && str_contains((string) ($aprovacao[0]['texto'] ?? ''), "$siteUrl/login"), $aprovacao);
// Daqui em diante a coordenação 1 usa a escola 1 (a que já existe em
// produção, com as turmas criadas no preparo) e a 2, a escola vizinha.
sql("UPDATE tb_coordenacao SET id_escola = 1 WHERE id_coordenacao = ?", [$idCoord1]);
sql("UPDATE tb_coordenacao SET id_escola = ? WHERE id_coordenacao = ?", [$escola2, $idCoord2]);

$r = post('user/selectCoord.php', ['email' => 'coord1@escola.test', 'senha' => 'errada']);
verificar('login com senha errada: 401', $r['status'] === 401, $r['texto']);
$r = post('user/selectCoord.php', ['email' => ' Coord1@Escola.TEST ', 'senha' => 'Senha@123']);
verificar('login sem diferenciar maiúsculas (teclado do celular): 200', $r['status'] === 200 && !empty($r['json']['dados']['token']), $r['texto']);
$t1 = $r['json']['dados']['token'] ?? '';
$t2 = post('user/selectCoord.php', ['email' => 'coord2@escola.test', 'senha' => 'Senha@123'])['json']['dados']['token'] ?? '';
verificar('login da escola 2: 200', $t2 !== '');

// ------------------------------------------------------------ autenticação
secao('Autenticação');
$r = post('user/listarSalas.php');
verificar('sem token: 401', $r['status'] === 401, $r['texto']);
$r = post('user/listarSalas.php', [], 'nao.e.token');
verificar('token inválido: 401', $r['status'] === 401, $r['texto']);
$r = post('user/listarSalas.php', [], jwtHs256(['iss' => 'biofrequencia-api', 'iat' => time() - 7300, 'exp' => time() - 100, 'sub' => $idCoord1], $jwtSecret));
verificar('token expirado: 401 "Sessão expirada"', $r['status'] === 401 && str_contains($r['json']['mensagem'] ?? '', 'expirada'), $r['texto']);
$r = post('user/listarSalas.php', [], jwtHs256(['iss' => 'biofrequencia-api', 'iat' => time(), 'exp' => time() + 600, 'sub' => $idCoord1], 'outra-chave'));
verificar('token assinado com outra chave: 401', $r['status'] === 401, $r['texto']);

// ------------------------------------------------------------ turmas e alunos
secao('Turmas, alunos e isolamento entre escolas');
$r = post('user/listarSalas.php', [], $t1);
verificar('escola 1 vê só as próprias turmas', array_column($r['json']['dados'] ?? [], 'id_sala') == [$sala1, $sala1b], $r['texto']);
$r = post('user/listarSalas.php', [], $t2);
verificar('escola 2 vê só a própria turma', array_column($r['json']['dados'] ?? [], 'id_sala') == [$sala2], $r['texto']);

$novoAluno = function (string $token, int $sala, string $nome): array {
    return post('user/addaluno.php', ['nome_aluno' => $nome, 'id_sala' => $sala, 'dta_nasc_aluno' => '2010-05-10', 'genero_aluno' => 'Feminino'], $token);
};
$r = $novoAluno($t1, $sala2, 'Aluno Intruso');
verificar('cadastrar aluno numa turma de outra escola: 422', $r['status'] === 422, $r['texto']);
$alunos = [];
foreach (['Ana', 'Bruno', 'Carla', 'Diego', 'Elisa', 'Fabio', 'Gabi'] as $nome) {
    $r = $novoAluno($t1, $sala1, "$nome Teste");
    $alunos[$nome] = (int) ($r['json']['dados']['id_aluno'] ?? 0);
}
verificar('7 alunos cadastrados na escola 1', count(array_filter($alunos)) === 7, $alunos);
['Ana' => $ana, 'Bruno' => $bruno, 'Carla' => $carla, 'Diego' => $diego, 'Elisa' => $elisa, 'Fabio' => $fabio, 'Gabi' => $gabi] = $alunos;
$zeca = (int) ($novoAluno($t2, $sala2, 'Zeca Vizinho')['json']['dados']['id_aluno'] ?? 0);
$r = post('user/filtroAluno.php', ['pagina' => 1, 'por_pagina' => 50], $t2);
verificar('escola 2 lista só o próprio aluno', array_column($r['json']['dados']['alunos'] ?? [], 'nome_aluno') === ['ZECA VIZINHO'], $r['texto']);
$r = post('user/filtroAluno.php', ['pagina' => 1, 'por_pagina' => 50], $t1);
verificar('escola 1 lista os próprios 7 alunos', ($r['json']['dados']['total_registros'] ?? 0) === 7, $r['texto']);

// ------------------------------------------------------------ entradas e saídas
secao('Entradas atrasadas e saídas antecipadas');
// A turma 1A é do período da manhã: padrão das 07:00 às 12:20, com 10
// minutos de tolerância. Os horários são de dias letivos que já passaram,
// para o teste não depender da hora em que roda.
$atraso = fn(int $aluno, ?string $quando, string $token, array $extra = []) => post('user/marcarAtraso.php', ['id_aluno' => $aluno] + ($quando === null ? [] : ['dta_atraso' => $quando]) + $extra, $token);
$saida = fn(int $aluno, ?string $quando, string $token, array $extra = []) => post('user/marcarSaida.php', ['id_aluno' => $aluno] + ($quando === null ? [] : ['dta_saida' => $quando]) + $extra, $token);

$r = $atraso($ana, "$d1 07:30", $t1, ['motivo_atraso' => 'Ônibus']);
verificar('entrada atrasada às 07:30 de um dia de aula: 200', $r['status'] === 200 && ($r['json']['dados']['id_atraso'] ?? 0) > 0, $r['texto']);
verificar('origem gravada: lançada pela coordenação', valor("SELECT origem FROM tb_atraso WHERE id_atraso = ?", [$r['json']['dados']['id_atraso'] ?? 0]) === 'manual');
$r = $atraso($ana, "$d1 08:15", $t1);
verificar('segunda entrada atrasada no mesmo dia: 409', $r['status'] === 409, $r['texto']);
$r = $atraso($bruno, "$d1 17:00", $t1);
verificar('entrada atrasada às 17h de aluno da manhã: 422 com o horário da turma (caso de produção)', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', '07:00 às 12:20'), $r['texto']);
$r = $atraso($bruno, "$sabado 08:00", $t1);
verificar('entrada atrasada num sábado: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'sábado'), $r['texto']);
$r = $atraso($bruno, "$feriado 08:00", $t1);
verificar('entrada atrasada num feriado: 422 com o nome do feriado', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'feriado'), $r['texto']);
$r = $atraso($bruno, "$d1 07:08", $t1);
verificar('chegada dentro da tolerância (07:08): 422, não é atraso', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'tolerância'), $r['texto']);
$r = $atraso($bruno, $d1, $t1);
verificar('só a data, sem o horário: 422 pedindo o horário', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'horário'), $r['texto']);
$r = $atraso($bruno, '2099-01-05 08:00', $t1);
verificar('data no futuro: 422', $r['status'] === 422, $r['texto']);
$r = $atraso($bruno, 'ontem', $t1);
verificar('data em formato inválido: 422 (antes virava 500)', $r['status'] === 422, $r['texto']);
$r = $atraso($bruno, "$d1 07:30", $t1, ['motivo_atraso' => str_repeat('x', 151)]);
verificar('motivo com mais de 150 caracteres: 422', $r['status'] === 422, $r['texto']);
$r = $atraso($ana, "$d2 07:30", $t2);
verificar('outra escola registrando no aluno: 404', $r['status'] === 404, $r['texto']);
$r = post('user/marcarFalta.php', ['id_aluno' => $ana], $t1);
verificar('faltas não são mais registradas: 410 explicando a Sala do Futuro', $r['status'] === 410
    && str_contains($r['json']['mensagem'] ?? '', 'Sala do Futuro'), $r['texto']);

$corrida = paralelo(array_fill(0, 4, ['user/marcarAtraso.php', ['id_aluno' => $bruno, 'dta_atraso' => "$d1 07:40"], $t1]));
$statusCorrida = array_column($corrida, 'status');
sort($statusCorrida);
verificar('4 registros simultâneos: 1 grava e 3 recebem 409', $statusCorrida === [200, 409, 409, 409], $statusCorrida);
verificar('registros simultâneos: uma entrada atrasada só no banco', (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$bruno]) === 1);

$r = $saida($ana, "$d1 10:00", $t1, ['motivo_saida' => 'Consulta', 'retirado_por' => 'Maria (mãe)']);
verificar('saída antecipada às 10h: 200', $r['status'] === 200 && ($r['json']['dados']['id_saida'] ?? 0) > 0, $r['texto']);
verificar('quem buscou o aluno fica gravado', valor("SELECT retirado_por FROM tb_saida_antecipada WHERE id_saida = ?", [$r['json']['dados']['id_saida'] ?? 0]) === 'Maria (mãe)');
$r = $saida($ana, "$d1 11:00", $t1);
verificar('segunda saída antecipada no mesmo dia: 409', $r['status'] === 409, $r['texto']);
$r = $saida($bruno, "$d1 12:30", $t1);
verificar('saída depois do fim da aula: 422 (não é antecipada)', $r['status'] === 422, $r['texto']);
$r = $saida($bruno, "$d1 07:05", $t1);
verificar('saída logo depois do início: 200 (a tolerância é só da entrada)', $r['status'] === 200, $r['texto']);
$r = $saida($bruno, "$sabado 09:00", $t1);
verificar('saída antecipada num sábado: 422', $r['status'] === 422, $r['texto']);
$r = $saida($ana, "$d2 10:00", $t1, ['retirado_por' => str_repeat('x', 151)]);
verificar('nome de quem buscou com mais de 150 caracteres: 422', $r['status'] === 422, $r['texto']);

$r = post('registro/listar.php', ['data' => $d1], $t1);
verificar('registros do dia: entradas atrasadas e saídas da escola', ($r['json']['dados']['atrasos'] ?? 0) === 2
    && ($r['json']['dados']['saidas'] ?? 0) === 2 && ($r['json']['dados']['dia']['letivo'] ?? null) === true, $r['texto']);
$r = post('registro/listar.php', ['data' => $sabado], $t1);
verificar('registros de um sábado: o dia vem marcado como sem aula', ($r['json']['dados']['dia']['letivo'] ?? null) === false, $r['texto']);
$r = post('registro/listar.php', ['data' => $d1], $t2);
verificar('outra escola não vê os registros', ($r['json']['dados']['registros'] ?? null) === [], $r['texto']);
$r = post('registro/listar.php', ['data' => $d1, 'id_sala' => $sala2], $t1);
verificar('registros de turma de outra escola: 404', $r['status'] === 404, $r['texto']);

// ------------------------------------------------------------ histórico e contagem
secao('Histórico, lista de alunos e contagem por dia');
$r = post('user/historicoAluno.php', ['id_aluno' => $ana, 'data_inicio' => $d2, 'data_fim' => $hoje], $t1);
verificar('histórico: entradas atrasadas e saídas antecipadas, sem faltas', count($r['json']['dados']['atrasos'] ?? []) === 1
    && count($r['json']['dados']['saidas'] ?? []) === 1 && !isset($r['json']['dados']['faltas']), $r['texto']);
verificar('histórico traz o indicador do aluno (janela, dias de aula, limite)', ($r['json']['dados']['indicador']['atrasos'] ?? null) === 1
    && ($r['json']['dados']['indicador']['limite'] ?? null) === 20 && ($r['json']['dados']['indicador']['janela_dias'] ?? null) === 30, $r['texto']);
verificar('histórico diz quem registrou', ($r['json']['dados']['atrasos'][0]['registrado_por'] ?? '') === 'Coordenação Teste', $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $ana, 'data_inicio' => '2026-13-01'], $t1);
verificar('período inválido: 422', $r['status'] === 422, $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $ana, 'data_inicio' => $hoje, 'data_fim' => $d1], $t1);
verificar('início depois do fim: 422', $r['status'] === 422, $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $ana], $t2);
verificar('histórico de aluno de outra escola: 404', $r['status'] === 404, $r['texto']);
// Linha duplicada inserida direto no banco (como os 2 atrasos com 26 s de
// diferença que existiam em produção) conta como um dia só; registro antigo
// num sábado não conta em nada.
sql("INSERT INTO tb_atraso (id_aluno, id_coordenacao, dta_atraso) SELECT id_aluno, id_coordenacao, dta_atraso + INTERVAL '1 minute' FROM tb_atraso WHERE id_aluno = ? ORDER BY id_atraso LIMIT 1", [$ana]);
sql("INSERT INTO tb_atraso (id_aluno, id_coordenacao, dta_atraso) VALUES (?, ?, ?)", [$ana, $idCoord1, localParaUtcTeste("$sabado 17:51")]);
$r = post('user/filtroAluno.php', ['busca' => 'Ana Teste', 'pagina' => 1, 'por_pagina' => 10], $t1);
$linhaAna = $r['json']['dados']['alunos'][0] ?? [];
verificar('lista de alunos: entradas atrasadas contam dias de aula distintos (1), não linhas nem sábados', ($linhaAna['atrasos'] ?? null) === 1
    && ($linhaAna['saidas'] ?? null) === 1, $r['texto']);
verificar('lista de alunos: taxa sobre os dias de aula e situação', is_numeric($linhaAna['taxa_atrasos'] ?? null)
    && ($linhaAna['dias_letivos'] ?? 0) > 0 && in_array($linhaAna['status'] ?? '', ['Regular', 'Perto do limite', 'Acima do limite', 'Crítico'], true), $r['texto']);
$r = post('user/filtroAluno.php', ['status' => 'Crítico', 'pagina' => 1, 'por_pagina' => 50], $t1);
verificar('filtro por situação', ($r['json']['sucesso'] ?? false) === true && count(array_filter($r['json']['dados']['alunos'] ?? [], fn($a) => $a['status'] !== 'Crítico')) === 0, $r['texto']);

// ------------------------------------------------------------ responsáveis
secao('Responsáveis');
$cpfA = gerarCpf(1);
$cpfB = gerarCpf(2);
$cpfC = gerarCpf(3);
$addResp = fn(string $token, int $aluno, string $cpf, string $telefone, string $genero = 'Outro', array $extra = []) => post('responsavel/addResponsavel.php', $extra + [
    'id_aluno' => $aluno, 'nome_responsavel' => 'Maria Responsável', 'cpf_responsavel' => $cpf,
    'telefone_responsavel' => $telefone, 'email_responsavel' => null, 'genero_responsavel' => $genero,
], $token);
$r = $addResp($t1, $carla, $cpfA, '(11) 99999-0001', 'Outro', ['parentesco' => 'Mãe']);
$respA = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('cadastrar responsável com gênero "Outro": 200 (antes: 500 pela restrição do banco)', $r['status'] === 200 && $respA > 0, $r['texto']);
verificar('gênero gravado como "Indefinido" e canal padrão WhatsApp', valor("SELECT genero_responsavel || '|' || canal_preferido FROM tb_responsavel WHERE id_responsavel = ?", [$respA]) === 'Indefinido|whatsapp');
verificar('parentesco gravado no vínculo', valor("SELECT parentesco FROM tb_aluno_responsavel WHERE id_aluno = ? AND id_responsavel = ?", [$carla, $respA]) === 'Mãe');
$r = $addResp($t1, $carla, '123.456.789-00', '(11) 99999-0009');
verificar('CPF com dígito verificador errado: 422', $r['status'] === 422, $r['texto']);
$r = $addResp($t1, $carla, gerarCpf(9), '(11) 99999-0009', 'Feminino', ['canal_preferido' => 'email']);
verificar('aviso por email sem email cadastrado: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'email'), $r['texto']);
$r = $addResp($t1, $carla, gerarCpf(9), '(11) 99999-0009', 'Feminino', ['canal_preferido' => 'sms']);
verificar('canal desconhecido: 422', $r['status'] === 422, $r['texto']);
$r = $addResp($t1, $diego, $cpfA, '(11) 99999-0002');
verificar('mesmo CPF para outro aluno da escola: 409 com o id para vincular', $r['status'] === 409 && ($r['json']['dados']['id_responsavel'] ?? null) === $respA, $r['texto']);
$r = post('responsavel/buscarResponsavelPorCpf.php', ['cpf_responsavel' => $cpfA], $t1);
verificar('buscar por CPF na própria escola: encontra, com os alunos que já acompanha', ($r['json']['dados']['id_responsavel'] ?? null) === $respA
    && array_column($r['json']['dados']['alunos'] ?? [], 'nome_aluno') === ['CARLA TESTE'], $r['texto']);
$r = post('responsavel/vincularResponsavel.php', ['id_aluno' => $diego, 'id_responsavel' => $respA, 'parentesco' => 'Mãe'], $t1);
verificar('vincular o mesmo responsável a outro aluno (irmãos): 200', $r['status'] === 200
    && valor("SELECT parentesco FROM tb_aluno_responsavel WHERE id_aluno = ? AND id_responsavel = ?", [$diego, $respA]) === 'Mãe', $r['texto']);
$r = $addResp($t1, $carla, $cpfB, '(11) 99999-0001');
verificar('telefone já usado por outro responsável: 409 que fala em telefone', $r['status'] === 409 && str_contains($r['json']['mensagem'] ?? '', 'telefone'), $r['texto']);
$r = post('responsavel/buscarResponsavelPorCpf.php', ['cpf_responsavel' => $cpfA], $t2);
verificar('outra escola buscando o CPF: 404 (não vê nome/telefone)', $r['status'] === 404, $r['texto']);
$r = post('responsavel/listarResponsaveis.php', ['id_aluno' => $carla], $t2);
verificar('outra escola listando responsáveis do aluno: 404', $r['status'] === 404, $r['texto']);
$r = post('responsavel/vincularResponsavel.php', ['id_aluno' => $zeca, 'id_responsavel' => $respA], $t2);
verificar('outra escola vinculando responsável alheio ao próprio aluno: 404', $r['status'] === 404, $r['texto']);
$r = post('responsavel/removerVinculo.php', ['id_aluno' => $carla, 'id_responsavel' => $respA], $t2);
verificar('outra escola removendo vínculo: 404', $r['status'] === 404, $r['texto']);
// O mesmo pai com um filho em cada escola (migração 018): cada escola tem o
// próprio cadastro dele, com o mesmo CPF, telefone e e-mail, e uma nunca vê
// nem altera o da outra.
$r = $addResp($t2, $zeca, $cpfA, '(11) 99999-0001', 'Feminino', ['email_responsavel' => 'Maria@Exemplo.test', 'parentesco' => 'Mãe']);
$respA2 = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('mesmo CPF, telefone e e-mail em outra escola: 200, com um cadastro próprio da escola', $r['status'] === 200
    && $respA2 > 0 && $respA2 !== $respA
    && valor("SELECT id_escola || '|' || telefone_responsavel || '|' || email_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respA2])
        === "{$escola2}|11999990001|maria@exemplo.test", $r['texto']);
verificar('...a resposta não fala da outra escola', !str_contains(mb_strtolower($r['texto']), 'outra escola'), $r['texto']);
$r = post('responsavel/buscarResponsavelPorCpf.php', ['cpf_responsavel' => $cpfA], $t2);
verificar('buscar o CPF na outra escola: só o cadastro dela, com os alunos dela', $r['status'] === 200
    && ($r['json']['dados']['id_responsavel'] ?? null) === $respA2
    && array_column($r['json']['dados']['alunos'] ?? [], 'nome_aluno') === ['ZECA VIZINHO'], $r['texto']);
$r = post('responsavel/buscarResponsavelPorCpf.php', ['cpf_responsavel' => $cpfA], $t1);
verificar('buscar o CPF na primeira escola: continua o cadastro dela', ($r['json']['dados']['id_responsavel'] ?? null) === $respA
    && array_key_exists('email_responsavel', $r['json']['dados'] ?? []) && $r['json']['dados']['email_responsavel'] === null, $r['texto']);
$r = $addResp($t2, $zeca, $cpfA, '(11) 99999-0001');
verificar('mesmo CPF de novo na mesma escola: 409 com o id do cadastro dela', $r['status'] === 409
    && ($r['json']['dados']['id_responsavel'] ?? null) === $respA2, $r['texto']);
$r = $addResp($t2, $zeca, gerarCpf(8), '(11) 99999-0001');
verificar('telefone repetido dentro da mesma escola: 409 que fala em telefone', $r['status'] === 409 && str_contains($r['json']['mensagem'] ?? '', 'telefone'), $r['texto']);
$r = $addResp($t2, $zeca, gerarCpf(8), '(11) 99999-0008', 'Feminino', ['email_responsavel' => 'MARIA@exemplo.test']);
verificar('e-mail repetido dentro da mesma escola (maiúsculas ou não): 409 que fala em email', $r['status'] === 409
    && str_contains($r['json']['mensagem'] ?? '', 'email'), $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA2, 'nome_responsavel' => 'Maria da Escola Vizinha', 'telefone_responsavel' => '(11) 99999-0003'], $t2);
verificar('a outra escola edita o próprio cadastro: o da primeira escola fica como está', $r['status'] === 200
    && valor("SELECT nome_responsavel || '|' || telefone_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respA2]) === 'Maria da Escola Vizinha|11999990003'
    && valor("SELECT nome_responsavel || '|' || telefone_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respA]) === 'Maria Responsável|11999990001', $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA2, 'nome_responsavel' => 'Invasora'], $t1);
verificar('a primeira escola editando o cadastro da outra: 404', $r['status'] === 404
    && valor("SELECT nome_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respA2]) === 'Maria da Escola Vizinha', $r['texto']);
$r = post('responsavel/vincularResponsavel.php', ['id_aluno' => $carla, 'id_responsavel' => $respA2], $t1);
verificar('a primeira escola vinculando o cadastro da outra ao próprio aluno: 404', $r['status'] === 404, $r['texto']);
$r = post('responsavel/listarResponsaveis.php', ['id_aluno' => $zeca], $t2);
verificar('a outra escola lista só o próprio cadastro no aluno dela', array_column($r['json']['dados'] ?? [], 'id_responsavel') === [$respA2], $r['texto']);
$r = post('responsavel/removerVinculo.php', ['id_aluno' => $zeca, 'id_responsavel' => $respA2], $t2);
verificar('a outra escola desfaz o vínculo do próprio cadastro: 200', $r['status'] === 200, $r['texto']);
$r = post('responsavel/listarResponsaveis.php', ['id_aluno' => $carla], $t1);
verificar('listar responsáveis do aluno: 1, com canal e parentesco', count($r['json']['dados'] ?? []) === 1
    && ($r['json']['dados'][0]['canal_preferido'] ?? '') === 'whatsapp' && ($r['json']['dados'][0]['parentesco'] ?? '') === 'Mãe', $r['texto']);
$respC = (int) ($addResp($t1, $fabio, $cpfC, '(11) 99999-0005', 'Outro', ['email_responsavel' => 'resp.c@exemplo.test'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('responsavel/removerVinculo.php', ['id_aluno' => $fabio, 'id_responsavel' => $respC], $t1);
verificar('remover vínculo: 200', $r['status'] === 200, $r['texto']);
verificar('o cadastro que ficou sem aluno perde o telefone e o e-mail; o nome e o CPF ficam',
    valor("SELECT COALESCE(telefone_responsavel, '-') || '|' || COALESCE(email_responsavel, '-') || '|' || cpf_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respC])
    === "-|-|{$cpfC}");
// Antes o contato do cadastro escondido ainda contava na unicidade: "telefone
// já cadastrado" sem ninguém na tela com ele.
$r = $addResp($t1, $fabio, gerarCpf(93), '(11) 99999-0005', 'Masculino', ['email_responsavel' => 'resp.c@exemplo.test']);
$respOutro = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('outra pessoa com o telefone e o e-mail do cadastro sem aluno, na mesma escola: 200', $r['status'] === 200 && $respOutro > 0 && $respOutro !== $respC, $r['texto']);
post('responsavel/removerVinculo.php', ['id_aluno' => $fabio, 'id_responsavel' => $respOutro], $t1);
$r = $addResp($t2, $zeca, $cpfC, '(11) 99999-0006', 'Feminino');
$respC2 = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('CPF sem vínculo de outra escola não é reaproveitado: a escola ganha o próprio cadastro', $r['status'] === 200
    && $respC2 > 0 && $respC2 !== $respC
    && valor("SELECT COALESCE(telefone_responsavel, '-') || '|' || genero_responsavel || '|' || id_escola FROM tb_responsavel WHERE id_responsavel = ?", [$respC]) === '-|Indefinido|1', $r['texto']);
$r = $addResp($t1, $fabio, $cpfC, '(11) 99999-0007', 'Masculino');
verificar('CPF sem vínculo nenhum na mesma escola é reaproveitado no novo cadastro', $r['status'] === 200
    && ($r['json']['dados']['id_responsavel'] ?? null) === $respC
    && valor("SELECT telefone_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respC]) === '11999990007', $r['texto']);
post('responsavel/removerVinculo.php', ['id_aluno' => $fabio, 'id_responsavel' => $respC], $t1);

$r = post('responsavel/listarDaEscola.php', [], $t1);
$porResponsavel = array_column($r['json']['dados']['responsaveis'] ?? [], null, 'id_responsavel');
verificar('responsáveis da escola numa chamada só, com os alunos de cada um', count($porResponsavel[$respA]['alunos'] ?? []) === 2
    && !isset($porResponsavel[$respC]), $r['texto']);
verificar('alunos sem responsável aparecem à parte', in_array($ana, array_column($r['json']['dados']['sem_responsavel'] ?? [], 'id_aluno'), true)
    && !in_array($carla, array_column($r['json']['dados']['sem_responsavel'] ?? [], 'id_aluno'), true), $r['texto']);
$r = post('responsavel/listarDaEscola.php', ['busca' => 'carla'], $t1);
verificar('busca pelo nome do aluno acha o responsável', array_column($r['json']['dados']['responsaveis'] ?? [], 'id_responsavel') === [$respA], $r['texto']);
$r = post('responsavel/listarDaEscola.php', [], $t2);
verificar('outra escola só vê os próprios responsáveis', array_column($r['json']['dados']['responsaveis'] ?? [], 'id_responsavel') === [$respC2], $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA, 'telefone_responsavel' => '(11) 99999-0001', 'email_responsavel' => 'Maria@Exemplo.test',
    'canal_preferido' => 'ambos', 'id_aluno' => $diego, 'parentesco' => 'Avó'], $t1);
verificar('editar responsável: email em minúsculas, canal e parentesco de um vínculo', $r['status'] === 200
    && valor("SELECT email_responsavel || '|' || canal_preferido FROM tb_responsavel WHERE id_responsavel = ?", [$respA]) === 'maria@exemplo.test|ambos'
    && valor("SELECT parentesco FROM tb_aluno_responsavel WHERE id_aluno = ? AND id_responsavel = ?", [$diego, $respA]) === 'Avó'
    && valor("SELECT parentesco FROM tb_aluno_responsavel WHERE id_aluno = ? AND id_responsavel = ?", [$carla, $respA]) === 'Mãe', $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA, 'nome_responsavel' => 'Invasora'], $t2);
verificar('outra escola editando responsável: 404', $r['status'] === 404, $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA, 'telefone_responsavel' => '123'], $t1);
verificar('editar com telefone inválido: 422', $r['status'] === 422, $r['texto']);
post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respA, 'canal_preferido' => 'whatsapp'], $t1);


secao('Responsáveis: CPF mascarado, revelado pela gestão, contato e gênero');
$mascaraA = '***.***.' . substr($cpfA, 6, 3) . '-**';
$r = post('responsavel/listarDaEscola.php', [], $t1);
$porResponsavel = array_column($r['json']['dados']['responsaveis'] ?? [], null, 'id_responsavel');
verificar('lista da escola: CPF mascarado', ($porResponsavel[$respA]['cpf_responsavel'] ?? '') === $mascaraA
    && !str_contains($r['texto'], $cpfA), $r['texto']);
$r = post('responsavel/listarResponsaveis.php', ['id_aluno' => $carla], $t1);
verificar('responsáveis do aluno: CPF mascarado', ($r['json']['dados'][0]['cpf_responsavel'] ?? '') === $mascaraA && !str_contains($r['texto'], $cpfA), $r['texto']);
$r = post('responsavel/listarDaEscola.php', ['busca' => substr($cpfA, 3, 6)], $t1);
verificar('busca com pedaço do CPF não acha (não serve para descobrir o número)', !in_array($respA, array_column($r['json']['dados']['responsaveis'] ?? [], 'id_responsavel'), true), $r['texto']);
$r = post('responsavel/listarDaEscola.php', ['busca' => $cpfA], $t1);
verificar('busca com o CPF inteiro acha', in_array($respA, array_column($r['json']['dados']['responsaveis'] ?? [], 'id_responsavel'), true), $r['texto']);
$logsAntes = (int) valor("SELECT COUNT(*) FROM tb_log_acesso_dado");
$r = post('responsavel/revelarCpf.php', ['id_responsavel' => $respA], $t1);
verificar('gestão revela o CPF inteiro', $r['status'] === 200 && ($r['json']['dados']['cpf_responsavel'] ?? '') === $cpfA, $r['texto']);
verificar('...e a consulta fica registrada (quem, escola, dado, cadastro)', (int) valor("SELECT COUNT(*) FROM tb_log_acesso_dado") === $logsAntes + 1
    && valor("SELECT id_escola || '|' || id_coordenacao || '|' || tipo_dado || '|' || tabela || '|' || id_registro FROM tb_log_acesso_dado ORDER BY id_log DESC LIMIT 1")
        === "1|{$idCoord1}|cpf|tb_responsavel|{$respA}");
$recusado = false;
try { $pdo->exec("DELETE FROM tb_log_acesso_dado"); } catch (PDOException $e) { $recusado = true; }
verificar('registro de acesso só aceita inclusões', $recusado);
$r = post('responsavel/revelarCpf.php', ['id_responsavel' => $respA2], $t1);
verificar('revelar CPF de responsável de outra escola: 404', $r['status'] === 404 && !str_contains($r['texto'], $cpfA), $r['texto']);
sql("UPDATE tb_coordenacao SET papel = 'coordenador' WHERE id_coordenacao = ?", [$idCoord1]);
$r = post('responsavel/revelarCpf.php', ['id_responsavel' => $respA], $t1);
verificar('coordenação (sem ser gestão) não revela o CPF: 403, sem registro', $r['status'] === 403
    && (int) valor("SELECT COUNT(*) FROM tb_log_acesso_dado") === $logsAntes + 1, $r['texto']);
sql("UPDATE tb_coordenacao SET papel = 'gestor' WHERE id_coordenacao = ?", [$idCoord1]);
$r = $addResp($t1, $carla, '529.982.247-24', '(11) 99999-0011');
verificar('CPF com 11 números e dígito errado: mensagem que manda conferir', $r['status'] === 422
    && ($r['json']['mensagem'] ?? '') === 'CPF inválido: confira os números.', $r['texto']);
$r = $addResp($t1, $carla, '1111', '(11) 99999-0011');
verificar('CPF curto: mensagem dos 11 números', $r['status'] === 422 && ($r['json']['mensagem'] ?? '') === 'Informe os 11 números do CPF.', $r['texto']);
$r = $addResp($t1, $carla, gerarCpf(31), '(11) 3333-0031', 'Feminino');
verificar('WhatsApp com telefone fixo: 422 que pede celular', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'celular'), $r['texto']);
$r = $addResp($t1, $carla, gerarCpf(31), '(11) 3333-0031', 'Feminino', ['canal_preferido' => 'email', 'email_responsavel' => 'fixo@exemplo.test']);
$respFixo = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('e-mail com telefone fixo: 200', $r['status'] === 200 && $respFixo > 0, $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respFixo, 'canal_preferido' => 'whatsapp'], $t1);
verificar('trocar para WhatsApp mantendo o fixo: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'celular'), $r['texto']);
post('responsavel/removerVinculo.php', ['id_aluno' => $carla, 'id_responsavel' => $respFixo], $t1);
$r = post('responsavel/addResponsavel.php', ['id_aluno' => $carla, 'nome_responsavel' => 'Sem Gênero', 'cpf_responsavel' => gerarCpf(32),
    'telefone_responsavel' => '(11) 99999-0032'], $t1);
$respSemGenero = (int) ($r['json']['dados']['id_responsavel'] ?? 0);
verificar('gênero opcional: cadastra com gênero NULL', $r['status'] === 200
    && valor("SELECT COALESCE(genero_responsavel, 'nulo') FROM tb_responsavel WHERE id_responsavel = ?", [$respSemGenero]) === 'nulo', $r['texto']);
$r = post('responsavel/atualizarResponsavel.php', ['id_responsavel' => $respSemGenero, 'genero_responsavel' => 'X'], $t1);
verificar('gênero estranho na edição: 422', $r['status'] === 422, $r['texto']);
post('responsavel/removerVinculo.php', ['id_aluno' => $carla, 'id_responsavel' => $respSemGenero], $t1);

// ------------------------------------------------------------ migração 018
secao('Migração 018: responsável de duas escolas vira um cadastro por escola');
// Como estava antes da 018: um cadastro só, sem escola, vinculado a alunos
// das duas escolas e com mensagem a um aluno da segunda; e um cadastro que
// nenhuma escola alcança. A migração roda de novo aqui, e tudo é desfeito.
$pdo->beginTransaction();
try {
    sql("ALTER TABLE tb_responsavel ALTER COLUMN id_escola DROP NOT NULL");
    $legado = (int) valor("INSERT INTO tb_responsavel (id_aluno, nome_responsavel, cpf_responsavel, telefone_responsavel, genero_responsavel)
        VALUES (?, 'Pai Legado', ?, '11955550000', 'Masculino') RETURNING id_responsavel", [$carla, gerarCpf(77)]);
    $perdido = (int) valor("INSERT INTO tb_responsavel (id_aluno, nome_responsavel, cpf_responsavel, telefone_responsavel, genero_responsavel)
        VALUES (?, 'Sem Escola', ?, '11955550001', 'Masculino') RETURNING id_responsavel", [$carla, gerarCpf(78)]);
    sql("UPDATE tb_responsavel SET id_escola = NULL WHERE id_responsavel IN (?, ?)", [$legado, $perdido]);
    sql("UPDATE tb_responsavel SET id_aluno = NULL WHERE id_responsavel = ?", [$perdido]);
    sql("INSERT INTO tb_aluno_responsavel (id_aluno, id_responsavel, parentesco) VALUES (?, ?, 'Pai'), (?, ?, 'Pai')", [$carla, $legado, $zeca, $legado]);
    $mensagemZeca = (int) valor("INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso)
        VALUES (?, ?, 'teste', 'Erro', 'whatsapp', 'registro_saida') RETURNING id_notificacao", [$zeca, $legado]);
    // O cadastro sem vínculo que outra escola reaproveitou (o addResponsavel de
    // antes): hoje só vinculado ao Zeca, com mensagens antigas da Carla.
    $reaproveitado = (int) valor("INSERT INTO tb_responsavel (id_aluno, nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel, genero_responsavel)
        VALUES (?, 'Mãe Reaproveitada', ?, '11955550002', 'mae@exemplo.test', 'Feminino') RETURNING id_responsavel", [$zeca, gerarCpf(79)]);
    sql("UPDATE tb_responsavel SET id_escola = NULL WHERE id_responsavel = ?", [$reaproveitado]);
    sql("INSERT INTO tb_aluno_responsavel (id_aluno, id_responsavel, parentesco) VALUES (?, ?, 'Mãe')", [$zeca, $reaproveitado]);
    $mensagemCarla = (int) valor("INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso)
        VALUES (?, ?, 'antiga', 'Enviado', 'whatsapp', 'registro_saida') RETURNING id_notificacao", [$carla, $reaproveitado]);
    $pdo->exec((string) file_get_contents($raizDoCodigo . '/database/migrations/018_responsavel_por_escola.sql'));
    $copia = (int) valor("SELECT r.id_responsavel FROM tb_aluno_responsavel ar JOIN tb_responsavel r ON r.id_responsavel = ar.id_responsavel
        WHERE ar.id_aluno = ? AND r.nome_responsavel = 'Pai Legado'", [$zeca]);
    verificar('migração 018: o cadastro original fica com a escola do aluno dele, e a outra escola ganha uma cópia',
        (int) valor("SELECT id_escola FROM tb_responsavel WHERE id_responsavel = ?", [$legado]) === 1
        && $copia > 0 && $copia !== $legado
        && valor("SELECT id_escola || '|' || nome_responsavel || '|' || cpf_responsavel || '|' || telefone_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$copia])
            === "{$escola2}|Pai Legado|" . gerarCpf(77) . '|11955550000');
    verificar('migração 018: os vínculos e as mensagens da outra escola passam para a cópia',
        (int) valor("SELECT COUNT(*) FROM tb_aluno_responsavel WHERE id_responsavel = ?", [$legado]) === 1
        && (int) valor("SELECT id_responsavel FROM tb_notificacao WHERE id_notificacao = ?", [$mensagemZeca]) === $copia);
    $copiaCarla = (int) valor("SELECT id_responsavel FROM tb_notificacao WHERE id_notificacao = ?", [$mensagemCarla]);
    verificar('migração 018: mensagens antigas de outra escola passam para uma cópia dela, sem telefone nem e-mail (sem vínculo)',
        (int) valor("SELECT id_escola FROM tb_responsavel WHERE id_responsavel = ?", [$reaproveitado]) === $escola2
        && $copiaCarla > 0 && $copiaCarla !== $reaproveitado
        && valor("SELECT id_escola || '|' || id_aluno || '|' || nome_responsavel || '|' || COALESCE(telefone_responsavel, '-') || '|' || COALESCE(email_responsavel, '-')
            FROM tb_responsavel WHERE id_responsavel = ?", [$copiaCarla]) === "1|{$carla}|Mãe Reaproveitada|-|-"
        && valor("SELECT telefone_responsavel || '|' || email_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$reaproveitado]) === '11955550002|mae@exemplo.test');
    verificar('migração 018: o cadastro sem escola nenhuma sai, e a coluna fica obrigatória',
        (int) valor("SELECT COUNT(*) FROM tb_responsavel WHERE id_responsavel = ?", [$perdido]) === 0
        && valor("SELECT is_nullable FROM information_schema.columns WHERE table_name = 'tb_responsavel' AND column_name = 'id_escola'") === 'NO');
    verificar('migração 018: sem as restrições únicas do banco inteiro, com as de cada escola',
        (int) valor("SELECT COUNT(*) FROM pg_indexes WHERE tablename = 'tb_responsavel' AND indexname IN (
            'tb_responsavel_cpf_responsavel_key', 'tb_responsavel_telefone_responsavel_key', 'tb_responsavel_email_responsavel_key', 'uq_cpf_responsavel')") === 0
        && (int) valor("SELECT COUNT(*) FROM pg_indexes WHERE tablename = 'tb_responsavel' AND indexname LIKE 'uq_responsavel_escola_%'") === 3);
} catch (Throwable $erro) {
    verificar('migração 018 rodando de novo sobre o cadastro antigo', false, $erro->getMessage());
} finally {
    $pdo->rollBack();
}

// ------------------------------------------------------------ avisos a cada registro
secao('Avisos aos responsáveis a cada registro');
$r = post('escola/salvarConfiguracao.php', ['aviso_cada_registro' => true], $t1);
verificar('a gestão liga o aviso a cada registro', $r['status'] === 200 && ($r['json']['dados']['aviso_cada_registro'] ?? null) === true, $r['texto']);
// Carla tem a responsável A (WhatsApp) e a E (só e-mail): os dois avisos
// saem pelos provedores falsos.
$respE = (int) ($addResp($t1, $carla, gerarCpf(5), '(11) 97777-0055', 'Feminino', ['email_responsavel' => 'resp.e@exemplo.test', 'canal_preferido' => 'email'])['json']['dados']['id_responsavel'] ?? 0);
$r = $saida($carla, "$d1 10:30", $t1, ['motivo_saida' => 'Dentista', 'retirado_por' => 'Tia Rosa']);
verificar('saída com os avisos ligados: a resposta diz o que saiu', $r['status'] === 200
    && ($r['json']['dados']['avisos']['registro']['enviados'] ?? null) === 2 && ($r['json']['dados']['avisos']['registro']['na_fila'] ?? null) === 0, $r['texto']);
$enviosCarla = array_values(array_filter(enviosWhatsapp('5511999990001'), fn($e) => str_contains((string) ($e['texto'] ?? ''), 'Carla Teste')));
verificar('o provedor recebeu a mensagem com data, hora e quem buscou', count($enviosCarla) === 1
    && str_contains($enviosCarla[0]['texto'], '10:30') && str_contains($enviosCarla[0]['texto'], 'Tia Rosa'), $enviosCarla);
$emailsResp = array_values(array_filter(emailsPara('resp.e@exemplo.test'), fn($m) => str_contains((string) ($m['texto'] ?? ''), 'Carla Teste')));
verificar('o provedor de e-mail recebeu o aviso, com quem buscou', count($emailsResp) === 1
    && str_contains((string) $emailsResp[0]['texto'], 'Tia Rosa'), $emailsResp);
verificar('WhatsApp e e-mail registrados como "Enviado"',
    valor("SELECT status_notificacao FROM tb_notificacao WHERE id_aluno = ? AND canal = 'whatsapp' AND tipo_aviso = 'registro_saida'", [$carla]) === 'Enviado'
    && valor("SELECT status_notificacao FROM tb_notificacao WHERE id_aluno = ? AND canal = 'email' AND tipo_aviso = 'registro_saida'", [$carla]) === 'Enviado');
// Sem provedor (escola que não configurou nenhum), a mensagem fica na fila,
// "Pendente", e a coordenação manda e marca à mão. Com os dois provedores
// falsos ligados aqui, ela entra direto no banco.
$idNotificacao = (int) valor("
    INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso)
    VALUES (?, ?, 'Aviso na fila manual', 'Pendente', 'email', 'registro_saida') RETURNING id_notificacao", [$carla, $respE]);
$r = post('notificacao/listarNotificacoes.php', ['status' => 'pendente'], $t1);
$naFila = array_values(array_filter($r['json']['dados']['notificacoes'] ?? [], fn($n) => $n['id_notificacao'] === $idNotificacao));
verificar('listar pendentes: a mensagem da fila aparece como "pendente"', count($naFila) === 1
    && ($naFila[0]['status_notificacao'] ?? '') === 'pendente' && ($naFila[0]['tipo_aviso'] ?? '') === 'registro_saida', $r['texto']);
$r = post('notificacao/listarNotificacoes.php', [], $t2);
verificar('outra escola não vê as notificações', ($r['json']['dados']['total_registros'] ?? -1) === 0, $r['texto']);
$r = post('notificacao/marcarEnviada.php', ['id_notificacao' => $idNotificacao], $t2);
verificar('outra escola marcando como enviada: 404', $r['status'] === 404, $r['texto']);
$r = post('notificacao/marcarEnviada.php', ['id_notificacao' => $idNotificacao], $t1);
verificar('marcar como enviada: 200 e "Enviado" no banco', $r['status'] === 200
    && valor("SELECT status_notificacao FROM tb_notificacao WHERE id_notificacao = ?", [$idNotificacao]) === 'Enviado', $r['texto']);
$r = post('notificacao/listarNotificacoes.php', ['status' => 'enviada'], $t1);
verificar('filtro "enviada" traz a notificação', in_array($idNotificacao, array_column($r['json']['dados']['notificacoes'] ?? [], 'id_notificacao'), true), $r['texto']);
$r = post('notificacao/marcarEnviada.php', ['id_notificacao' => $idNotificacao], $t1);
verificar('marcar de novo: 404 (já enviada)', $r['status'] === 404, $r['texto']);
$r = post('notificacao/listarNotificacoes.php', ['status' => 'lida'], $t1);
verificar('status desconhecido no filtro: 422', $r['status'] === 422, $r['texto']);
post('escola/salvarConfiguracao.php', ['aviso_cada_registro' => false], $t1);
$antes = (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ?", [$carla]);
$atraso($carla, "$d2 07:45", $t1);
verificar('com o aviso a cada registro desligado, nenhuma mensagem nova', (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ?", [$carla]) === $antes);

// ------------------------------------------------------------ alertas e aviso por limite
secao('Alertas e aviso automático por limite');
// Diego (responsável A, WhatsApp 11 99999-0001) e Gabi (responsável cujo
// número simula falha do provedor): entradas atrasadas nos últimos 5 dias
// letivos, inseridas direto no banco (como os registros que já existiam).
// Os dois foram cadastrados hoje: os dias de aula deles contam a partir
// do primeiro registro, e 5 em 5 dias passa do dobro do limite (alta).
$respG = (int) ($addResp($t1, $gabi, gerarCpf(4), '(11) 98888-0000')['json']['dados']['id_responsavel'] ?? 0);
foreach ([$diego, $gabi] as $aluno) {
    foreach ([$d1, $d2, $d3, $d4, $d5] as $dia) {
        sql("INSERT INTO tb_atraso (id_aluno, id_coordenacao, dta_atraso) VALUES (?, ?, ?)", [$aluno, $idCoord1, localParaUtcTeste("$dia 07:30")]);
    }
    sql("INSERT INTO tb_alerta_nivel (id_aluno, nivel, motivo_nivel, atualizado_em) VALUES (?, 3, 'teste', NOW() - INTERVAL '8 days')", [$aluno]);
}
// Fábio não tem alerta nenhum, mas tem um nível antigo esquecido.
sql("INSERT INTO tb_alerta_nivel (id_aluno, nivel, motivo_nivel, atualizado_em) VALUES (?, 3, 'antigo', NOW() - INTERVAL '30 days')", [$fabio]);

$respostas = paralelo(array_fill(0, 3, ['user/alertas.php', [], $t1]));
verificar('3 aberturas simultâneas da tela de alertas: todas 200', array_column($respostas, 'status') === [200, 200, 200], array_column($respostas, 'texto'));
$avisosDiego = 0;
foreach ($respostas as $resposta) {
    foreach ($resposta['json']['dados']['avisos'] ?? [] as $aviso) {
        if ($aviso['id_aluno'] === $diego) $avisosDiego++;
    }
}
verificar('o aviso do Diego aparece em UMA resposta só (trava antes do envio)', $avisosDiego === 1, $avisosDiego);
$alertaDiego = array_values(array_filter($respostas[0]['json']['dados']['alertas'] ?? [], fn($a) => $a['id_aluno'] === $diego))[0] ?? [];
verificar('alerta de entradas atrasadas com ocorrências, dias de aula e taxa', ($alertaDiego['tipo'] ?? '') === 'atrasos'
    && ($alertaDiego['prioridade'] ?? '') === 'alta' && ($alertaDiego['ocorrencias'] ?? 0) === 5 && ($alertaDiego['taxa'] ?? 0) >= 40
    && str_contains($alertaDiego['motivo'] ?? '', '5 entradas atrasadas'), $alertaDiego);
verificar('nível 4 gravado para o Diego (alto há mais de 7 dias)', (int) valor("SELECT nivel FROM tb_alerta_nivel WHERE id_aluno = ?", [$diego]) === 4);
$enviosDiego = array_values(array_filter(enviosWhatsapp('5511999990001'), fn($e) => str_contains((string) ($e['texto'] ?? ''), 'Diego Teste')));
verificar('o provedor recebeu exatamente 1 aviso para a família do Diego', count($enviosDiego) === 1, $enviosDiego);
verificar('o aviso fala em entradas atrasadas e dias de aula (não em faltas)', str_contains($enviosDiego[0]['texto'] ?? '', 'entradas atrasadas em')
    && str_contains($enviosDiego[0]['texto'] ?? '', 'dias de aula') && !str_contains($enviosDiego[0]['texto'] ?? '', 'falta'), $enviosDiego);
verificar('envio autenticado com o token do provedor', ($enviosDiego[0]['auth'] ?? '') === 'Bearer ' . getenv('WHATSAPP_TOKEN'), $enviosDiego);
verificar('aviso registrado como "Enviado", do tipo limite',
    valor("SELECT status_notificacao FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'limite_atrasos'", [$diego]) === 'Enviado');
verificar('falha do provedor fica registrada como "Erro" (Gabi)',
    valor("SELECT status_notificacao FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'limite_atrasos'", [$gabi]) === 'Erro');
verificar('nível antigo do Fábio (sem alerta) foi zerado', (int) valor("SELECT nivel FROM tb_alerta_nivel WHERE id_aluno = ?", [$fabio]) === 0);
post('user/alertas.php', [], $t1);
verificar('abrir os alertas de novo não reenvia (um aviso por intervalo)', (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'limite_atrasos'", [$diego]) === 1);
$r = post('user/alertas.php', ['id_sala' => $sala1], $t1);
$alertasDiego = array_filter($r['json']['dados']['alertas'] ?? [], fn($a) => $a['id_aluno'] === $diego);
verificar('filtro por turma (id_sala) mantém os alertas do Diego, com nível 4', count($alertasDiego) > 0 && reset($alertasDiego)['nivel'] === 4, $r['texto']);
$r = post('user/alertas.php', ['id_sala' => $sala1b], $t1);
verificar('filtro por outra turma não traz o Diego', count(array_filter($r['json']['dados']['alertas'] ?? [], fn($a) => $a['id_aluno'] === $diego)) === 0, $r['texto']);
$r = post('user/alertas.php', ['tipo' => 'saidas'], $t1);
verificar('filtro por tipo: saídas antecipadas', count(array_filter($r['json']['dados']['alertas'] ?? [], fn($a) => $a['tipo'] !== 'saidas')) === 0, $r['texto']);
$r = post('user/alertas.php', [], $t2);
verificar('outra escola não vê os alertas', ($r['json']['dados']['total'] ?? -1) === 0, $r['texto']);
$r = post('user/encerrarAlerta.php', ['id_aluno' => $diego], $t2);
verificar('outra escola encerrando alerta: 404', $r['status'] === 404, $r['texto']);
$r = post('user/encerrarAlerta.php', ['id_aluno' => $diego], $t1);
verificar('encerrar alerta: 200', $r['status'] === 200, $r['texto']);
$r = post('user/alertas.php', [], $t1);
verificar('alerta encerrado some da lista', count(array_filter($r['json']['dados']['alertas'] ?? [], fn($a) => $a['id_aluno'] === $diego)) === 0, $r['texto']);

// ------------------------------------------------------------ dashboard
secao('Dashboard');
$r = post('user/dashboard.php', [], $t2);
verificar('dashboard da escola 2 lista só a turma dela', array_column($r['json']['dados']['turmas'] ?? [], 'nome_sala') === ['2A'], $r['texto']);
verificar('escola 2 sem nenhum registro: evolução vazia (nada de meses inventados) e 0 atrasos',
    ($r['json']['dados']['evolucao_mensal'] ?? null) === [] && ($r['json']['dados']['atrasos_mes'] ?? null) === 0, $r['texto']);
$r = post('user/dashboard.php', [], $t1);
$painel = $r['json']['dados'] ?? [];
verificar('dashboard da escola 1 lista 1A e 1B', array_column($painel['turmas'] ?? [], 'nome_sala') === ['1A', '1B'], $r['texto']);
verificar('evolução: no máximo 6 meses, terminando no mês atual', count($painel['evolucao_mensal'] ?? []) >= 1 && count($painel['evolucao_mensal']) <= 6
    && end($painel['evolucao_mensal'])['mes'] === $inicioMesLocal, $r['texto']);
$pontualidadeEsperada = ($painel['aluno_dias_mes'] ?? 0) > 0
    ? round(100 - round(100 * min($painel['atrasos_mes'], $painel['aluno_dias_mes']) / $painel['aluno_dias_mes'], 1), 1) : null;
verificar('pontualidade = dias de aula sem entrada atrasada / dias de aula dos alunos (null sem dia de aula)',
    array_key_exists('pontualidade', $painel) && $painel['pontualidade'] == $pontualidadeEsperada, [$painel['pontualidade'] ?? '?', $pontualidadeEsperada]);
verificar('registro antigo num sábado não entra nas contas, mas é informado', ($painel['fora_do_calendario'] ?? 0) >= ($sabado >= (new DateTimeImmutable('first day of -5 months', $fuso))->format('Y-m-01') ? 1 : 0), $r['texto']);
verificar('alunos acima do limite e famílias avisadas no mês', ($painel['alunos_acima_limite'] ?? 0) >= 1 && ($painel['responsaveis_avisados_mes'] ?? 0) >= 2, $r['texto']);
verificar('o limite da escola vem junto (para o gráfico e o texto)', ($painel['limite_alerta'] ?? null) === 20, $r['texto']);

// ------------------------------------------------------------ catálogo e equipe
secao('Catálogo de escolas, cadastro pela escola e aprovação da gestão');
$novaConta = fn(string $email, array $escola) => post('user/addCoord.php',
    array_merge(['nome' => 'Coordenação ' . strtok($email, '@'), 'email' => $email, 'senha' => 'Senha@123', 'cargo' => 'coordenacao'], $escola));
$idDe = fn(string $email) => (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = ?", [$email]);
$r = post('user/selectCoord.php', ['email' => 'coord1@escola.test', 'senha' => 'Senha@123']);
verificar('login de conta comum: papel na escola e sem acesso de equipe', ($r['json']['dados']['papel'] ?? '') === 'gestor'
    && ($r['json']['dados']['administrador'] ?? null) === false, $r['texto']);
$r = post('admin/importarCatalogo.php', [], $t1);
verificar('conta comum na área da equipe: 404 (a área nem aparece)', $r['status'] === 404, $r['texto']);
$r = post('admin/importarCatalogo.php', [], $tAdmin);
verificar('a equipe importa o catálogo da SEDUC: 5.795 escolas', $r['status'] === 200 && ($r['json']['dados']['total'] ?? 0) === 5795, $r['texto']);
verificar('a escola 1 (cadastrada à mão) foi reconhecida pelo nome e ganhou o código CIE, sem duplicar',
    (int) valor("SELECT codigo_cie FROM tb_escola WHERE id_escola = 1") === 11808 && (int) valor("SELECT count(*) FROM tb_escola WHERE codigo_cie = 11808") === 1);
verificar('turmas e alunos da escola 1 continuam nela', (int) valor("SELECT count(*) FROM tb_sala WHERE id_escola = 1") === 2);
$r = post('admin/importarCatalogo.php', [], $tAdmin);
verificar('importar de novo atualiza, sem duplicar', ($r['json']['dados']['inseridas'] ?? -1) === 0
    && (int) valor("SELECT count(*) FROM tb_escola WHERE codigo_cie IS NOT NULL") === 5795, $r['texto']);

$r = post('escola/buscar.php', ['busca' => 'maria nilde']);
verificar('busca pública no catálogo (sem login): acha a escola 1, que já tem gestão', ($r['json']['dados']['escolas'][0]['id_escola'] ?? 0) === 1
    && ($r['json']['dados']['escolas'][0]['tem_gestao'] ?? null) === true, $r['texto']);
$r = post('escola/buscar.php', ['busca' => 'São Bernardo  mascellani']);
verificar('busca sem acento, juntando município e nome', in_array(1, array_column($r['json']['dados']['escolas'] ?? [], 'id_escola'), true), $r['texto']);
$r = post('escola/buscar.php', ['busca' => '11808']);
verificar('busca pelo código CIE', array_column($r['json']['dados']['escolas'] ?? [], 'codigo_cie') === [11808], $r['texto']);
$r = post('escola/buscar.php', ['busca' => 'ab']);
verificar('busca com menos de 3 letras: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/buscar.php', ['busca' => 'Escola Vizinha']);
verificar('escola criada à mão por outra conta não aparece na busca', ($r['json']['dados']['escolas'] ?? null) === [], $r['texto']);

$escolaHelen = post('escola/buscar.php', ['busca' => '30806'])['json']['dados']['escolas'][0] ?? [];
$idHelen = (int) ($escolaHelen['id_escola'] ?? 0);
verificar('escola do catálogo ainda sem ninguém, com o nome de exibição', $idHelen > 0 && ($escolaHelen['tem_gestao'] ?? null) === false
    && ($escolaHelen['nome_escola'] ?? '') === 'E.E. Helen Keller', $escolaHelen);
$r = $novaConta('coord3@escola.test', ['id_escola' => $idHelen]);
verificar('primeira conta da escola: pendente, e quem aprova é a equipe do sistema', $r['status'] === 200
    && ($r['json']['dados']['situacao'] ?? '') === 'pendente' && ($r['json']['dados']['aprovacao'] ?? '') === 'equipe', $r['texto']);
$idCoord3 = $idDe('coord3@escola.test');
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord3, 'acao' => 'aprovar'], $tAdmin);
verificar('nem a equipe aprova quem ainda não confirmou o e-mail: 409', $r['status'] === 409 && str_contains($r['json']['mensagem'] ?? '', 'e-mail'), $r['texto']);
$confirmar('coord3@escola.test');
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord3, 'acao' => 'aprovar'], $tAdmin);
verificar('e-mail confirmado: a equipe aprova e a primeira conta da escola vira a gestão', $r['status'] === 200
    && ($r['json']['dados']['papel'] ?? '') === 'gestor' && ($r['json']['dados']['situacao'] ?? '') === 'ativo', $r['texto']);
$r = $novaConta('coord4@escola.test', ['id_escola' => $idHelen]);
verificar('segunda conta da mesma escola: pendente, aguardando a gestão', ($r['json']['dados']['situacao'] ?? '') === 'pendente'
    && ($r['json']['dados']['papel'] ?? '') === 'coordenador' && ($r['json']['dados']['aprovacao'] ?? '') === 'gestao', $r['texto']);
$idCoord4 = $idDe('coord4@escola.test');
$t3 = $entrarComo('coord3@escola.test')['json']['dados']['token'] ?? '';
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord4, 'acao' => 'aprovar'], $t3);
verificar('a gestão também não aprova antes da confirmação do e-mail: 409', $r['status'] === 409, $r['texto']);
$r = post('escola/equipe.php', [], $t3);
verificar('quem não confirmou o e-mail aparece na equipe, mas não conta no menu', ($r['json']['dados']['pendentes'] ?? -1) === 0
    && in_array('coord4@escola.test', array_column($r['json']['dados']['equipe'] ?? [], 'email_coordenacao'), true), $r['texto']);
$r = $confirmar('coord4@escola.test');
verificar('confirmado o e-mail numa escola com gestão: quem aprova é a gestão', ($r['json']['dados']['aprovacao'] ?? '') === 'gestao', $r['texto']);
$pedido = emailsComAssunto('coord3@escola.test', 'aguardando aprovação');
verificar('...e a gestão recebe o pedido por e-mail, com o link da equipe da escola', count($pedido) === 1
    && str_contains((string) ($pedido[0]['texto'] ?? ''), "$siteUrl/escola?aba=equipe") && str_contains((string) ($pedido[0]['texto'] ?? ''), 'coord4@escola.test'), $pedido);
$r = $novaConta('coord5@escola.test', ['id_escola' => 999999]);
verificar('escola que não existe no catálogo: 404', $r['status'] === 404, $r['texto']);
$r = $novaConta('coord5@escola.test', ['id_escola' => $escola2]);
verificar('escola criada à mão não pode ser escolhida no cadastro: 404', $r['status'] === 404, $r['texto']);
$r = post('user/selectCoord.php', ['email' => 'coord4@escola.test', 'senha' => 'errada']);
verificar('conta pendente com senha errada: 401 (não revela a situação)', $r['status'] === 401, $r['texto']);
$r = post('user/selectCoord.php', ['email' => 'coord4@escola.test', 'senha' => 'Senha@123']);
verificar('conta pendente não entra: 403 explicando que a gestão aprova', $r['status'] === 403 && str_contains($r['json']['mensagem'] ?? '', 'aprovação da gestão'), $r['texto']);
$r = post('user/selectCoord.php', ['email' => 'coord3@escola.test', 'senha' => 'Senha@123', 'cliente' => 'app']);
$t3 = $r['json']['dados']['token'] ?? '';
$payload = json_decode((string) base64_decode(strtr(explode('.', $t3 . '..')[1], '-_', '+/')), true) ?? [];
verificar('login da gestora: escola do catálogo, papel e, no app, sessão de 12 horas', ($r['json']['dados']['nome_escola'] ?? '') === 'E.E. Helen Keller'
    && ($r['json']['dados']['papel'] ?? '') === 'gestor' && (($payload['exp'] ?? 0) - ($payload['iat'] ?? 0)) === 43200, $r['texto']);
$idCoord3 = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'coord3@escola.test'");
$idCoord4 = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'coord4@escola.test'");
$r = post('escola/equipe.php', [], $t3);
verificar('a gestão vê quem aguarda aprovação', ($r['json']['dados']['pendentes'] ?? 0) === 1, $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord4, 'acao' => 'aprovar'], $t1);
verificar('gestão de outra escola não aprova: 404', $r['status'] === 404, $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord4, 'acao' => 'aprovar'], $t3);
verificar('a gestão aprova a conta pendente', $r['status'] === 200 && ($r['json']['dados']['situacao'] ?? '') === 'ativo', $r['texto']);
$r = post('user/selectCoord.php', ['email' => 'coord4@escola.test', 'senha' => 'Senha@123']);
$t4 = $r['json']['dados']['token'] ?? '';
verificar('depois de aprovada, a conta entra como coordenadora', $r['status'] === 200 && ($r['json']['dados']['papel'] ?? '') === 'coordenador', $r['texto']);
$r = post('escola/salvarConfiguracao.php', ['tolerancia_minutos' => 5], $t4);
verificar('coordenador(a) não altera a configuração da escola: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/equipe.php', [], $t4);
verificar('coordenador(a) vê só a equipe ativa, sem os emails', count($r['json']['dados']['equipe'] ?? []) === 2
    && !isset($r['json']['dados']['equipe'][0]['email_coordenacao']), $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord3, 'acao' => 'tornar_coordenador'], $t3);
verificar('a única gestora não pode deixar de ser gestora: 409', $r['status'] === 409, $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord4, 'acao' => 'desativar'], $t3);
verificar('a gestão desativa uma conta', $r['status'] === 200, $r['texto']);
$r = post('user/listarSalas.php', [], $t4);
verificar('a conta desativada perde a sessão na hora: 401', $r['status'] === 401, $r['texto']);
$r = post('user/selectCoord.php', ['email' => 'coord4@escola.test', 'senha' => 'Senha@123']);
verificar('conta desativada não entra: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idCoord4, 'acao' => 'reativar'], $t3);
verificar('a gestão reativa a conta', $r['status'] === 200, $r['texto']);
$t4 = post('user/selectCoord.php', ['email' => 'coord4@escola.test', 'senha' => 'Senha@123'])['json']['dados']['token'] ?? '';
// Cargo e permissão (migração 010): a diretora que entra numa escola que já
// tem gestão era aprovada como Coordenação. Agora quem aprova escolhe, com
// a permissão sugerida pelo cargo.
$r = $novaConta('diretora@escola.test', ['id_escola' => $idHelen, 'cargo' => 'direcao']);
verificar('cadastro da diretora numa escola com gestão: Gestão prevista pelo cargo', ($r['json']['dados']['papel'] ?? '') === 'gestor'
    && ($r['json']['dados']['cargo'] ?? '') === 'direcao' && ($r['json']['dados']['aprovacao'] ?? '') === 'gestao', $r['texto']);
$confirmar('diretora@escola.test');
$idDiretora = $idDe('diretora@escola.test');
$pedidoDiretora = emailsComAssunto('coord3@escola.test', 'aguardando aprovação');
verificar('o pedido que chega para a gestão diz o cargo', str_contains((string) (end($pedidoDiretora)['texto'] ?? ''), 'como Direção'), $pedidoDiretora);
$r = post('escola/equipe.php', [], $t3);
$diretoraNaLista = array_values(array_filter($r['json']['dados']['equipe'] ?? [], fn($m) => ($m['email_coordenacao'] ?? '') === 'diretora@escola.test'))[0] ?? [];
verificar('a equipe mostra o cargo de quem pediu acesso', ($diretoraNaLista['cargo'] ?? '') === 'direcao', $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idDiretora, 'acao' => 'aprovar', 'papel' => 'chefe'], $t3);
verificar('permissão inválida na aprovação: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idDiretora, 'acao' => 'aprovar'], $t3);
verificar('diretora aprovada sem escolha explícita: Gestão, mesmo com a escola já tendo gestão', $r['status'] === 200
    && ($r['json']['dados']['papel'] ?? '') === 'gestor' && ($r['json']['dados']['situacao'] ?? '') === 'ativo', $r['texto']);
$novaConta('secretaria@escola.test', ['id_escola' => $idHelen, 'cargo' => 'secretaria']);
$confirmar('secretaria@escola.test');
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idDe('secretaria@escola.test'), 'acao' => 'aprovar', 'papel' => 'gestor'], $t3);
verificar('quem aprova escolhe Gestão para a secretaria', ($r['json']['dados']['papel'] ?? '') === 'gestor', $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idDe('secretaria@escola.test'), 'acao' => 'tornar_coordenador'], $t3);
verificar('com mais de uma gestão, uma pode voltar a ser Coordenação', ($r['json']['dados']['papel'] ?? '') === 'coordenador', $r['texto']);
// A escola volta a ter só uma gestão (coord3), como os testes seguintes esperam.
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idDiretora, 'acao' => 'tornar_coordenador'], $t3);
verificar('...e a diretora também (a escola segue com a gestão de coord3)', ($r['json']['dados']['papel'] ?? '') === 'coordenador', $r['texto']);
$r = $novaConta('coord6@escola.test', ['nome_escola' => 'Escola Municipal Seis', 'municipio' => 'Santo André']);
verificar('escola fora do catálogo: a conta cria a escola (com o município)', ($r['json']['dados']['aprovacao'] ?? '') === 'equipe'
    && valor("SELECT municipio FROM tb_escola WHERE nome_escola = 'Escola Municipal Seis'") === 'SANTO ANDRÉ', $r['texto']);
$confirmar('coord6@escola.test');
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idDe('coord6@escola.test'), 'acao' => 'aprovar'], $tAdmin);
verificar('...e, aprovada pela equipe, vira a gestão dela', ($r['json']['dados']['papel'] ?? '') === 'gestor', $r['texto']);

// Um e-mail digitado errado (ou de outra pessoa) não fica preso: com o
// link vencido e nunca confirmado, o cadastro novo toma o lugar.
$novaConta('digitado@escola.test', ['id_escola' => $idHelen]);
$idDigitado = $idDe('digitado@escola.test');
$r = $novaConta('digitado@escola.test', ['nome_escola' => 'Escola Certa']);
verificar('e-mail cadastrado com o link ainda valendo: 409', $r['status'] === 409, $r['texto']);
sql("UPDATE tb_verificacao_email SET expira_em = NOW() - INTERVAL '1 minute' WHERE id_coordenacao = ?", [$idDigitado]);
$r = $novaConta('digitado@escola.test', ['nome_escola' => 'Escola Certa']);
verificar('link vencido e nunca confirmado: o cadastro novo toma o lugar do antigo, sem duplicar', $r['status'] === 200
    && (int) valor("SELECT count(*) FROM tb_coordenacao WHERE email_coordenacao = 'digitado@escola.test'") === 1
    && $idDe('digitado@escola.test') === $idDigitado && ($r['json']['dados']['nome_escola'] ?? '') === 'Escola Certa'
    && count(emailsPara('digitado@escola.test')) === 2, $r['texto']);

// ------------------------------------------------------------ configuração da escola
secao('Escola: horários das turmas, tolerância, calendário e aviso por limite');
$r = post('user/listarSalas.php', [], $t3);
verificar('escola nova começa sem turmas (não vê as da escola 1)', ($r['json']['dados'] ?? null) === [], $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => ' 3º  A ', 'periodo_sala' => 'Matutino'], $t3);
verificar('turma sem horário é recusada (nada de "Indefinido" nem de horário completado sozinho): 422', $r['status'] === 422
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'início e o fim da aula'), $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º Z', 'periodo_sala' => 'Indefinido', 'horario_inicio' => '07:00', 'horario_fim' => '23:00'], $t3);
verificar('período "Indefinido" não é mais aceito: 422', $r['status'] === 422 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Indefinido'), $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º Z', 'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $t3);
verificar('turma sem período: 422', $r['status'] === 422, $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => ' 3º  A ', 'periodo_sala' => 'Matutino', 'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $t3);
$sala3 = (int) ($r['json']['dados']['id_sala'] ?? 0);
verificar('a coordenação cadastra a turma com o horário dela', $r['status'] === 201 && ($r['json']['dados']['nome_sala'] ?? '') === '3º A'
    && ($r['json']['dados']['horario'] ?? []) === ['inicio' => '07:00', 'fim' => '12:20'], $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º a', 'periodo_sala' => 'Matutino', 'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $t3);
verificar('turma com o mesmo nome na mesma escola: 409', $r['status'] === 409, $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º N', 'periodo_sala' => 'Noturno', 'horario_inicio' => '19:00', 'horario_fim' => '18:00'], $t3);
verificar('fim da aula antes do início: 422', $r['status'] === 422, $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º N', 'periodo_sala' => 'Madrugada', 'horario_inicio' => '01:00', 'horario_fim' => '05:00'], $t3);
verificar('período fora do que o banco aceita: 422', $r['status'] === 422, $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º N', 'periodo_sala' => 'Noturno', 'horario_inicio' => '19:00', 'horario_fim' => '23:00'], $t3);
$sala3n = (int) ($r['json']['dados']['id_sala'] ?? 0);
verificar('turma do noturno (19:00 às 23:00)', ($r['json']['dados']['horario'] ?? []) === ['inicio' => '19:00', 'fim' => '23:00'], $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º I', 'periodo_sala' => 'Integral', 'horario_inicio' => '00:00', 'horario_fim' => '23:59'], $t3);
$sala3i = (int) ($r['json']['dados']['id_sala'] ?? 0);
verificar('período Integral (PEI), com horário próprio', $r['status'] === 201 && $sala3i > 0, $r['texto']);
$r = post('user/addSala.php', ['nome_sala' => '3º X', 'periodo_sala' => 'Noturno']);
verificar('cadastrar turma sem token: 401', $r['status'] === 401, $r['texto']);
$r = post('user/listarSalas.php', [], $t1);
verificar('as turmas da escola nova não aparecem para a escola 1', !in_array($sala3, array_column($r['json']['dados'] ?? [], 'id_sala'), true), $r['texto']);
$tina = (int) ($novoAluno($t3, $sala3, 'Tina Três')['json']['dados']['id_aluno'] ?? 0);
$nico = (int) ($novoAluno($t3, $sala3n, 'Nico Noite')['json']['dados']['id_aluno'] ?? 0);
$ivo = (int) ($novoAluno($t3, $sala3i, 'Ivo Integral')['json']['dados']['id_aluno'] ?? 0);
$r = post('user/filtroAluno.php', ['pagina' => 1, 'por_pagina' => 50], $t3);
verificar('escola nova lista só os próprios alunos', array_column($r['json']['dados']['alunos'] ?? [], 'nome_aluno') === ['IVO INTEGRAL', 'NICO NOITE', 'TINA TRÊS'], $r['texto']);

$r = $atraso($nico, "$d1 22:30", $t3);
$esperadoUtc = (new DateTimeImmutable("$d1 22:30", $fuso))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
verificar('entrada atrasada às 22:30 no noturno é gravada em UTC (01:30 do dia seguinte)', $r['status'] === 200
    && valor("SELECT to_char(dta_atraso, 'YYYY-MM-DD HH24:MI:SS') FROM tb_atraso WHERE id_atraso = ?", [$r['json']['dados']['id_atraso'] ?? 0]) === $esperadoUtc, $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $nico, 'data_inicio' => $d1, 'data_fim' => $d1], $t3);
verificar('...e aparece no dia local certo', count($r['json']['dados']['atrasos'] ?? []) === 1, $r['texto']);
$r = $atraso($nico, "$d2 08:00", $t3);
verificar('aluno do noturno com "entrada atrasada" de manhã: 422', $r['status'] === 422, $r['texto']);

$r = post('escola/salvarTurma.php', ['id_sala' => $sala3, 'horario_inicio' => null, 'horario_fim' => null], $t3);
verificar('horário null não "volta ao padrão": 422', $r['status'] === 422 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'início e o fim'), $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $sala3, 'periodo_sala' => 'Indefinido'], $t3);
verificar('a gestão não grava "Indefinido": 422', $r['status'] === 422, $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $sala3, 'horario_inicio' => '07:30', 'horario_fim' => '12:50'], $t3);
verificar('a gestão muda o horário da turma', $r['status'] === 200 && ($r['json']['dados']['horario'] ?? []) === ['inicio' => '07:30', 'fim' => '12:50'], $r['texto']);
// Turma antiga, de antes da regra: "Indefinido" e sem horário (só pelo banco).
$salaAntiga = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('Antiga', 'Indefinido', ?) RETURNING id_sala",
    [(int) valor("SELECT id_escola FROM tb_sala WHERE id_sala = ?", [$sala3])]);
$turmasDaEscola3 = array_column(post('user/listarSalas.php', [], $t3)['json']['dados'] ?? [], null, 'id_sala');
verificar('a lista marca a turma antiga sem horário (horario_definido false) e as outras como definidas',
    ($turmasDaEscola3[$salaAntiga]['horario_definido'] ?? null) === false && ($turmasDaEscola3[$sala3]['horario_definido'] ?? null) === true
    && ($turmasDaEscola3[$sala3n]['horario_definido'] ?? null) === true, $turmasDaEscola3);
$r = post('escola/configuracao.php', [], $t3);
verificar('a tela Escola também marca a turma antiga', (array_column($r['json']['dados']['turmas'] ?? [], 'horario_definido', 'id_sala')[$salaAntiga] ?? null) === false, $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $salaAntiga, 'nome_sala' => 'Antiga 2'], $t3);
verificar('a turma antiga só é salva quando ganha período e horário: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $salaAntiga, 'periodo_sala' => 'Vespertino', 'horario_inicio' => '13:00', 'horario_fim' => '18:20'], $t3);
verificar('...e com período e horário fica definida', $r['status'] === 200 && (array_column(post('user/listarSalas.php', [], $t3)['json']['dados'] ?? [],
    'horario_definido', 'id_sala')[$salaAntiga] ?? null) === true, $r['texto']);
$r = $atraso($tina, "$d1 07:35", $t3);
verificar('com o horário novo (07:30), 07:35 está na tolerância: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', '07:40'), $r['texto']);
$r = post('escola/salvarConfiguracao.php', ['tolerancia_minutos' => 0], $t3);
verificar('a gestão zera a tolerância', ($r['json']['dados']['tolerancia_minutos'] ?? null) === 0, $r['texto']);
$r = $atraso($tina, "$d1 07:35", $t3);
verificar('sem tolerância, 07:35 já é entrada atrasada', $r['status'] === 200, $r['texto']);
$r = post('escola/salvarConfiguracao.php', ['tolerancia_minutos' => 61], $t3);
verificar('tolerância acima de 60 minutos: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $sala1, 'horario_inicio' => '08:00'], $t3);
verificar('a gestão não mexe em turma de outra escola: 404', $r['status'] === 404, $r['texto']);
$r = post('escola/salvarTurma.php', ['id_sala' => $sala3, 'horario_inicio' => '08:00'], $t4);
verificar('coordenador(a) não muda horário de turma: 403', $r['status'] === 403, $r['texto']);

$r = post('escola/adicionarCalendario.php', ['data_inicio' => $d2, 'tipo' => 'sem_aula', 'descricao' => 'Conselho de classe'], $t3);
$idConselho = (int) ($r['json']['dados']['id_calendario'] ?? 0);
verificar('a gestão marca um dia sem aula', $r['status'] === 201 && $idConselho > 0, $r['texto']);
$r = $atraso($tina, "$d2 08:00", $t3);
verificar('no dia sem aula da escola não há entrada atrasada: 422 com o motivo', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', 'Conselho de classe'), $r['texto']);
$r = post('escola/adicionarCalendario.php', ['data_inicio' => $sabado, 'tipo' => 'aula_extra', 'descricao' => 'Sábado letivo'], $t3);
verificar('a gestão marca um sábado letivo', $r['status'] === 201, $r['texto']);
$r = $atraso($tina, "$sabado 08:00", $t3);
verificar('no sábado letivo a entrada atrasada é aceita', $r['status'] === 200, $r['texto']);
$r = post('escola/adicionarCalendario.php', ['data_inicio' => $d2, 'tipo' => 'feriado', 'descricao' => 'x'], $t3);
verificar('tipo de dia desconhecido: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/adicionarCalendario.php', ['data_inicio' => $d1, 'data_fim' => $d2, 'tipo' => 'sem_aula', 'descricao' => 'x'], $t3);
verificar('data final antes da inicial: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/adicionarCalendario.php', ['data_inicio' => $d2, 'tipo' => 'sem_aula', 'descricao' => 'x'], $t4);
verificar('coordenador(a) não mexe no calendário: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/configuracao.php', ['ano' => (int) substr($d2, 0, 4)], $t3);
verificar('tela da escola: dados do catálogo, turmas com horário, feriados e calendário',
    (int) ($r['json']['dados']['escola']['codigo_cie'] ?? 0) === 30806 && count($r['json']['dados']['turmas'] ?? []) === 4 // 3º A, 3º N, 3º I e a "Antiga"
    && count($r['json']['dados']['feriados'] ?? []) >= 13 && in_array($idConselho, array_column($r['json']['dados']['calendario'] ?? [], 'id_calendario'), true)
    && ($r['json']['dados']['pode_editar'] ?? null) === true, $r['texto']);
$r = post('escola/configuracao.php', [], $t4);
verificar('coordenador(a) vê a tela da escola, sem poder editar', ($r['json']['dados']['pode_editar'] ?? null) === false, $r['texto']);
$r = post('escola/removerCalendario.php', ['id_calendario' => $idConselho], $t1);
verificar('outra escola removendo período do calendário: 404', $r['status'] === 404, $r['texto']);
$r = post('escola/removerCalendario.php', ['id_calendario' => $idConselho], $t3);
verificar('a gestão remove o período', $r['status'] === 200, $r['texto']);

// Aviso por limite logo depois do registro, sem ninguém abrir a tela de
// alertas: a 3ª entrada atrasada da Tina passa do limite.
$addResp($t3, $tina, gerarCpf(7), '(11) 97777-0001', 'Feminino');
$r = $atraso($tina, "$d3 08:00", $t3);
verificar('3ª entrada atrasada passa do limite: o aviso sai na hora', ($r['json']['dados']['avisos']['limite']['atrasos']['enviados'] ?? 0) === 1, $r['texto']);
$enviosTina = enviosWhatsapp('5511977770001');
verificar('o provedor recebeu o aviso de limite da Tina', count(array_filter($enviosTina, fn($e) => str_contains((string) ($e['texto'] ?? ''), 'Tina Três')
    && str_contains((string) ($e['texto'] ?? ''), 'Pedimos que converse'))) === 1, $enviosTina);
verificar('escola que não mexeu na configuração: o aviso daquela entrada atrasada também sai (ligado por padrão)',
    count(array_filter($enviosTina, fn($e) => str_contains((string) ($e['texto'] ?? ''), 'registramos a entrada atrasada de Tina Três'))) === 1, $enviosTina);
$r = $saida($tina, "$d3 10:00", $t3);
verificar('o registro seguinte, dentro do intervalo, não repete o aviso', ($r['json']['dados']['avisos']['limite']['atrasos']['ja_avisado'] ?? null) === true, $r['texto']);

// Presença do app depois da tolerância vira entrada atrasada sozinha.
// Turma de dia inteiro, sem tolerância, e hoje como dia letivo extra:
// o teste não depende da hora em que roda.
post('escola/adicionarCalendario.php', ['data_inicio' => $hoje, 'tipo' => 'aula_extra', 'descricao' => 'Dia de teste'], $t3);
$r = post('presenca/registrar.php', ['id_aluno' => $ivo, 'metodo' => 'manual'], $t3);
verificar('presença depois da tolerância já registra a entrada atrasada (origem: presença)', $r['status'] === 201
    && ($r['json']['dados']['entrada']['situacao'] ?? '') === 'atrasada' && ($r['json']['dados']['entrada']['id_atraso'] ?? 0) > 0
    && valor("SELECT origem FROM tb_atraso WHERE id_aluno = ?", [$ivo]) === 'presenca', $r['texto']);
post('escola/salvarConfiguracao.php', ['atraso_pela_presenca' => false], $t3);
$iara = (int) ($novoAluno($t3, $sala3i, 'Iara Integral')['json']['dados']['id_aluno'] ?? 0);
$r = post('presenca/registrar.php', ['id_aluno' => $iara, 'metodo' => 'manual'], $t3);
verificar('com a opção desligada, a presença fica só como presença', ($r['json']['dados']['entrada']['situacao'] ?? '') === 'atrasada'
    && array_key_exists('id_atraso', $r['json']['dados']['entrada'] ?? []) && $r['json']['dados']['entrada']['id_atraso'] === null
    && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$iara]) === 0, $r['texto']);
post('escola/salvarConfiguracao.php', ['atraso_pela_presenca' => true, 'tolerancia_minutos' => 10], $t3);

$idAtrasoIvo = (int) valor("SELECT id_atraso FROM tb_atraso WHERE id_aluno = ?", [$ivo]);
$r = post('registro/remover.php', ['tipo' => 'atraso', 'id' => $idAtrasoIvo], $t1);
verificar('outra escola cancelando registro: 404', $r['status'] === 404, $r['texto']);
$r = post('registro/remover.php', ['tipo' => 'atraso', 'id' => $idAtrasoIvo], $t4);
verificar('coordenador(a) não cancela registro feito por outra pessoa: 403', $r['status'] === 403, $r['texto']);
$r = post('registro/remover.php', ['tipo' => 'atraso', 'id' => $idAtrasoIvo], $t3);
// Desde a migração 012 o registro não é apagado: fica cancelado (exclusão
// lógica), fora das contas, com quem cancelou - ver a seção de cancelamento.
verificar('a gestão cancela um registro feito por engano (sem apagar)', $r['status'] === 200
    && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ? AND cancelado_em IS NULL", [$ivo]) === 0
    && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ? AND cancelado_em IS NOT NULL", [$ivo]) === 1, $r['texto']);

// ------------------------------------------------------------ administração
secao('Administração do sistema (equipe)');
$r = post('admin/resumo.php', [], $tAdmin);
verificar('resumo: catálogo, escolas em uso e contas', ($r['json']['dados']['escolas_catalogo'] ?? 0) === 5795
    && ($r['json']['dados']['catalogo']['versao'] ?? '') === 'SEDUC-SP 08/2026' && ($r['json']['dados']['contas_ativas'] ?? 0) >= 5, $r['texto']);
$r = post('admin/resumo.php', [], $t1);
verificar('resumo para conta comum: 404', $r['status'] === 404, $r['texto']);
$r = post('admin/escolas.php', ['em_uso' => true], $tAdmin);
verificar('escolas em uso, com contas, turmas e alunos', in_array($idHelen, array_column($r['json']['dados']['escolas'] ?? [], 'id_escola'), true), $r['texto']);
$r = post('admin/escolas.php', ['busca' => 'adamantina'], $tAdmin);
verificar('a equipe busca no catálogo inteiro', ($r['json']['dados']['total_registros'] ?? 0) >= 2
    && count(array_filter($r['json']['dados']['escolas'] ?? [], fn($e) => $e['municipio'] !== 'ADAMANTINA' && $e['diretoria_ensino'] !== 'ADAMANTINA')) === 0, $r['texto']);
$novaConta('coord7@escola.test', ['id_escola' => $idHelen]);
$confirmar('coord7@escola.test');
$idCoord7 = $idDe('coord7@escola.test');
$r = post('admin/contas.php', ['situacao' => 'pendente'], $tAdmin);
verificar('a equipe vê as contas pendentes de todas as escolas', in_array('coord7@escola.test', array_column($r['json']['dados']['contas'] ?? [], 'email_coordenacao'), true), $r['texto']);
$pedidoCoord7 = array_values(array_filter($r['json']['dados']['contas'] ?? [], fn($c) => $c['email_coordenacao'] === 'coord7@escola.test'))[0] ?? [];
verificar('a lista diz se a escola do pedido já tem gestão (o modal de aprovação usa)', ($pedidoCoord7['escola_tem_gestao'] ?? null) === true, $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord7, 'acao' => 'aprovar'], $tAdmin);
verificar('a equipe aprova uma conta de qualquer escola', $r['status'] === 200 && ($r['json']['dados']['situacao'] ?? '') === 'ativo', $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord7, 'acao' => 'mover_escola', 'id_escola' => 1], $tAdmin);
verificar('a equipe move a conta para a escola certa (como coordenadora: lá já há gestão)', $r['status'] === 200
    && ($r['json']['dados']['id_escola'] ?? 0) === 1 && ($r['json']['dados']['papel'] ?? '') === 'coordenador', $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord3, 'acao' => 'desativar'], $tAdmin);
verificar('nem a equipe deixa uma escola sem gestão ativa: 409', $r['status'] === 409, $r['texto']);
// Sem provedor de e-mail o link não chega: a equipe confirma no lugar da
// pessoa, depois de falar com ela.
$novaConta('coord8@escola.test', ['nome_escola' => 'Escola Oito']);
$idCoord8 = $idDe('coord8@escola.test');
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord8, 'acao' => 'confirmar_email'], $t1);
verificar('conta comum não confirma o e-mail de ninguém: 404', $r['status'] === 404, $r['texto']);
$r = post('admin/contas.php', ['situacao' => 'pendente', 'busca' => 'coord8'], $tAdmin);
verificar('a lista de contas mostra quem ainda não confirmou o e-mail', ($r['json']['dados']['contas'][0]['email_verificado'] ?? null) === false, $r['texto']);
verificar('escola nova, sem gestão: a lista avisa (quem for aprovado vira a gestão)', ($r['json']['dados']['contas'][0]['escola_tem_gestao'] ?? null) === false, $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord8, 'acao' => 'confirmar_email'], $tAdmin);
verificar('a equipe confirma o e-mail no lugar da pessoa', $r['status'] === 200 && ($r['json']['dados']['email_verificado'] ?? null) === true, $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord8, 'acao' => 'confirmar_email'], $tAdmin);
verificar('confirmar de novo: 409', $r['status'] === 409, $r['texto']);
$r = post('admin/atualizarConta.php', ['id_coordenacao' => $idCoord8, 'acao' => 'recusar'], $tAdmin);
verificar('a equipe recusa um pedido, e a pessoa fica sabendo por e-mail', $r['status'] === 200
    && count(emailsComAssunto('coord8@escola.test', 'não foi aprovado')) === 1, $r['texto']);
post('suporte/abrirChamado.php', ['categoria' => 'duvida', 'assunto' => 'Horário da turma', 'mensagem' => 'Como mudo o horário da turma do noturno?'], $t3);
$r = post('admin/chamados.php', ['status' => 'aberto'], $tAdmin);
$idChamado = (int) ($r['json']['dados']['chamados'][0]['id_chamado'] ?? 0);
verificar('a equipe vê os chamados abertos, com a escola de quem abriu', $idChamado > 0
    && ($r['json']['dados']['chamados'][0]['nome_escola'] ?? '') === 'E.E. Helen Keller', $r['texto']);
$r = post('admin/responderChamado.php', ['id_chamado' => $idChamado, 'status' => 'respondido'], $tAdmin);
verificar('marcar como respondido sem resposta: 422', $r['status'] === 422, $r['texto']);
$r = post('admin/responderChamado.php', ['id_chamado' => $idChamado, 'resposta' => 'Em Escola > Turmas e horários.'], $tAdmin);
verificar('a equipe responde o chamado', $r['status'] === 200, $r['texto']);
$r = post('suporte/listarChamados.php', [], $t3);
verificar('quem abriu vê a resposta em Meus chamados', ($r['json']['dados'][0]['status'] ?? '') === 'respondido'
    && str_contains($r['json']['dados'][0]['resposta'] ?? '', 'Turmas e horários'), $r['texto']);
$r = post('admin/responderChamado.php', ['id_chamado' => $idChamado, 'status' => 'fechado'], $t3);
verificar('conta comum respondendo chamado: 404', $r['status'] === 404, $r['texto']);

// ------------------------------------------------------------ contato comercial (migração 017)
secao('Contato comercial do site público (sem login)');
$mensagemContatoRecebido = 'Recebemos sua mensagem. A equipe do BioFrequência vai responder pelo e-mail informado.';
$mensagemContatoLimite = 'Recebemos muitas mensagens agora. Tente de novo mais tarde.';
$mensagemSemConsentimento = 'Para enviarmos uma resposta, aceite o uso dos seus dados para este contato.';
// Cada rede é um IP no X-Forwarded-For, que a API só lê com CONFIAR_PROXY=1 (como no Render).
verificar('CONFIAR_PROXY=1 no ambiente da API e do teste (as redes são simuladas pelo X-Forwarded-For)', getenv('CONFIAR_PROXY') === '1');
$redeContato = fn(int $n) => "X-Forwarded-For: 198.51.100.$n";
$hashDaRede = fn(int $n) => hash_hmac('sha256', "198.51.100.$n", hash('sha256', 'biofrequencia:contato-comercial:' . $jwtSecret));
$contatoValido = fn(array $mudancas = []) => array_merge([
    'nome' => 'Marta Souza', 'email' => 'marta@secretaria.test', 'telefone' => '(11) 3333-4444', 'escola' => 'E.E. Exemplo',
    'cargo' => 'Diretora', 'mensagem' => 'Gostaria de conhecer o BioFrequência para a nossa escola.', 'consentimento' => true, 'site' => '',
], $mudancas);
$enviarContato = fn(array $corpo, int $rede, array $cabecalhos = []) => post('publico/contato.php', $corpo, null, [$redeContato($rede), ...$cabecalhos]);
$contatosGravados = fn() => (int) valor("SELECT COUNT(*) FROM tb_contato_comercial");
$avisosDeContato = fn(string $email = 'admin@escola.test') => emailsComAssunto($email, 'Novo contato pelo site');

$r = $preflight('publico/contato.php', $origem);
verificar('preflight do formulário: 204 com Allow-Origin', $r['status'] === 204 && ($r['h']['access-control-allow-origin'] ?? null) === $origem, [$r['status'], $r['h']]);

$avisosAntes = count($avisosDeContato());
$r = $enviarContato($contatoValido(['site' => 'https://spam.example']), 10, ["Origin: $origem"]);
verificar('robô (campo "site" preenchido): 201 com a mensagem de sucesso', $r['status'] === 201 && ($r['json']['sucesso'] ?? null) === true
    && ($r['json']['mensagem'] ?? '') === $mensagemContatoRecebido, $r['texto']);
$r = $enviarContato(['site' => 'x', 'nome' => 'A'], 10);
verificar('robô com campos inválidos também recebe 201 (não descobre o filtro)', $r['status'] === 201, $r['texto']);
verificar('...e nada é gravado nem avisado à equipe', $contatosGravados() === 0 && count($avisosDeContato()) === $avisosAntes);

foreach ([
    'nome com 1 letra'          => [['nome' => 'A'], 'nome'],
    'e-mail inválido'           => [['email' => 'marta@'], 'email'],
    'telefone com 9 dígitos'    => [['telefone' => '123456789'], 'telefone'],
    'escola com 151 caracteres' => [['escola' => str_repeat('e', 151)], 'escola'],
    'cargo com 81 caracteres'   => [['cargo' => str_repeat('c', 81)], 'cargo'],
    'mensagem curta'            => [['mensagem' => 'Oi, tudo'], 'mensagem'],
    'mensagem com 2001'         => [['mensagem' => str_repeat('m', 2001)], 'mensagem'],
] as $caso => [$mudancas, $campo]) {
    $r = $enviarContato($contatoValido($mudancas), 11);
    verificar("$caso: 422 apontando o campo", $r['status'] === 422 && ($r['json']['dados']['campo'] ?? null) === $campo
        && is_string($r['json']['mensagem'] ?? null), $r['texto']);
}
$semConsentimento = $contatoValido();
unset($semConsentimento['consentimento']);
foreach (['sem consentimento' => $semConsentimento, 'consentimento "true" em texto' => $contatoValido(['consentimento' => 'true']),
          'consentimento false' => $contatoValido(['consentimento' => false])] as $caso => $corpo) {
    $r = $enviarContato($corpo, 11);
    verificar("$caso: 422 pedindo o aceite", $r['status'] === 422 && ($r['json']['mensagem'] ?? '') === $mensagemSemConsentimento
        && ($r['json']['dados']['campo'] ?? null) === 'consentimento', $r['texto']);
}
verificar('nenhuma recusa grava nada', $contatosGravados() === 0);

$r = $enviarContato($contatoValido(['email' => ' Marta@Secretaria.TEST ']), 12, ["Origin: $origem"]);
$idContato1 = (int) ($r['json']['dados']['id_contato'] ?? 0);
verificar('mensagem válida: 201 com o id e a mensagem combinada (e CORS)', $r['status'] === 201 && $idContato1 > 0
    && ($r['json']['mensagem'] ?? '') === $mensagemContatoRecebido && ($r['h']['access-control-allow-origin'] ?? null) === $origem, $r['texto']);
$linhaContato = sql("SELECT * FROM tb_contato_comercial WHERE id_contato = ?", [$idContato1])[0] ?? [];
verificar('grava os dados arrumados (e-mail em minúsculas, telefone só com dígitos), ainda não lido', ($linhaContato['telefone'] ?? '') === '1133334444'
    && ($linhaContato['email'] ?? '') === 'marta@secretaria.test' && ($linhaContato['cargo'] ?? '') === 'Diretora'
    && array_key_exists('lido_em', $linhaContato) && $linhaContato['lido_em'] === null, $linhaContato);
verificar('o IP não é gravado: só o HMAC com o segredo do servidor', ($linhaContato['ip_hash'] ?? '') === $hashDaRede(12)
    && !str_contains(json_encode($linhaContato), '198.51.100'), $linhaContato);
$avisos = $avisosDeContato();
$aviso = end($avisos) ?: [];
verificar('a equipe recebe o aviso, com "responder para" o visitante e o link da lista', count($avisos) === $avisosAntes + 1
    && ($aviso['reply_to'] ?? null) === 'marta@secretaria.test' && str_contains((string) ($aviso['texto'] ?? ''), "$siteUrl/admin?aba=contatos")
    && str_contains((string) ($aviso['texto'] ?? ''), 'Gostaria de conhecer') && str_contains((string) ($aviso['texto'] ?? ''), '(11) 3333-4444'), $aviso);
verificar('...em todos os e-mails de ADMIN_EMAILS', count($avisosDeContato('equipe2@escola.test')) === 1);

$situacoes = [];
for ($i = 2; $i <= 5; $i++) {
    $situacoes[] = $enviarContato($contatoValido(['mensagem' => "Mensagem número $i da mesma rede."]), 12)['status'];
}
verificar('até 5 mensagens da mesma rede na hora: 201', $situacoes === [201, 201, 201, 201], $situacoes);
$r = $enviarContato($contatoValido(), 12);
verificar('a 6ª da mesma rede na hora: 429 com a mensagem combinada, sem gravar', $r['status'] === 429
    && ($r['json']['mensagem'] ?? '') === $mensagemContatoLimite
    && (int) valor("SELECT COUNT(*) FROM tb_contato_comercial WHERE ip_hash = ?", [$hashDaRede(12)]) === 5, $r['texto']);
$r = $enviarContato($contatoValido(['nome' => 'Outra Rede']), 13);
verificar('outra rede continua enviando', $r['status'] === 201, $r['texto']);
sql("UPDATE tb_contato_comercial SET criado_em = criado_em - INTERVAL '61 minutes' WHERE ip_hash = ?", [$hashDaRede(12)]);
$r = $enviarContato($contatoValido(['mensagem' => 'Voltei depois de uma hora.']), 12);
verificar('passada a hora, a mesma rede volta a enviar', $r['status'] === 201, $r['texto']);

$noDia = (int) valor("SELECT COUNT(*) FROM tb_contato_comercial WHERE criado_em > NOW() - INTERVAL '1 day'");
sql("INSERT INTO tb_contato_comercial (nome, email, mensagem, ip_hash)
     SELECT 'Robô ' || g, 'robo' || g || '@enchimento.test', 'Mensagem de enchimento.', md5(g::text) || md5((g + 1)::text)
     FROM generate_series(1, ?::int) g", [100 - $noDia]);
$r = $enviarContato($contatoValido(['nome' => 'Rede Nova']), 14);
verificar('com 100 mensagens no dia, qualquer rede recebe 429', $r['status'] === 429 && ($r['json']['mensagem'] ?? '') === $mensagemContatoLimite, $r['texto']);
sql("DELETE FROM tb_contato_comercial WHERE email LIKE '%@enchimento.test'");
$r = $enviarContato($contatoValido(['nome' => 'Rede Nova']), 14);
$idContatoMaisNovo = (int) ($r['json']['dados']['id_contato'] ?? 0);
verificar('abaixo do limite do dia, volta a aceitar', $r['status'] === 201 && $idContatoMaisNovo > $idContato1, $r['texto']);

$r = post('admin/contatos.php', [], $t1);
verificar('lista de contatos para conta comum: 404', $r['status'] === 404, $r['texto']);
$r = post('admin/contatos.php', []);
verificar('lista de contatos sem login: 401', $r['status'] === 401, $r['texto']);
$totalContatos = $contatosGravados();
$r = post('admin/contatos.php', [], $tAdmin);
$listaContatos = $r['json']['dados']['contatos'] ?? [];
verificar('a equipe vê os contatos, mais novos primeiro, com o total e os novos', $r['status'] === 200
    && ($listaContatos[0]['id_contato'] ?? 0) === $idContatoMaisNovo && ($r['json']['dados']['total_registros'] ?? 0) === $totalContatos
    && ($r['json']['dados']['novos'] ?? 0) === $totalContatos && ($r['json']['dados']['pagina_atual'] ?? 0) === 1
    && ($r['json']['dados']['total_paginas'] ?? 0) === 1, $r['texto']);
verificar('cada contato traz exatamente os campos combinados', array_keys($listaContatos[0] ?? []) === [
    'id_contato', 'nome', 'email', 'telefone', 'escola', 'cargo', 'mensagem', 'criado_em', 'lido_em', 'lido_por'], $listaContatos[0] ?? null);

sql("INSERT INTO tb_contato_comercial (nome, email, mensagem, ip_hash, criado_em)
     SELECT 'Antigo ' || g, 'antigo' || g || '@enchimento.test', 'Mensagem antiga de enchimento.', md5(g::text) || md5(g::text), NOW() - INTERVAL '3 days'
     FROM generate_series(1, 25) g");
$r = post('admin/contatos.php', ['pagina' => 2], $tAdmin);
verificar('20 por página: a página 2 traz o resto', ($r['json']['dados']['total_paginas'] ?? 0) === 2
    && count($r['json']['dados']['contatos'] ?? []) === $totalContatos + 25 - 20 && ($r['json']['dados']['pagina_atual'] ?? 0) === 2, $r['texto']);
sql("DELETE FROM tb_contato_comercial WHERE email LIKE '%@enchimento.test'");

$r = post('admin/marcarContatoLido.php', ['id_contato' => $idContato1, 'lido' => true], $t1);
verificar('marcar como lido por conta comum: 404', $r['status'] === 404 && valor("SELECT lido_em FROM tb_contato_comercial WHERE id_contato = ?", [$idContato1]) === null, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['id_contato' => $idContato1, 'lido' => true], $tAdmin);
$lidoEm = $r['json']['dados']['lido_em'] ?? null;
verificar('a equipe marca como lido', $r['status'] === 200 && ($r['json']['dados']['id_contato'] ?? 0) === $idContato1 && $lidoEm !== null, $r['texto']);
$nomeDoAdmin = valor("SELECT nome_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'admin@escola.test'");
$r = post('admin/contatos.php', [], $tAdmin);
$contatoLido = array_values(array_filter($r['json']['dados']['contatos'] ?? [], fn($c) => $c['id_contato'] === $idContato1))[0] ?? [];
verificar('a lista diz quem leu (o nome da conta) e quando, e desconta dos novos', ($contatoLido['lido_por'] ?? null) === $nomeDoAdmin
    && ($contatoLido['lido_em'] ?? null) === $lidoEm && ($r['json']['dados']['novos'] ?? 0) === $totalContatos - 1, $contatoLido);
$r = post('admin/contatos.php', ['so_novos' => true], $tAdmin);
verificar('só os novos: a lida sai da lista', !in_array($idContato1, array_column($r['json']['dados']['contatos'] ?? [], 'id_contato'), true)
    && ($r['json']['dados']['total_registros'] ?? 0) === $totalContatos - 1 && ($r['json']['dados']['novos'] ?? 0) === $totalContatos - 1, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['id_contato' => $idContato1, 'lido' => true], $tAdmin);
verificar('marcar de novo mantém quando foi lido', $r['status'] === 200 && ($r['json']['dados']['lido_em'] ?? null) === $lidoEm, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['id_contato' => $idContato1, 'lido' => false], $tAdmin);
verificar('a equipe volta para não lido', $r['status'] === 200 && array_key_exists('lido_em', $r['json']['dados'] ?? [])
    && $r['json']['dados']['lido_em'] === null && valor("SELECT lido_por FROM tb_contato_comercial WHERE id_contato = ?", [$idContato1]) === null, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['id_contato' => 999999, 'lido' => true], $tAdmin);
verificar('contato que não existe: 404', $r['status'] === 404, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['id_contato' => $idContato1, 'lido' => 'sim'], $tAdmin);
verificar('"lido" que não é true/false: 422', $r['status'] === 422, $r['texto']);
$r = post('admin/marcarContatoLido.php', ['lido' => true], $tAdmin);
verificar('sem o contato: 422', $r['status'] === 422, $r['texto']);

// ------------------------------------------------------------ biometria e presença
secao('Biometria facial cifrada, identificação e presença automática');
// Vetores de 128 posições como os da face-api.js: cada "pessoa" é um
// vetor unitário; outra foto da mesma pessoa é o mesmo vetor com uma
// pequena variação (distância ~0,2); pessoas diferentes ficam a ~1,4.
$vetor = function (int $semente): array {
    mt_srand($semente);
    $v = [];
    for ($i = 0; $i < 128; $i++) {
        $v[] = mt_rand(-1000, 1000) / 1000;
    }
    $norma = sqrt(array_sum(array_map(fn($x) => $x * $x, $v)));
    return array_map(fn($x) => $x / $norma, $v);
};
$variacao = function (array $base, int $semente): array {
    mt_srand($semente);
    return array_map(fn($x) => $x + mt_rand(-1000, 1000) / 1000 * 0.03, $base);
};
$rostoAna = $vetor(101);
$rostoBruno = $vetor(202);
$amostrasAna = [$variacao($rostoAna, 1), $variacao($rostoAna, 2), $variacao($rostoAna, 3)];
$cadastrarFacial = fn(int $aluno, array $amostras, string $token) => post('biometria/cadastrarBiometriaFacial.php',
    ['id_aluno' => $aluno, 'amostras' => $amostras, 'modelo' => 'faceapi-resnet34-128'], $token);
$identificar = fn(array $rosto, string $token) => post('biometria/identificarFacial.php',
    ['embedding' => $rosto, 'modelo' => 'faceapi-resnet34-128'], $token);

$r = $cadastrarFacial($ana, $amostrasAna, $t1);
verificar('cadastrar biometria sem o consentimento do responsável: 409', $r['status'] === 409
    && ($r['json']['dados']['falta_consentimento'] ?? null) === true, $r['texto']);
$r = post('biometria/consentimento.php', ['id_aluno' => $ana], $t1);
verificar('consentimento sem o nome do responsável: 422', $r['status'] === 422, $r['texto']);
$r = post('biometria/consentimento.php', ['id_aluno' => $ana, 'nome_responsavel' => 'Mãe da Ana'], $t2);
verificar('outra escola registrando consentimento: 404', $r['status'] === 404, $r['texto']);
$r = post('biometria/consentimento.php', ['id_aluno' => $ana, 'nome_responsavel' => 'Mãe da Ana'], $t1);
verificar('registrar o consentimento: 200', $r['status'] === 200, $r['texto']);
$r = $cadastrarFacial($ana, [], $t1);
verificar('cadastro sem amostras: 422', $r['status'] === 422, $r['texto']);
$r = $cadastrarFacial($ana, array_fill(0, 6, $rostoAna), $t1);
verificar('mais de 5 amostras: 422', $r['status'] === 422, $r['texto']);
$r = $cadastrarFacial($ana, $amostrasAna, $t1);
verificar('cadastrar a biometria facial (3 amostras): 200', $r['status'] === 200 && ($r['json']['dados']['amostras'] ?? 0) === 3, $r['texto']);
$gravado = sql("SELECT embedding, cifrado, amostras FROM tb_biometria_facial WHERE id_aluno = ?", [$ana])[0] ?? [];
verificar('vetores gravados cifrados (AES-GCM), sem os números em texto', str_starts_with($gravado['embedding'] ?? '', 'gcm1:')
    && ($gravado['cifrado'] ?? false) === true && (int) ($gravado['amostras'] ?? 0) === 3 && !str_contains($gravado['embedding'] ?? '', '.'));

post('biometria/consentimento.php', ['id_aluno' => $bruno, 'nome_responsavel' => 'Pai do Bruno'], $t1);
$r = $cadastrarFacial($bruno, [$variacao($rostoAna, 9)], $t1);
verificar('rosto que já é de outro aluno: 409 dizendo com quem parece (evita vincular à pessoa errada)', $r['status'] === 409
    && ($r['json']['dados']['id_aluno_parecido'] ?? 0) === $ana && str_contains($r['json']['mensagem'] ?? '', 'ANA TESTE'), $r['texto']);
$r = $cadastrarFacial($bruno, [$variacao($rostoBruno, 4), $variacao($rostoBruno, 5)], $t1);
verificar('cadastrar o rosto do Bruno: 200', $r['status'] === 200, $r['texto']);

$r = $identificar($variacao($rostoAna, 7), $t1);
$idPresencaAna = (int) ($r['json']['dados']['presenca']['id_presenca'] ?? 0);
verificar('identificar: reconhece a Ana e registra a presença', $r['status'] === 200 && ($r['json']['dados']['reconhecido'] ?? null) === true
    && ($r['json']['dados']['aluno']['id_aluno'] ?? 0) === $ana && ($r['json']['dados']['aluno']['nome_sala'] ?? '') === '1A'
    && ($r['json']['dados']['presenca']['nova'] ?? null) === true, $r['texto']);
verificar('presença gravada no dia de hoje da escola, como facial',
    valor("SELECT dia_letivo::text || '|' || metodo FROM tb_presenca WHERE id_presenca = ?", [$idPresencaAna]) === "$hoje|facial");
$r = $identificar($variacao($rostoAna, 8), $t1);
verificar('identificar de novo no mesmo dia: avisa que já estava registrada, sem duplicar', ($r['json']['dados']['presenca']['nova'] ?? null) === false
    && ($r['json']['dados']['presenca']['id_presenca'] ?? 0) === $idPresencaAna
    && (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ?", [$ana]) === 1, $r['texto']);
$r = $identificar($vetor(303), $t1);
verificar('rosto desconhecido: não reconhecido e nenhuma presença nova', ($r['json']['dados']['reconhecido'] ?? null) === false
    && (int) valor("SELECT count(*) FROM tb_presenca WHERE id_coordenacao = ?", [$idCoord1]) === 1, $r['texto']);
verificar('as tentativas ficam registradas, sem dado biométrico',
    (int) valor("SELECT count(*) FROM tb_identificacao_biometrica WHERE id_coordenacao = ?", [$idCoord1]) === 3
    && (int) valor("SELECT count(*) FROM tb_identificacao_biometrica WHERE NOT reconhecido") === 1);
$r = $identificar($variacao($rostoAna, 10), $t2);
verificar('outra escola não reconhece os alunos da escola 1', ($r['json']['dados']['reconhecido'] ?? null) !== true
    && (int) valor("SELECT count(*) FROM tb_presenca WHERE id_coordenacao = ?", [$idCoord2]) === 0, $r['texto']);
$respostas = paralelo(array_fill(0, 4, ['biometria/identificarFacial.php', ['embedding' => $variacao($rostoBruno, 11), 'modelo' => 'faceapi-resnet34-128'], $t1]));
verificar('4 tablets reconhecendo o Bruno ao mesmo tempo: uma presença só',
    count(array_filter($respostas, fn($x) => ($x['json']['dados']['reconhecido'] ?? null) === true)) === 4
    && count(array_filter($respostas, fn($x) => ($x['json']['dados']['presenca']['nova'] ?? null) === true)) === 1
    && (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ?", [$bruno]) === 1, array_column($respostas, 'texto'));

$r = post('presenca/registrar.php', ['id_aluno' => $carla, 'metodo' => 'manual'], $t1);
verificar('presença manual (sem biometria): 201', $r['status'] === 201 && ($r['json']['dados']['presenca']['metodo'] ?? '') === 'manual', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $carla, 'metodo' => 'manual'], $t1);
verificar('presença manual repetida: 200 com a já registrada', $r['status'] === 200 && ($r['json']['dados']['presenca']['nova'] ?? null) === false, $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $carla, 'metodo' => 'facial'], $t1);
verificar('presença "facial" só pela identificação: 422', $r['status'] === 422, $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $carla, 'metodo' => 'manual'], $t2);
verificar('outra escola registrando presença: 404', $r['status'] === 404, $r['texto']);

$r = post('presenca/listar.php', [], $t1);
verificar('presenças de hoje: 3 presentes (Ana, Bruno, Carla) e 4 ainda não registrados', ($r['json']['dados']['total_alunos'] ?? 0) === 7
    && count($r['json']['dados']['presentes'] ?? []) === 3 && count($r['json']['dados']['ausentes'] ?? []) === 4, $r['texto']);
$r = post('presenca/listar.php', ['id_sala' => $sala2], $t1);
verificar('presenças de turma de outra escola: 404', $r['status'] === 404, $r['texto']);
$r = post('presenca/listar.php', ['data' => '30/10/2026'], $t1);
verificar('data fora do formato: 422', $r['status'] === 422, $r['texto']);
$r = post('presenca/listar.php', ['data' => $ontem], $t1);
verificar('presenças de ontem: nenhuma', ($r['json']['dados']['presentes'] ?? null) === [], $r['texto']);

$r = post('biometria/alunos.php', [], $t1);
$porAluno = array_column($r['json']['dados'] ?? [], null, 'id_aluno');
verificar('lista do app: biometria, consentimento e presença de hoje de cada aluno', count($porAluno) === 7
    && ($porAluno[$ana]['tem_facial'] ?? null) === true && ($porAluno[$ana]['consentimento_responsavel'] ?? '') === 'Mãe da Ana'
    && ($porAluno[$ana]['presenca_hoje'] ?? null) !== null && ($porAluno[$diego]['tem_facial'] ?? null) === false, $r['texto']);
$r = post('biometria/alunos.php', [], $t2);
verificar('lista do app só com os alunos da própria escola', array_column($r['json']['dados'] ?? [], 'nome_aluno') === ['ZECA VIZINHO'], $r['texto']);
$r = post('biometria/verificarBiometriaFacial.php', ['id_aluno' => $ana, 'embedding' => $variacao($rostoAna, 12)], $t1);
verificar('verificação 1:1 com o rosto da própria aluna: confere', ($r['json']['dados']['correspondeu'] ?? null) === true, $r['texto']);
$r = post('biometria/verificarBiometriaFacial.php', ['id_aluno' => $ana, 'embedding' => $rostoBruno], $t1);
verificar('verificação 1:1 com outro rosto: não confere', ($r['json']['dados']['correspondeu'] ?? null) === false, $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $ana], $t1);
verificar('página do aluno mostra o consentimento e a biometria facial', ($r['json']['dados']['aluno']['consentimento_responsavel'] ?? '') === 'Mãe da Ana'
    && ($r['json']['dados']['aluno']['facial_amostras'] ?? 0) === 3, $r['texto']);

$r = post('biometria/excluirBiometria.php', ['id_aluno' => $ana, 'tipo' => 'facial'], $t2);
verificar('outra escola apagando biometria: 404', $r['status'] === 404, $r['texto']);
$r = post('biometria/excluirBiometria.php', ['id_aluno' => $ana, 'tipo' => 'facial'], $t1);
verificar('apagar a biometria facial (LGPD): 200', $r['status'] === 200, $r['texto']);
$r = $identificar($variacao($rostoAna, 13), $t1);
verificar('depois de apagada, a Ana não é mais reconhecida', ($r['json']['dados']['reconhecido'] ?? null) === false, $r['texto']);
verificar('as presenças já registradas continuam (são histórico, não biometria)', (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ?", [$ana]) === 1);
$r = post('biometria/consentimento.php', ['id_aluno' => $bruno, 'revogar' => true], $t1);
verificar('revogar o consentimento apaga a biometria do aluno', $r['status'] === 200
    && (int) valor("SELECT count(*) FROM tb_biometria_facial WHERE id_aluno = ?", [$bruno]) === 0
    && (int) valor("SELECT count(*) FROM tb_consentimento_biometria WHERE id_aluno = ?", [$bruno]) === 0, $r['texto']);

secao('Biometria digital (preparada para o leitor)');
$template = base64_encode(random_bytes(400));
$digital = fn(string $tpl, string $token) => post('biometria/cadastrarBiometriaDigital.php',
    ['id_aluno' => $diego, 'dedo' => 'indicador direito', 'template' => $tpl, 'formato' => 'ISO 19794-2'], $token);
$r = $digital($template, $t1);
verificar('digital sem consentimento: 409', $r['status'] === 409, $r['texto']);
post('biometria/consentimento.php', ['id_aluno' => $diego, 'nome_responsavel' => 'Mãe do Diego'], $t1);
$r = $digital('não é base64', $t1);
verificar('template que não é base64: 422', $r['status'] === 422, $r['texto']);
$r = $digital($template, $t1);
verificar('cadastrar digital: 200 e gravada cifrada', $r['status'] === 200
    && str_starts_with((string) valor("SELECT template FROM tb_biometria_digital WHERE id_aluno = ?", [$diego]), 'gcm1:'), $r['texto']);
$r = post('biometria/templatesDigitais.php', [], $t1);
verificar('templates para o SDK do leitor: o mesmo template, só da própria escola', count($r['json']['dados'] ?? []) === 1
    && ($r['json']['dados'][0]['template'] ?? '') === $template, $r['status']);
$r = post('biometria/templatesDigitais.php', [], $t2);
verificar('outra escola não recebe as digitais', ($r['json']['dados'] ?? null) === [], $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $diego, 'metodo' => 'digital'], $t1);
verificar('presença pela digital identificada no aparelho: 201', $r['status'] === 201 && ($r['json']['dados']['presenca']['metodo'] ?? '') === 'digital', $r['texto']);

// ------------------------------------------------------------ celular do aluno
secao('Celular do aluno (fluxo anterior): check-in e ocorrências');
// Aparelho conectado antes do app da coordenação, como os que existem em
// produção: continuam aceitos, mas nenhum aparelho novo é registrado.
$uuid = 'aparelho-ci-' . bin2hex(random_bytes(4));
$segredo2 = bin2hex(random_bytes(32));
sql("INSERT INTO tb_dispositivo_aluno (id_aluno, device_uuid, device_secret) VALUES (?, ?, ?)", [$elisa, $uuid, $segredo2]);
$r = post('digital/checkinBiometrico.php', assinado($uuid, bin2hex(random_bytes(32)), 'atraso'));
verificar('assinatura com outro segredo: 401', $r['status'] === 401, $r['texto']);
$r = post('digital/checkinBiometrico.php', assinado($uuid, $segredo2, 'atraso'));
$idCheckin = (int) ($r['json']['dados']['id_checkin'] ?? 0);
verificar('check-in assinado: 200', $r['status'] === 200 && $idCheckin > 0, $r['texto']);
$r = post('digital/checkinBiometrico.php', assinado($uuid, $segredo2, 'atraso'));
verificar('segundo toque no mesmo dia devolve o mesmo check-in', ($r['json']['dados']['id_checkin'] ?? 0) === $idCheckin
    && (int) valor("SELECT count(*) FROM tb_checkin_biometrico WHERE id_aluno = ?", [$elisa]) === 1, $r['texto']);
$r = post('digital/checkinBiometrico.php', assinado($uuid, $segredo2, 'atraso', gmdate('Y-m-d\TH:i:s', time() - 900) . '.000Z'));
verificar('check-in com horário fora da janela de 5 min: 401', $r['status'] === 401, $r['texto']);
$r = post('digital/listarCheckinsPendentes.php', [], $t2);
verificar('outra escola não vê os check-ins', ($r['json']['dados'] ?? null) === [], $r['texto']);
$r = post('digital/confirmarCheckin.php', ['id_checkin' => $idCheckin], $t2);
verificar('outra escola confirmando check-in: 404', $r['status'] === 404, $r['texto']);
$r = post('digital/confirmarCheckin.php', ['id_checkin' => $idCheckin], $t1);
verificar('confirmar check-in: 200', $r['status'] === 200, $r['texto']);

// A ocorrência do celular chega "agora": para não depender da hora em que
// o teste roda, Elisa passa para uma turma de dia inteiro, sem tolerância,
// e hoje e ontem viram dias letivos extras na escola 1.
$sala1t = (int) (post('user/addSala.php', ['nome_sala' => '1T', 'periodo_sala' => 'Integral', 'horario_inicio' => '00:00', 'horario_fim' => '23:59'], $t1)['json']['dados']['id_sala'] ?? 0);
sql("UPDATE tb_aluno SET id_sala = ? WHERE id_aluno = ?", [$sala1t, $elisa]);
post('escola/salvarConfiguracao.php', ['tolerancia_minutos' => 0], $t1);
post('escola/adicionarCalendario.php', ['data_inicio' => $ontem, 'data_fim' => $hoje, 'tipo' => 'aula_extra', 'descricao' => 'Dias de teste'], $t1);

$ocorrencia = assinado($uuid, $segredo2, 'falta') + ['motivo' => 'Consulta médica', 'observacao' => 'Levo atestado', 'responsavel_ciente' => true];
$r = post('ocorrencia/enviarOcorrencia.php', $ocorrencia);
verificar('ocorrência enviada pelo app: 201 pendente', $r['status'] === 201 && ($r['json']['dados']['status'] ?? '') === 'pendente', $r['texto']);
verificar('a ocorrência não vira falta no banco', (int) valor("SELECT count(*) FROM tb_falta WHERE id_aluno = ?", [$elisa]) === 0);
$r = post('ocorrencia/enviarOcorrencia.php', assinado($uuid, $segredo2, 'falta') + ['motivo' => 'De novo']);
verificar('segundo envio do mesmo tipo no dia: 409', $r['status'] === 409, $r['texto']);
$r = post('ocorrencia/enviarOcorrencia.php', assinado('aparelho-desconhecido', 'x', 'falta') + ['motivo' => 'x']);
verificar('aparelho não vinculado: 401', $r['status'] === 401, $r['texto']);
$r = post('ocorrencia/enviarOcorrencia.php', assinado($uuid, 'segredo-errado', 'atraso') + ['motivo' => 'x']);
verificar('assinatura forjada: 401', $r['status'] === 401 && str_contains($r['json']['mensagem'] ?? '', 'Assinatura'), $r['texto']);
$r = post('ocorrencia/listarPendentes.php', [], $t2);
verificar('outra escola não vê a fila', ($r['json']['dados']['total'] ?? -1) === 0, $r['texto']);
$r = post('ocorrencia/listarPendentes.php', [], $t1);
$idOcorrencia = (int) ($r['json']['dados']['ocorrencias'][0]['id_ocorrencia'] ?? 0);
verificar('coordenação vê a ocorrência na fila', $idOcorrencia > 0, $r['texto']);
$r = post('ocorrencia/revisarOcorrencia.php', ['id_ocorrencia' => $idOcorrencia, 'decisao' => 'aprovar', 'justificado' => true], $t1);
verificar('aprovar ocorrência de falta: 422 (faltas não são mais registradas)', $r['status'] === 422
    && (int) valor("SELECT count(*) FROM tb_falta WHERE id_aluno = ?", [$elisa]) === 0, $r['texto']);
$r = post('ocorrencia/revisarOcorrencia.php', ['id_ocorrencia' => $idOcorrencia, 'decisao' => 'rejeitar'], $t1);
verificar('a ocorrência de falta é rejeitada e fica no histórico', $r['status'] === 200
    && valor("SELECT status FROM tb_ocorrencia_pendente WHERE id_ocorrencia = ?", [$idOcorrencia]) === 'rejeitado', $r['texto']);
$r = post('ocorrencia/revisarOcorrencia.php', ['id_ocorrencia' => $idOcorrencia, 'decisao' => 'rejeitar'], $t1);
verificar('segunda decisão na mesma ocorrência: 409', $r['status'] === 409, $r['texto']);
// Atraso enviado ontem e aprovado hoje: é do dia do envio.
post('ocorrencia/enviarOcorrencia.php', assinado($uuid, $segredo2, 'atraso') + ['motivo' => 'Ônibus quebrou']);
$idOcorrenciaOntem = (int) valor("SELECT id_ocorrencia FROM tb_ocorrencia_pendente WHERE id_aluno = ? AND tipo = 'atraso' AND status = 'pendente'", [$elisa]);
sql("UPDATE tb_ocorrencia_pendente SET criado_em = criado_em - INTERVAL '1 day' WHERE id_ocorrencia = ?", [$idOcorrenciaOntem]);
$diaEnvio = valor("SELECT " . dia('criado_em') . "::text FROM tb_ocorrencia_pendente WHERE id_ocorrencia = ?", [$idOcorrenciaOntem]);
$r = post('ocorrencia/revisarOcorrencia.php', ['id_ocorrencia' => $idOcorrenciaOntem, 'decisao' => 'aprovar'], $t1);
$idAtrasoCriado = (int) ($r['json']['dados']['id_registro'] ?? 0);
verificar('aprovar atraso: 200 e entrada atrasada criada (origem: ocorrência)', $r['status'] === 200 && $idAtrasoCriado > 0
    && valor("SELECT origem FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoCriado]) === 'ocorrencia', $r['texto']);
verificar('o atraso é do dia do ENVIO, não do dia da aprovação, com o motivo do aluno',
    valor("SELECT " . dia('dta_atraso') . "::text || '|' || motivo_atraso FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoCriado]) === "$diaEnvio|Ônibus quebrou");
$idAtraso = (int) (post('user/marcarAtraso.php', ['id_aluno' => $elisa], $t1)['json']['dados']['id_atraso'] ?? 0);
post('ocorrencia/enviarOcorrencia.php', assinado($uuid, $segredo2, 'atraso') + ['motivo' => 'Ônibus atrasou']);
$idOcorrenciaAtraso = (int) valor("SELECT id_ocorrencia FROM tb_ocorrencia_pendente WHERE id_aluno = ? AND tipo = 'atraso' AND status = 'pendente'", [$elisa]);
$r = post('ocorrencia/revisarOcorrencia.php', ['id_ocorrencia' => $idOcorrenciaAtraso, 'decisao' => 'aprovar'], $t1);
verificar('aprovar atraso de um dia já lançado à mão não cria outro', $r['status'] === 200 && ($r['json']['dados']['ja_existia'] ?? null) === true
    && ($r['json']['dados']['id_registro'] ?? 0) === $idAtraso
    && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$elisa]) === 2, $r['texto']);
secao('Celular do aluno (fluxo anterior): desconectar pela coordenação');
$r = post('digital/revogarDispositivo.php', ['id_aluno' => $elisa], $t2);
verificar('outra escola desconectando o celular: 404', $r['status'] === 404, $r['texto']);
$r = post('digital/revogarDispositivo.php', ['id_aluno' => $elisa], $t1);
verificar('desconectar o celular: 200', $r['status'] === 200 && ($r['json']['dados']['quantidade'] ?? 0) === 1, $r['texto']);
$r = post('digital/checkinBiometrico.php', assinado($uuid, $segredo2, 'presenca'));
verificar('celular desconectado: 401', $r['status'] === 401, $r['texto']);

// ------------------------------------------------------------ demais telas
secao('Acompanhamento, biometria facial e relatório XML');
$r = post('acompanhamento/addAcompanhamento.php', ['id_aluno' => $ana, 'canal' => 'Ligação para responsável', 'observacao' => 'Família avisada'], $t2);
verificar('outra escola registrando acompanhamento: 404', $r['status'] === 404, $r['texto']);
$r = post('acompanhamento/addAcompanhamento.php', ['id_aluno' => $ana, 'canal' => 'Ligação para responsável', 'observacao' => 'Família avisada'], $t1);
verificar('registrar acompanhamento: 200', $r['status'] === 200, $r['texto']);
$r = post('acompanhamento/listarAcompanhamento.php', ['pagina' => 1], $t2);
verificar('outra escola não vê os acompanhamentos', ($r['json']['dados']['total_registros'] ?? -1) === 0, $r['texto']);
$r = post('acompanhamento/listarAcompanhamento.php', ['pagina' => 1], $t1);
verificar('escola 1 vê o próprio acompanhamento', ($r['json']['dados']['total_registros'] ?? -1) === 1, $r['texto']);
$embedding = array_map(fn($i) => sin($i + 1), range(0, 15));
$r = post('biometria/cadastrarBiometriaFacial.php', ['id_aluno' => $ana, 'embedding' => $embedding, 'modelo' => 'teste'], $t2);
verificar('outra escola cadastrando biometria facial: 404', $r['status'] === 404, $r['texto']);
$r = post('biometria/cadastrarBiometriaFacial.php', ['id_aluno' => $ana, 'embedding' => $embedding, 'modelo' => 'teste'], $t1);
verificar('cadastrar biometria facial: 200', $r['status'] === 200, $r['texto']);
$r = post('biometria/verificarBiometriaFacial.php', ['id_aluno' => $ana, 'embedding' => $embedding], $t1);
verificar('verificar com o mesmo vetor: corresponde', ($r['json']['dados']['correspondeu'] ?? null) === true, $r['texto']);
$r = post('biometria/statusBiometriaFacial.php', ['id_aluno' => $ana], $t2);
verificar('outra escola consultando biometria: 404', $r['status'] === 404, $r['texto']);
$r = post('relatorio/exportarXml.php', ['relatorio' => 'alunos'], $t1);
$xml = @simplexml_load_string($r['texto']);
verificar('relatório XML: documento válido', $xml !== false && str_starts_with($r['h']['content-type'] ?? '', 'application/xml'), [$r['status'], mb_substr($r['texto'], 0, 200)]);
verificar('relatório XML: só alunos da escola', $xml !== false && count($xml->itens->aluno) === 7 && !str_contains($r['texto'], 'Zeca'), $r['texto']);
verificar('relatório XML de alunos: entradas atrasadas e saídas, sem faltas', $xml !== false && isset($xml->itens->aluno[0]->entradas_atrasadas)
    && !str_contains($r['texto'], 'falta'), mb_substr($r['texto'], 0, 300));
$r = post('relatorio/exportarXml.php', ['relatorio' => 'registros'], $t1);
$xml = @simplexml_load_string($r['texto']);
verificar('relatório XML de registros: entradas atrasadas e saídas antecipadas', $xml !== false && count($xml->itens->registro) >= 5
    && str_contains($r['texto'], 'saida_antecipada') && str_contains($r['texto'], 'Tia Rosa'), mb_substr($r['texto'], 0, 300));
foreach (['alunos', 'registros', 'alertas', 'acompanhamentos'] as $tipoRelatorio) {
    $r = post('relatorio/exportarXml.php', ['relatorio' => $tipoRelatorio], $t2);
    verificar("relatório XML de $tipoRelatorio pela escola 2: nada da escola 1", $r['status'] === 200
        && @simplexml_load_string($r['texto']) !== false && preg_match('/(Ana|Bruno|Carla|Diego|Elisa|Fabio|Gabi) Teste/', $r['texto']) === 0,
        [$r['status'], mb_substr($r['texto'], 0, 200)]);
}

// ------------------------------------------------------------ conta
// No fim de propósito: aqui sessões são encerradas e a senha da
// coordenação 1 muda - os tokens $t1/$t2 usados acima deixam de valer.
secao('Conta: dispositivos conectados, perfil, preferências e suporte');
$sidDe = fn(string $token) => json_decode(base64_decode(strtr(explode('.', $token . '..')[1], '-_', '+/')), true)['sid'] ?? null;
$uaChrome = 'User-Agent: Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
$entrar = fn(string $email, string $senha, array $extra = [], array $cabecalhos = []) =>
    post('user/selectCoord.php', ['email' => $email, 'senha' => $senha] + $extra, null, $cabecalhos);
$verdadeiro = fn($valor) => in_array($valor, [true, 't', 'true', 1, '1'], true);

verificar('login comum já vem com sessão no token', $sidDe($t1) !== null && (int) valor("SELECT count(*) FROM tb_sessao WHERE id_sessao = ?", [$sidDe($t1)]) === 1);
$r = $entrar('coord1@escola.test', 'Senha@123', ['lembrar' => true], [$uaChrome]);
$tLembrar = $r['json']['dados']['token'] ?? '';
$validade = ($r['json']['dados']['expira_em'] ?? 0) - time();
verificar('"Lembrar de mim": sessão de 30 dias', $validade > 29 * 86400 && $validade <= 30 * 86400, $r['texto']);
$linha = sql("SELECT cliente, dispositivo, lembrar FROM tb_sessao WHERE id_sessao = ?", [$sidDe($tLembrar)])[0] ?? [];
verificar('a sessão guarda o nome do aparelho e o "lembrar"', ($linha['dispositivo'] ?? '') === 'Chrome no Windows' && $verdadeiro($linha['lembrar'] ?? null) && ($linha['cliente'] ?? '') === 'site', $linha);
$r = $entrar('coord1@escola.test', 'Senha@123', ['cliente' => 'app']);
$tAppTurno = $r['json']['dados']['token'] ?? '';
$validade = ($r['json']['dados']['expira_em'] ?? 0) - time();
verificar('app sem "manter conectado": 12 horas', $validade > 11 * 3600 && $validade <= 12 * 3600, $r['texto']);
$r = post('conta/renovarSessao.php', [], $tAppTurno);
verificar('sessão sem "manter conectado" não renova: 409', $r['status'] === 409, $r['texto']);
$r = $entrar('coord1@escola.test', 'Senha@123', ['cliente' => 'app', 'lembrar' => true]);
$tApp = $r['json']['dados']['token'] ?? '';
$validade = ($r['json']['dados']['expira_em'] ?? 0) - time();
verificar('app com "manter conectado neste tablet": 30 dias', $validade > 29 * 86400 && $validade <= 30 * 86400, $r['texto']);
verificar('sessão do app identificada como app', valor("SELECT dispositivo FROM tb_sessao WHERE id_sessao = ?", [$sidDe($tApp)]) === 'App BioFrequência (Android)');
sql("UPDATE tb_sessao SET expira_em = NOW() + INTERVAL '2 days' WHERE id_sessao = ?", [$sidDe($tApp)]);
$r = post('conta/renovarSessao.php', [], $tApp);
$tAppRenovado = $r['json']['dados']['token'] ?? '';
verificar('o tablet renova a sessão: token novo da MESMA sessão, mais 30 dias', $r['status'] === 200
    && $sidDe($tAppRenovado) === $sidDe($tApp) && (($r['json']['dados']['expira_em'] ?? 0) - time()) > 29 * 86400
    && $verdadeiro(valor("SELECT expira_em > NOW() + INTERVAL '29 days' FROM tb_sessao WHERE id_sessao = ?", [$sidDe($tApp)]))
    && post('biometria/alunos.php', [], $tAppRenovado)['status'] === 200, $r['texto']);
$tApp = $tAppRenovado;

$r = post('conta/sessoes.php', [], $tLembrar);
$lista = $r['json']['dados'] ?? [];
$ids = array_column($lista, 'id_sessao');
verificar('dispositivos conectados: lista as sessões da conta', $r['status'] === 200 && in_array($sidDe($t1), $ids, true) && in_array($sidDe($tApp), $ids, true), $r['texto']);
verificar('dispositivos conectados: marca este aparelho', array_column(array_filter($lista, fn($s) => $s['atual']), 'id_sessao') === [$sidDe($tLembrar)], $lista);
verificar('dispositivos conectados: nenhuma sessão de outra conta', !in_array($sidDe($t2), $ids, true));
$r = post('conta/encerrarSessao.php', ['id_sessao' => $sidDe($t2)], $tLembrar);
verificar('desconectar aparelho de outra conta: 404', $r['status'] === 404, $r['texto']);
verificar('...e a sessão da outra conta continua valendo', post('user/listarSalas.php', [], $t2)['status'] === 200);
$r = post('conta/encerrarSessao.php', ['id_sessao' => 'nao-e-um-id'], $tLembrar);
verificar('desconectar com id malformado: 422', $r['status'] === 422, $r['texto']);
$r = post('conta/encerrarSessao.php', ['id_sessao' => $sidDe($tApp)], $tLembrar);
verificar('desconectar o tablet: 200', $r['status'] === 200 && ($r['json']['dados']['era_este'] ?? null) === false, $r['texto']);
$r = post('biometria/alunos.php', [], $tApp);
verificar('token do tablet desconectado: 401 "Sessão encerrada"', $r['status'] === 401 && str_contains($r['json']['mensagem'] ?? '', 'encerrada'), $r['texto']);
verificar('tablet desconectado não consegue renovar: 401', post('conta/renovarSessao.php', [], $tApp)['status'] === 401);
$r = post('conta/encerrarSessao.php', ['outras' => true], $tLembrar);
verificar('desconectar todos os outros: 200', $r['status'] === 200 && ($r['json']['dados']['encerradas'] ?? 0) >= 1, $r['texto']);
verificar('...o login anterior caiu', post('user/listarSalas.php', [], $t1)['status'] === 401);
verificar('...e este aparelho continua conectado', post('user/listarSalas.php', [], $tLembrar)['status'] === 200);
$semSessao = jwtHs256(['iss' => 'biofrequencia-api', 'iat' => time(), 'exp' => time() + 600, 'sub' => $idCoord1], $jwtSecret);
verificar('token antigo, sem sessão, vale até vencer', post('user/listarSalas.php', [], $semSessao)['status'] === 200);
$r = post('conta/sair.php', [], $tLembrar);
verificar('sair: 200 e o token deixa de valer na hora', $r['status'] === 200 && post('user/listarSalas.php', [], $tLembrar)['status'] === 401, $r['texto']);
verificar('sair: some de dispositivos conectados', $verdadeiro(valor("SELECT encerrada_em IS NOT NULL FROM tb_sessao WHERE id_sessao = ?", [$sidDe($tLembrar)])));

$tConta = $entrar('coord1@escola.test', 'Senha@123')['json']['dados']['token'] ?? '';
$r = post('conta/perfil.php', [], $tConta);
verificar('perfil: dados da conta', ($r['json']['dados']['email_coordenacao'] ?? '') === 'coord1@escola.test' && isset($r['json']['dados']['nome_escola']), $r['texto']);
$perfil = ['nome_coordenacao' => 'Coordenação Central', 'email_coordenacao' => 'coord1@escola.test'];
$r = post('conta/atualizarPerfil.php', $perfil, $tConta);
verificar('perfil: o nome muda sem pedir senha', $r['status'] === 200 && ($r['json']['dados']['escola_do_catalogo'] ?? null) === true
    && valor("SELECT nome_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]) === 'Coordenação Central', $r['texto']);
$r = post('conta/atualizarPerfil.php', ['nome_escola' => 'Escola Estadual Central'] + $perfil, $tConta);
verificar('perfil: o nome de uma escola do catálogo é o oficial e não muda: 409', $r['status'] === 409
    && valor("SELECT nome_escola FROM tb_escola WHERE id_escola = 1") === 'E.E. Maria Nilde Mascellani', $r['texto']);
$tSeis = $entrar('coord6@escola.test', 'Senha@123')['json']['dados']['token'] ?? '';
$r = post('conta/atualizarPerfil.php', ['nome_coordenacao' => 'Coordenação Seis', 'email_coordenacao' => 'coord6@escola.test', 'nome_escola' => 'EMEF Seis'], $tSeis);
verificar('perfil: a gestão de escola fora do catálogo muda o nome da escola', $r['status'] === 200 && ($r['json']['dados']['nome_escola'] ?? '') === 'EMEF Seis', $r['texto']);
$r = post('conta/atualizarPerfil.php', ['email_coordenacao' => 'nova@escola.test'] + $perfil, $tConta);
verificar('perfil: trocar o e-mail sem a senha: 403', $r['status'] === 403, $r['texto']);
$r = post('conta/atualizarPerfil.php', ['email_coordenacao' => 'nova@escola.test', 'senha_atual' => 'errada'] + $perfil, $tConta);
verificar('perfil: trocar o e-mail com a senha errada: 403', $r['status'] === 403, $r['texto']);
$r = post('conta/atualizarPerfil.php', ['email_coordenacao' => 'COORD2@escola.test', 'senha_atual' => 'Senha@123'] + $perfil, $tConta);
verificar('perfil: e-mail de outra conta: 409', $r['status'] === 409, $r['texto']);
sql("UPDATE tb_verificacao_email SET criado_em = criado_em - INTERVAL '2 minutes' WHERE id_coordenacao = ?", [$idCoord1]);
$r = post('conta/atualizarPerfil.php', ['email_coordenacao' => ' Nova@Escola.test ', 'senha_atual' => 'Senha@123'] + $perfil, $tConta);
verificar('perfil: trocar o e-mail manda o link para o endereço novo; o login continua o atual até confirmar', $r['status'] === 200
    && ($r['json']['dados']['email_pendente'] ?? '') === 'nova@escola.test' && codigoDoLink('nova@escola.test') !== ''
    && valor("SELECT email_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]) === 'coord1@escola.test', $r['texto']);
verificar('...o e-mail novo ainda não entra', $entrar('nova@escola.test', 'Senha@123')['status'] === 401);
$r = post('conta/confirmarEmail.php', ['codigo' => codigoDoLink('nova@escola.test')]);
verificar('perfil: o link confirma a troca, gravada em minúsculas', $r['status'] === 200 && ($r['json']['dados']['finalidade'] ?? '') === 'troca_email'
    && valor("SELECT email_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]) === 'nova@escola.test', $r['texto']);
verificar('...e o login passa a ser pelo e-mail novo', $entrar('nova@escola.test', 'Senha@123')['status'] === 200);
// Antes da migração 009, trocar o próprio e-mail para um de ADMIN_EMAILS
// sem conta (equipe2) dava acesso à área da equipe na hora.
sql("UPDATE tb_verificacao_email SET criado_em = criado_em - INTERVAL '2 minutes' WHERE id_coordenacao = ?", [$idCoord1]);
$r = post('conta/atualizarPerfil.php', ['nome_coordenacao' => 'Coordenação Central', 'email_coordenacao' => 'equipe2@escola.test', 'senha_atual' => 'Senha@123'], $tConta);
verificar('trocar o e-mail para um da equipe do sistema: sai só o link, e a conta não vira equipe', $r['status'] === 200
    && post('admin/resumo.php', [], $tConta)['status'] === 404 && $entrar('equipe2@escola.test', 'Senha@123')['status'] === 401, $r['texto']);
$r = post('conta/atualizarPerfil.php', ['nome_escola' => str_repeat('x', 151)] + $perfil, $tConta);
verificar('perfil: nome de escola longo demais: 422', $r['status'] === 422, $r['texto']);

$tOutroAparelho = $entrar('nova@escola.test', 'Senha@123')['json']['dados']['token'] ?? '';
$r = post('conta/alterarSenha.php', ['senha_atual' => 'errada', 'senha_nova' => 'NovaSenha@1'], $tConta);
verificar('senha: atual errada: 403 (sem derrubar a sessão)', $r['status'] === 403 && post('user/listarSalas.php', [], $tConta)['status'] === 200, $r['texto']);
$r = post('conta/alterarSenha.php', ['senha_atual' => 'Senha@123', 'senha_nova' => '123'], $tConta);
verificar('senha: nova fraca: 422 com o que falta (tamanho, maiúscula, minúscula e especial)', $r['status'] === 422
    && count($r['json']['dados']['requisitos_senha'] ?? []) === 4, $r['texto']);
// O e-mail da conta já é o novo (nova@escola.test): o perfil vai com ele.
$perfilAtual = ['email_coordenacao' => 'nova@escola.test'] + $perfil;
$r = post('conta/atualizarPerfil.php', ['cargo' => 'vice_direcao'] + $perfilAtual, $tConta);
verificar('perfil: a pessoa informa o próprio cargo', $r['status'] === 200 && ($r['json']['dados']['cargo'] ?? '') === 'vice_direcao', $r['texto']);
$r = post('conta/atualizarPerfil.php', ['cargo' => 'reitor'] + $perfilAtual, $tConta);
verificar('perfil: cargo fora da lista: 422', $r['status'] === 422, $r['texto']);
$r = post('conta/atualizarPerfil.php', $perfilAtual, $tConta);
verificar('perfil: sem mandar o cargo, ele continua o mesmo', ($r['json']['dados']['cargo'] ?? '') === 'vice_direcao', $r['texto']);
$r = post('conta/alterarSenha.php', ['senha_atual' => 'Senha@123', 'senha_nova' => 'Senha@123'], $tConta);
verificar('senha: igual à atual: 422', $r['status'] === 422, $r['texto']);
$r = post('conta/alterarSenha.php', ['senha_atual' => 'Senha@123', 'senha_nova' => 'NovaSenha@1'], $tConta);
verificar('senha: trocada, desconectando os outros aparelhos', $r['status'] === 200 && ($r['json']['dados']['sessoes_encerradas'] ?? 0) >= 1, $r['texto']);
verificar('...o outro aparelho caiu', post('user/listarSalas.php', [], $tOutroAparelho)['status'] === 401);
verificar('...este continua conectado', post('user/listarSalas.php', [], $tConta)['status'] === 200);
verificar('...a senha antiga não entra mais', $entrar('nova@escola.test', 'Senha@123')['status'] === 401);
verificar('...a nova entra', $entrar('nova@escola.test', 'NovaSenha@1')['status'] === 200);

$tCoord2 = $entrar('coord2@escola.test', 'Senha@123')['json']['dados']['token'] ?? '';
$r = post('conta/preferencias.php', [], $tConta);
verificar('preferências: padrão para quem nunca salvou', ($r['json']['dados'] ?? null) === ['tema' => 'sistema', 'sons_ativos' => true, 'volume_sons' => 70,
    'som_confirmacao' => true, 'som_notificacao' => true, 'som_erro' => true], $r['texto']);
$r = post('conta/salvarPreferencias.php', ['tema' => 'escuro', 'volume_sons' => 30, 'som_erro' => false], $tConta);
verificar('preferências: salvar só o que mudou', $r['status'] === 200 && ($r['json']['dados']['tema'] ?? '') === 'escuro' && ($r['json']['dados']['sons_ativos'] ?? null) === true, $r['texto']);
$r = post('conta/preferencias.php', [], $tConta);
verificar('preferências: ficam salvas na conta', ($r['json']['dados']['volume_sons'] ?? null) === 30 && ($r['json']['dados']['som_erro'] ?? null) === false, $r['texto']);
$r = post('conta/salvarPreferencias.php', ['sons_ativos' => false], $tConta);
verificar('preferências: segunda gravação atualiza a mesma linha', $r['status'] === 200 && ($r['json']['dados']['tema'] ?? '') === 'escuro'
    && (int) valor("SELECT count(*) FROM tb_preferencia_coordenacao WHERE id_coordenacao = ?", [$idCoord1]) === 1, $r['texto']);
$r = post('conta/salvarPreferencias.php', ['volume_sons' => 150], $tConta);
verificar('preferências: volume fora da faixa: 422', $r['status'] === 422, $r['texto']);
verificar('preferências: outra conta não é afetada', (post('conta/preferencias.php', [], $tCoord2)['json']['dados']['tema'] ?? '') === 'sistema');

$chamado = ['categoria' => 'biometria', 'assunto' => 'Rosto não reconhecido', 'mensagem' => 'O tablet não acha o rosto de nenhum aluno.'];
$r = post('suporte/abrirChamado.php', ['categoria' => 'outra'] + $chamado, $tConta);
verificar('chamado: categoria inválida: 422', $r['status'] === 422, $r['texto']);
$r = post('suporte/abrirChamado.php', $chamado, $tConta);
verificar('chamado: aberto (201, status "aberto")', $r['status'] === 201 && ($r['json']['dados']['status'] ?? '') === 'aberto', $r['texto']);
$idChamado = (int) ($r['json']['dados']['id_chamado'] ?? 0);
sql("UPDATE tb_chamado_suporte SET status = 'respondido', resposta = 'Atualize o app para a versão 2.0.1.', respondido_em = NOW() WHERE id_chamado = ?", [$idChamado]);
$r = post('suporte/listarChamados.php', [], $tConta);
verificar('chamados: a coordenação vê a resposta da equipe', ($r['json']['dados'][0]['resposta'] ?? '') === 'Atualize o app para a versão 2.0.1.', $r['texto']);
verificar('chamados: outra conta não vê', (post('suporte/listarChamados.php', [], $tCoord2)['json']['dados'] ?? null) === []);
for ($i = 0; $i < 9; $i++) {
    sql("INSERT INTO tb_chamado_suporte (id_coordenacao, categoria, assunto, mensagem) VALUES (?, 'duvida', 'Teste', 'Mensagem de teste')", [$idCoord1]);
}
$r = post('suporte/abrirChamado.php', $chamado, $tConta);
verificar('chamados: limite de 10 por dia: 429', $r['status'] === 429, $r['texto']);

// ------------------------------------------------------------ senhas
secao('Senhas: Argon2id, limite de tentativas e senha nova pelo e-mail');
// Cada bloco simula uma rede (o IP vem do X-Forwarded-For, como atrás do
// balanceador do Render): os erros daqui não esbarram no resto da suíte.
$redeA = 'X-Forwarded-For: 198.51.100.7';
$redeB = 'X-Forwarded-For: 198.51.100.8';
$redeC = 'X-Forwarded-For: 198.51.100.9';
$tentar = fn(string $email, string $senha, string $rede) => post('user/selectCoord.php', ['email' => $email, 'senha' => $senha], null, [$rede]);
$hashDe = fn(string $email) => (string) valor("SELECT senha_coordenacao FROM tb_coordenacao WHERE email_coordenacao = ?", [$email]);

verificar('senha de conta nova guardada em Argon2id', str_starts_with($hashDe('coord2@escola.test'), '$argon2id$'));
sql("UPDATE tb_coordenacao SET senha_coordenacao = ? WHERE email_coordenacao = 'coord2@escola.test'", [password_hash('Senha@123', PASSWORD_BCRYPT)]);
$r = $tentar('coord2@escola.test', 'Senha@123', $redeA);
verificar('hash bcrypt antigo: entra e o hash vira Argon2id', $r['status'] === 200 && str_starts_with($hashDe('coord2@escola.test'), '$argon2id$'), $r['texto']);

for ($i = 0; $i < 4; $i++) {
    $tentar('nova@escola.test', 'errada', $redeA);
}
verificar('4 erros e a senha certa: entra (e os erros são zerados)', $tentar('nova@escola.test', 'NovaSenha@1', $redeA)['status'] === 200);
for ($i = 0; $i < 5; $i++) {
    $tentar('nova@escola.test', 'errada', $redeA);
}
$r = $tentar('nova@escola.test', 'NovaSenha@1', $redeA);
verificar('5 erros em seguida: até a senha certa espera (429), com o tempo no Retry-After', $r['status'] === 429
    && str_contains($r['json']['mensagem'] ?? '', 'espere') && ($r['json']['dados']['espera_segundos'] ?? 0) > 800
    && (int) ($r['h']['retry-after'] ?? 0) === ($r['json']['dados']['espera_segundos'] ?? -1), $r['texto']);
verificar('o bloqueio é do e-mail: de outra rede também espera', $tentar('nova@escola.test', 'NovaSenha@1', $redeB)['status'] === 429);
verificar('outro e-mail na mesma rede entra normalmente', $tentar('coord2@escola.test', 'Senha@123', $redeA)['status'] === 200);
verificar('o banco guarda só hashes: nem o e-mail nem o IP em texto', (int) valor("SELECT count(*) FROM tb_tentativa_login") >= 5
    && (int) valor("SELECT count(*) FROM tb_tentativa_login WHERE chave_email LIKE '%@%' OR chave_rede LIKE '%.%'") === 0);
for ($i = 0; $i < 20; $i++) {
    $tentar("robo$i@escola.test", 'Qualquer@1', $redeC);
}
verificar('20 erros da mesma rede: a rede espera, até com conta e senha certas', $tentar('coord2@escola.test', 'Senha@123', $redeC)['status'] === 429);
verificar('...e as outras redes seguem entrando', $tentar('coord2@escola.test', 'Senha@123', $redeB)['status'] === 200);
sql("DELETE FROM tb_tentativa_login");

// "Esqueci minha senha". Os links mais antigos da conta saem da janela de
// 24 horas, para o limite de envios (5 por dia) não atrapalhar o teste.
sql("UPDATE tb_verificacao_email SET criado_em = criado_em - INTERVAL '2 days' WHERE id_coordenacao = ?", [$idCoord1]);
$antes = count(emailsPara('nova@escola.test'));
$tNova = $tentar('nova@escola.test', 'NovaSenha@1', $redeB)['json']['dados']['token'] ?? '';
$r = post('conta/esqueciSenha.php', ['email' => 'Nova@Escola.test']);
$emailsSenha = array_slice(emailsPara('nova@escola.test'), $antes);
verificar('esqueci a senha: resposta genérica e o link sai por e-mail, valendo 1 hora', $r['status'] === 200 && count($emailsSenha) === 1
    && str_contains((string) ($emailsSenha[0]['texto'] ?? ''), "$siteUrl/redefinir-senha?codigo=") && str_contains((string) ($emailsSenha[0]['texto'] ?? ''), '1 hora'), $r['texto']);
$semConta = post('conta/esqueciSenha.php', ['email' => 'ninguem@escola.test']);
verificar('e-mail sem conta: a mesma resposta, e nenhum e-mail sai', $semConta['status'] === 200
    && ($semConta['json']['mensagem'] ?? '') === ($r['json']['mensagem'] ?? '-') && emailsPara('ninguem@escola.test') === []);
$r = post('conta/esqueciSenha.php', ['email' => 'nova@escola.test']);
verificar('pedir de novo em menos de um minuto: mesma resposta, sem outro e-mail', $r['status'] === 200 && count(emailsPara('nova@escola.test')) === $antes + 1);
$r = post('conta/esqueciSenha.php', ['email' => 'sem-arroba']);
verificar('e-mail inválido: 422', $r['status'] === 422, $r['texto']);
$codigoSenha = codigoDaSenhaNova('nova@escola.test');
verificar('o banco guarda só o hash do código, para 1 hora', valor("SELECT finalidade FROM tb_verificacao_email WHERE token_hash = ?", [hash('sha256', $codigoSenha)]) === 'redefinir_senha'
    && (int) valor("SELECT EXTRACT(EPOCH FROM (expira_em - criado_em))::int FROM tb_verificacao_email WHERE token_hash = ?", [hash('sha256', $codigoSenha)]) === 3600);
$r = post('conta/confirmarEmail.php', ['codigo' => $codigoSenha]);
verificar('o link de senha nova não serve para confirmar e-mail: 404', $r['status'] === 404, $r['texto']);
$r = post('conta/redefinirSenha.php', ['codigo' => $codigoSenha, 'senha_nova' => 'fraca']);
verificar('senha nova fraca: 422 com a lista do que falta, e o link continua valendo', $r['status'] === 422
    && count($r['json']['dados']['requisitos_senha'] ?? []) >= 3
    && valor("SELECT usado_em FROM tb_verificacao_email WHERE token_hash = ?", [hash('sha256', $codigoSenha)]) === null, $r['texto']);
$r = post('conta/redefinirSenha.php', ['codigo' => $codigoSenha, 'senha_nova' => 'Recuperada#2026']);
verificar('senha nova criada, desconectando todos os aparelhos', $r['status'] === 200 && ($r['json']['dados']['sessoes_encerradas'] ?? 0) >= 1, $r['texto']);
verificar('...a sessão aberta antes caiu', post('user/listarSalas.php', [], $tNova)['status'] === 401);
verificar('...a senha antiga não entra mais', $tentar('nova@escola.test', 'NovaSenha@1', $redeB)['status'] === 401);
verificar('...a nova entra, guardada em Argon2id', $tentar('nova@escola.test', 'Recuperada#2026', $redeB)['status'] === 200
    && str_starts_with($hashDe('nova@escola.test'), '$argon2id$'));
$r = post('conta/redefinirSenha.php', ['codigo' => $codigoSenha, 'senha_nova' => 'Outra#Senha99']);
verificar('o mesmo link de novo: 410', $r['status'] === 410, $r['texto']);
$r = post('conta/redefinirSenha.php', ['codigo' => str_repeat('a', 64), 'senha_nova' => 'Outra#Senha99']);
verificar('código que não existe: 404', $r['status'] === 404, $r['texto']);
sql("UPDATE tb_verificacao_email SET criado_em = criado_em - INTERVAL '2 minutes' WHERE id_coordenacao = ?", [$idCoord1]);
post('conta/esqueciSenha.php', ['email' => 'nova@escola.test']);
$codigoVencido = codigoDaSenhaNova('nova@escola.test');
sql("UPDATE tb_verificacao_email SET expira_em = NOW() - INTERVAL '1 minute' WHERE token_hash = ?", [hash('sha256', $codigoVencido)]);
$r = post('conta/redefinirSenha.php', ['codigo' => $codigoVencido, 'senha_nova' => 'Outra#Senha99']);
verificar('link vencido: 410', $codigoVencido !== $codigoSenha && $r['status'] === 410, $r['texto']);

// ------------------------------------------------------------ importação por planilha
secao('Importação de turmas e alunos por planilha');

/** Um .xlsx de verdade, gerado aqui: ['Turmas' => [[cabeçalho], [linha], ...], 'Alunos' => [...]]. */
function planilhaDeTeste(array $abas, string $extensao = 'xlsx'): string {
    $planilha = new \PhpOffice\PhpSpreadsheet\Spreadsheet();
    $planilha->removeSheetByIndex(0);
    foreach ($abas as $nome => $linhas) {
        $aba = $planilha->createSheet();
        $aba->setTitle($nome);
        foreach ($linhas as $i => $linha) {
            foreach (array_values($linha) as $j => $valor) {
                if ($valor !== null) $aba->setCellValue([$j + 1, $i + 1], $valor);
            }
        }
    }
    $arquivo = tempnam(sys_get_temp_dir(), 'imp') . '.' . $extensao;
    \PhpOffice\PhpSpreadsheet\IOFactory::createWriter($planilha, ucfirst($extensao))->save($arquivo);
    return $arquivo;
}

/** POST multipart com o arquivo no campo "arquivo" (e outros campos, como o hash). */
function enviarPlanilha(string $caminho, ?string $arquivoLocal, ?string $token, array $campos = [], ?string $nome = null): array {
    global $api;
    $ch = curl_init($api . '/' . $caminho);
    $corpo = $campos;
    if ($arquivoLocal !== null) {
        $corpo['arquivo'] = new CURLFile($arquivoLocal, 'application/octet-stream', $nome ?? basename($arquivoLocal));
    }
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $corpo,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 60,
        CURLOPT_HTTPHEADER => $token !== null ? ['Authorization: Bearer ' . $token] : [],
    ]);
    $texto = (string) curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $tipo = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return ['status' => $status, 'tipo' => $tipo, 'texto' => $texto, 'json' => json_decode($texto, true)];
}

$tImporta = post('user/selectCoord.php', ['email' => 'coord3@escola.test', 'senha' => 'Senha@123'])['json']['dados']['token'] ?? '';
verificar('importação: a gestão da Helen entra para importar', $tImporta !== '');

$r = enviarPlanilha('importacao/modelo.php', null, $tImporta);
$modelo = tempnam(sys_get_temp_dir(), 'modelo') . '.xlsx';
file_put_contents($modelo, $r['texto']);
$abasDoModelo = [];
$cabecalhoAlunos = [];
$instrucoes = '';
try {
    $lido = \PhpOffice\PhpSpreadsheet\IOFactory::load($modelo);
    $abasDoModelo = $lido->getSheetNames();
    $cabecalhoAlunos = $lido->getSheetByName('Alunos')->rangeToArray('A1:J1')[0];
    $instrucoes = implode("\n", array_column($lido->getSheetByName('Instruções')->toArray(), 0));
} catch (Throwable $erro) {
    $instrucoes = $erro->getMessage();
}
verificar('importação: o modelo é um .xlsx com Instruções, Turmas, Alunos e as listas', $r['status'] === 200
    && str_contains($r['tipo'], 'spreadsheetml') && $abasDoModelo === ['Instruções', 'Turmas', 'Alunos', 'Listas'], $r['status'] . ' ' . json_encode($abasDoModelo));
verificar('importação: o modelo tem as colunas do aluno e do responsável', $cabecalhoAlunos === [
    'Nome completo', 'Turma', 'Data de nascimento', 'Gênero', 'Responsável', 'CPF do responsável',
    'Telefone do responsável', 'E-mail do responsável', 'Parentesco', 'Avisar por',
], json_encode($cabecalhoAlunos));
verificar('importação: o modelo lista as turmas que a escola já tem', str_contains($instrucoes, '3º A') && str_contains($instrucoes, '3º N'), $instrucoes);
verificar('importação: o modelo pede login', enviarPlanilha('importacao/modelo.php', null, null)['status'] === 401);

$r = enviarPlanilha('importacao/previa.php', null, $tImporta);
verificar('importação: sem arquivo: 422', $r['status'] === 422, $r['texto']);
$texto = tempnam(sys_get_temp_dir(), 'txt');
file_put_contents($texto, "não é planilha");
$r = enviarPlanilha('importacao/previa.php', $texto, $tImporta, [], 'alunos.txt');
verificar('importação: extensão que não é de planilha: 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', '.xlsx'), $r['texto']);
$r = enviarPlanilha('importacao/previa.php', $texto, $tImporta, [], 'alunos.xlsx');
verificar('importação: .xlsx falso (texto renomeado): 422', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'de verdade'), $r['texto']);
$semColunas = planilhaDeTeste(['Alunos' => [['Aluno', 'Classe'], ['Ana', '3º A']]]);
$r = enviarPlanilha('importacao/previa.php', $semColunas, $tImporta);
verificar('importação: aba Alunos sem as colunas obrigatórias diz quais faltam (só a turma: nascimento e gênero são opcionais)', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', 'Turma') && !str_contains($r['json']['mensagem'] ?? '', 'Data de nascimento'), $r['texto']);

$cabecalhoTurmas = ['Turma', 'Período', 'Início da aula', 'Fim da aula'];
$cabecalhoDeAlunos = ['Nome completo', 'Turma', 'Data de nascimento', 'Gênero', 'Responsável', 'CPF do responsável', 'Telefone do responsável', 'E-mail do responsável', 'Parentesco', 'Avisar por'];
$importacao = planilhaDeTeste([
    'Turmas' => [
        $cabecalhoTurmas,
        ['3º a', 'Matutino', null, null],          // já existe (3º A)
        ['4º A', 'manhã', '07:10', '12:30'],       // nova, com horário
        ['4º B', 'Tarde', null, null],             // erro: turma nova sem o horário da aula
        ['4º C', 'Madrugada', null, null],         // erro: período
    ],
    'Alunos' => [
        $cabecalhoDeAlunos,
        ['Paula Planilha', '4º A', 41640, 'F', 'Rosa Planilha', '529.982.247-25', '(11) 97777-1111', 'rosa@familia.test', 'Mãe', 'Ambos'],
        ['Pedro Planilha', '4º A', '15/06/2013', 'masculino', 'Rosa Planilha', '52998224725', '11977771111', null, 'Mãe', null],
        ['Quênia Planilha', '3º A', '01/02/2014', 'Feminino', null, null, null, null, null, null],
        ['Tina Três', '3º A', '10/05/2010', 'F', null, null, null, null, null, null],   // já cadastrada (mesmo nome e nascimento)
        ['Rui Planilha', '4º C', '01/02/2014', 'M', null, null, null, null, null, null],     // erro: turma com erro
        ['Sara Planilha', '1T', '01/02/2014', 'F', null, null, null, null, null, null],      // erro: 1T é de outra escola
        ['Ursula Planilha', '4º B', '31/02/2014', 'F', null, null, null, null, null, null],  // erro: data
    ],
]);
$r = enviarPlanilha('importacao/previa.php', $importacao, $tImporta);
$previa = $r['json']['dados'] ?? [];
$situacoes = array_map(fn($l) => $l['linha'] . ':' . $l['situacao'], $previa['alunos'] ?? []);
verificar('importação: prévia das turmas (existente sem horário fica como está, nova, nova sem horário e período desconhecido)', $r['status'] === 200
    && array_map(fn($l) => $l['situacao'], $previa['turmas'] ?? []) === ['existente', 'nova', 'erro', 'erro']
    && str_contains(implode(' ', $previa['turmas'][2]['erros'] ?? []), 'falta o início da aula'), $r['texto']);
verificar('importação: com linhas com erro a prévia avisa que nada será importado', ($previa['pode_importar'] ?? null) === false
    && str_contains((string) ($r['json']['mensagem'] ?? ''), '5 linhas com erro'), $r['texto']);
verificar('importação: prévia dos alunos', $situacoes[0] === '2:novo' && $situacoes[1] === '3:novo' && $situacoes[2] === '4:novo'
    && $situacoes[3] === '5:existente' && $situacoes[4] === '6:erro' && $situacoes[5] === '7:erro' && $situacoes[6] === '8:erro', json_encode($situacoes));
verificar('importação: turma de outra escola não serve', str_contains(implode(' ', $previa['alunos'][5]['erros'] ?? []), 'não existe na escola'), json_encode($previa['alunos'][5] ?? null));
verificar('importação: irmãos com o mesmo CPF: um responsável novo, vinculado aos dois', ($previa['alunos'][0]['responsavel']['situacao'] ?? '') === 'novo'
    && ($previa['alunos'][1]['responsavel']['situacao'] ?? '') === 'mesmo' && ($previa['resumo']['responsaveis_novos'] ?? 0) === 1);
verificar('importação: a prévia não grava nada', (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno ILIKE '% Planilha'") === 0
    && (int) valor("SELECT COUNT(*) FROM tb_sala WHERE nome_sala IN ('4º A', '4º B')") === 0);
$hash = $previa['arquivo']['hash'] ?? '';

$r = enviarPlanilha('importacao/confirmar.php', $importacao, $tImporta, ['hash' => str_repeat('0', 64)]);
verificar('importação: confirmar com outro arquivo que não o da prévia: 409', $r['status'] === 409, $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $importacao, $tImporta, ['hash' => $hash]);
verificar('importação: com linha com erro, a confirmação recusa e nada entra (422)', $r['status'] === 422
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'nada foi importado')
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno ILIKE '% Planilha'") === 0
    && (int) valor("SELECT COUNT(*) FROM tb_sala WHERE nome_sala IN ('4º A', '4º B')") === 0, $r['texto']);
// A mesma planilha, corrigida: 4º B com o horário, sem a 4º C, sem a turma de outra escola e com a data certa.
$importacaoCorrigida = planilhaDeTeste([
    'Turmas' => [
        $cabecalhoTurmas,
        ['3º a', 'Matutino', null, null],
        ['4º A', 'manhã', '07:10', '12:30'],
        ['4º B', 'Tarde', '13:00', '18:20'],
    ],
    'Alunos' => [
        $cabecalhoDeAlunos,
        ['Paula Planilha', '4º A', 41640, 'F', 'Rosa Planilha', '529.982.247-25', '(11) 97777-1111', 'rosa@familia.test', 'Mãe', 'Ambos'],
        ['Pedro Planilha', '4º A', '15/06/2013', 'masculino', 'Rosa Planilha', '52998224725', '11977771111', null, 'Mãe', null],
        ['Quênia Planilha', '3º A', '01/02/2014', 'Feminino', null, null, null, null, null, null],
        ['Tina Três', '3º A', '10/05/2010', 'F', null, null, null, null, null, null],
        ['Ursula Planilha', '4º B', '28/02/2014', 'F', null, null, null, null, null, null],
    ],
]);
$r = enviarPlanilha('importacao/previa.php', $importacaoCorrigida, $tImporta);
verificar('importação: a planilha corrigida pode ser importada', $r['status'] === 200 && ($r['json']['dados']['pode_importar'] ?? null) === true, $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $importacaoCorrigida, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('importação: confirmada - 2 turmas, 4 alunos, 1 responsável com 2 vínculos', $r['status'] === 201
    && ($r['json']['dados']['turmas_criadas'] ?? 0) === 2 && ($r['json']['dados']['alunos_criados'] ?? 0) === 4
    && ($r['json']['dados']['responsaveis_criados'] ?? 0) === 1 && ($r['json']['dados']['vinculos_criados'] ?? 0) === 2, $r['texto']);
verificar('importação: turma nova com o horário da planilha, na escola de quem importou', (string) valor(
    "SELECT horario_inicio || '-' || horario_fim || '-' || periodo_sala || '-' || id_escola FROM tb_sala WHERE nome_sala = '4º A'") === "07:10:00-12:30:00-Matutino-{$idHelen}");
verificar('importação: aluno na turma nova, com a data de nascimento certa (número do Excel)', (string) valor(
    "SELECT s.nome_sala || ' ' || a.dta_nasc_aluno || ' ' || a.genero_aluno FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE a.nome_aluno = 'PAULA PLANILHA'") === '4º A 2014-01-01 Feminino');
verificar('importação: o responsável dos irmãos é um só, com e-mail e canal da primeira linha', (string) valor(
    "SELECT COUNT(*) || ' ' || MIN(r.email_responsavel) || ' ' || MIN(r.canal_preferido) FROM tb_aluno_responsavel ar
     JOIN tb_responsavel r ON r.id_responsavel = ar.id_responsavel WHERE r.cpf_responsavel = '52998224725'") === '2 rosa@familia.test ambos');

$r = enviarPlanilha('importacao/previa.php', $importacaoCorrigida, $tImporta);
verificar('importação: a mesma planilha de novo: tudo o que entrou agora aparece como já cadastrado', $r['status'] === 200
    && ($r['json']['dados']['resumo']['alunos_novos'] ?? -1) === 0 && ($r['json']['dados']['resumo']['turmas_novas'] ?? -1) === 0
    && ($r['json']['dados']['resumo']['alunos_existentes'] ?? 0) >= 3, $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $importacaoCorrigida, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('importação: confirmar de novo não duplica nada (422, nada novo)', $r['status'] === 422
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno = 'PAULA PLANILHA'") === 1, $r['texto']);

// A responsável da escola 1 (mesmo CPF, telefone e e-mail) também tem uma filha aqui:
// a planilha cadastra a Helen com o próprio cadastro dela (migração 018).
$deOutraEscola = planilhaDeTeste(['Alunos' => [
    $cabecalhoDeAlunos,
    ['Olga Planilha', '4º A', '20/08/2014', 'F', 'Maria Responsável', $cpfA, '(11) 99999-0001', 'maria@exemplo.test', 'Mãe', null],
]]);
$r = enviarPlanilha('importacao/previa.php', $deOutraEscola, $tImporta);
verificar('importação: responsável com CPF, telefone e e-mail de outra escola entra como novo, sem erro nem menção à outra escola',
    $r['status'] === 200 && ($r['json']['dados']['pode_importar'] ?? null) === true
    && ($r['json']['dados']['alunos'][0]['responsavel']['situacao'] ?? '') === 'novo'
    && !str_contains(mb_strtolower($r['texto']), 'outra escola'), $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $deOutraEscola, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('importação: confirmada com o responsável de outra escola (1 aluno, 1 responsável)', $r['status'] === 201
    && ($r['json']['dados']['alunos_criados'] ?? 0) === 1 && ($r['json']['dados']['responsaveis_criados'] ?? 0) === 1, $r['texto']);
verificar('importação: cada escola com o próprio cadastro do CPF; o da escola 1 fica como estava',
    (int) valor("SELECT COUNT(DISTINCT id_escola) FROM tb_responsavel WHERE cpf_responsavel = ?", [$cpfA]) === 3
    && (int) valor("SELECT id_escola FROM tb_responsavel WHERE cpf_responsavel = ? AND id_responsavel <> ? AND id_escola = ?", [$cpfA, $respA, $idHelen]) === $idHelen
    && valor("SELECT id_escola || '|' || telefone_responsavel || '|' || nome_responsavel FROM tb_responsavel WHERE id_responsavel = ?", [$respA])
        === '1|11999990001|Maria Responsável');

// .csv do Excel brasileiro: ponto e vírgula, uma aba só (reconhecida pelo cabeçalho).
$csv = tempnam(sys_get_temp_dir(), 'csv') . '.csv';
file_put_contents($csv, "\xEF\xBB\xBFNome completo;Turma;Data de nascimento;Gênero\nVera Csv;4º B;03/04/2014;F\n");
$r = enviarPlanilha('importacao/previa.php', $csv, $tImporta, [], 'alunos.csv');
verificar('importação: .csv com ponto e vírgula vira prévia de alunos', $r['status'] === 200
    && ($r['json']['dados']['alunos'][0]['situacao'] ?? '') === 'novo' && ($r['json']['dados']['alunos'][0]['turma'] ?? '') === '4º B', $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $csv, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? ''], 'alunos.csv');
verificar('importação: .csv confirmado', $r['status'] === 201 && ($r['json']['dados']['alunos_criados'] ?? 0) === 1, $r['texto']);

// Turma nova sem período nem horário ("só o nome"): a planilha inteira fica bloqueada e nenhuma turma de 24 horas é criada.
$semHorario = planilhaDeTeste([
    'Turmas' => [['Turma', 'Período'], ['5Y', null]],
    'Alunos' => [['Nome completo', 'Turma'], ['Yan Sem Turma', '5Y']],
]);
$r = enviarPlanilha('importacao/previa.php', $semHorario, $tImporta);
verificar('importação: turma nova sem período e horário é erro e bloqueia a planilha', $r['status'] === 200
    && ($r['json']['dados']['pode_importar'] ?? null) === false
    && str_contains(implode(' ', $r['json']['dados']['turmas'][0]['erros'] ?? []), 'falta o período'), $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $semHorario, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('importação: ...e a confirmação recusa, sem criar a turma (422)', $r['status'] === 422
    && (int) valor("SELECT COUNT(*) FROM tb_sala WHERE nome_sala = '5Y'") === 0, $r['texto']);

// Alunos só com nome e turma (sem nascimento e gênero), numa turma nova com o horário.
$soNomes = planilhaDeTeste([
    'Turmas' => [['Turma', 'Período', 'Início da aula', 'Fim da aula'], ['5Z', 'Matutino', '07:00', '12:20']],
    'Alunos' => [['Nome completo', 'Turma'], ['Lia Sem Data', '5º Z'], ['Max Sem Data', '5Z']],
]);
$r = enviarPlanilha('importacao/previa.php', $soNomes, $tImporta);
$previaSoNomes = $r['json']['dados'] ?? [];
verificar('importação só com nome e turma: turma nova, dois alunos novos', $r['status'] === 200
    && array_map(fn($l) => $l['situacao'], $previaSoNomes['turmas'] ?? []) === ['nova']
    && array_map(fn($l) => $l['situacao'], $previaSoNomes['alunos'] ?? []) === ['novo', 'novo'], $r['texto']);
$comRepetido = planilhaDeTeste([
    'Turmas' => [['Turma', 'Período', 'Início da aula', 'Fim da aula'], ['5Z', 'Matutino', '07:00', '12:20']],
    'Alunos' => [['Nome completo', 'Turma'], ['Lia Sem Data', '5º Z'], ['Max Sem Data', '5Z'], ['LIA SEM DATA', '5Z']],
]);
verificar('importação só com nome e turma: o mesmo nome repetido na turma é erro', array_map(fn($l) => $l['situacao'],
    enviarPlanilha('importacao/previa.php', $comRepetido, $tImporta)['json']['dados']['alunos'] ?? []) === ['novo', 'novo', 'erro']);
$r = enviarPlanilha('importacao/confirmar.php', $soNomes, $tImporta, ['hash' => $previaSoNomes['arquivo']['hash'] ?? '']);
verificar('importação só com nome e turma: confirmada (1 turma, 2 alunos)', $r['status'] === 201
    && ($r['json']['dados']['turmas_criadas'] ?? 0) === 1 && ($r['json']['dados']['alunos_criados'] ?? 0) === 2, $r['texto']);
verificar('importação só com nome e turma: alunos sem data e gênero, turma com o horário da planilha', (string) valor(
    "SELECT s.periodo_sala || ' ' || s.horario_inicio || ' ' || COALESCE(a.dta_nasc_aluno::text, 'sem-data') || ' ' || a.genero_aluno
     FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
     WHERE a.nome_aluno = 'LIA SEM DATA' AND s.id_escola = {$idHelen}") === 'Matutino 07:00:00 sem-data Indefinido');
$r = enviarPlanilha('importacao/previa.php', $soNomes, $tImporta);
verificar('importação só com nome e turma: de novo, nada duplica', $r['status'] === 200
    && ($r['json']['dados']['resumo']['alunos_novos'] ?? -1) === 0 && ($r['json']['dados']['resumo']['alunos_existentes'] ?? 0) === 2
    && ($r['json']['dados']['resumo']['turmas_novas'] ?? -1) === 0, $r['texto']);
$completaLia = planilhaDeTeste(['Alunos' => [['Nome completo', 'Turma', 'Data de nascimento', 'Gênero'], ['Lia Sem Data', '5Z', '03/04/2014', 'F']]]);
$r = enviarPlanilha('importacao/previa.php', $completaLia, $tImporta);
$r = enviarPlanilha('importacao/confirmar.php', $completaLia, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('importação só com nome e turma: depois a data e o gênero completam o mesmo aluno', $r['status'] === 201
    && ($r['json']['dados']['alunos_completados'] ?? 0) === 1 && (string) valor(
    "SELECT COUNT(*) || ' ' || MIN(dta_nasc_aluno)::text || ' ' || MIN(genero_aluno) FROM tb_aluno WHERE nome_aluno = 'LIA SEM DATA'") === '1 2014-04-03 Feminino', $r['texto']);

// Outra escola não enxerga as turmas nem os alunos importados na Helen.
$tOutra = post('user/selectCoord.php', ['email' => 'coord2@escola.test', 'senha' => 'Senha@123'])['json']['dados']['token'] ?? '';
$soAlunos = planilhaDeTeste(['Alunos' => [$cabecalhoDeAlunos, ['Paula Planilha', '4º A', 41640, 'F']]]);
$r = enviarPlanilha('importacao/previa.php', $soAlunos, $tOutra);
verificar('importação: em outra escola, a turma 4º A da Helen não existe', $r['status'] === 200
    && ($r['json']['dados']['alunos'][0]['situacao'] ?? '') === 'erro', $r['texto']);

// ------------------------------------------------------------ entradas e saídas sem internet
secao('Importação de entradas e saídas registradas sem internet');
// Escola da Helen: Paula e Pedro (4º A, 07:10-12:30, irmãos com a
// responsável Rosa), Tina (3º A, já com entrada atrasada às 08:00 em $d3)
// e Vera (4º B, tarde). Antes daqui a gestão zerou a tolerância e marcou
// o último sábado como aula extra: a tolerância volta a 10 minutos e o
// sábado sem aula é o da semana anterior.
$paula = (int) valor("SELECT id_aluno FROM tb_aluno WHERE nome_aluno = 'PAULA PLANILHA'");
$pedro = (int) valor("SELECT id_aluno FROM tb_aluno WHERE nome_aluno = 'PEDRO PLANILHA'");
$sabadoSemAula = (new DateTimeImmutable($sabado, $fuso))->modify('-7 days')->format('Y-m-d');
$br = fn(string $data) => (new DateTimeImmutable($data))->format('d/m/Y');
$r = post('escola/salvarConfiguracao.php', ['tolerancia_minutos' => 10, 'aviso_automatico' => true, 'aviso_cada_registro' => true], $tImporta);
verificar('ocorrências: a gestão da Helen liga o aviso a cada registro (importado não avisa)', $r['status'] === 200
    && ($r['json']['dados']['aviso_cada_registro'] ?? null) === true, $r['texto']);

$r = enviarPlanilha('registro/modeloImportacao.php', null, $tImporta);
$modeloOc = tempnam(sys_get_temp_dir(), 'modelo') . '.xlsx';
file_put_contents($modeloOc, $r['texto']);
$abasOc = [];
$cabecalhoOc = [];
$alunosDoModelo = [];
$formulaNome = '';
$instrucoesOc = '';
try {
    $lido = \PhpOffice\PhpSpreadsheet\IOFactory::load($modeloOc);
    $abasOc = $lido->getSheetNames();
    $instrucoesOc = implode("\n", array_column($lido->getSheetByName('Instruções')->toArray(), 0));
    $cabecalhoOc = $lido->getSheetByName('Ocorrências')->rangeToArray('A1:J1')[0];
    $formulaNome = (string) $lido->getSheetByName('Ocorrências')->getCell('B2')->getValue();
    foreach (array_slice($lido->getSheetByName('Alunos')->toArray(), 1) as $linhaDoModelo) {
        $alunosDoModelo[(int) $linhaDoModelo[0]] = $linhaDoModelo[1];
    }
} catch (Throwable $erro) {
    $abasOc = [$erro->getMessage()];
}
$cabecalhoDeOcorrencias = ['Código do aluno', 'Nome do aluno', 'Turma', 'Data', 'Horário', 'Tipo', 'Motivo / justificativa', 'Justificada?', 'Observação', 'Quem buscou (saída)'];
verificar('ocorrências: o modelo é um .xlsx com Instruções, Ocorrências e Alunos', $r['status'] === 200
    && str_contains($r['tipo'], 'spreadsheetml') && $abasOc === ['Instruções', 'Ocorrências', 'Alunos'], $r['status'] . ' ' . json_encode($abasOc));
verificar('ocorrências: o modelo tem as colunas do pedido e busca o nome pelo código', $cabecalhoOc === $cabecalhoDeOcorrencias
    && str_contains($formulaNome, 'VLOOKUP'), json_encode($cabecalhoOc) . ' ' . $formulaNome);
verificar('ocorrências: a aba Alunos traz o código de cada aluno da escola, e só dela', ($alunosDoModelo[$paula] ?? '') === 'PAULA PLANILHA'
    && ($alunosDoModelo[$tina] ?? '') === 'TINA TRÊS' && !isset($alunosDoModelo[$zeca]), json_encode($alunosDoModelo));
verificar('ocorrências: as instruções dizem que uma linha com erro bloqueia a planilha inteira',
    str_contains($instrucoesOc, 'bloqueia a planilha inteira') && !str_contains($instrucoesOc, 'não entram'), $instrucoesOc);
verificar('ocorrências: o modelo pede login', enviarPlanilha('registro/modeloImportacao.php', null, null)['status'] === 401);

$r = enviarPlanilha('registro/previaImportacao.php', $importacao, $tImporta);
verificar('ocorrências: a planilha de turmas e alunos aqui diz onde importar', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', 'Turmas e alunos > Importar planilha'), $r['texto']);
$r = enviarPlanilha('importacao/previa.php', $modeloOc, $tImporta);
verificar('importação: o modelo de entradas e saídas lá diz onde importar', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', 'Registros > Importar planilha'), $r['texto']);
$r = enviarPlanilha('registro/previaImportacao.php', $modeloOc, $tImporta);
verificar('ocorrências: o modelo sem nenhuma linha preenchida: 422 (vazia)', $r['status'] === 422
    && str_contains($r['json']['mensagem'] ?? '', 'vazia'), $r['texto']);

$serial = fn(string $data) => \PhpOffice\PhpSpreadsheet\Shared\Date::PHPToExcel(new DateTimeImmutable($data));
$ocorrencias = planilhaDeTeste(['Ocorrências' => [
    $cabecalhoDeOcorrencias,
    [$paula, null, null, $serial($d1), 0.3125, 'Entrada atrasada', 'Ônibus quebrou', 'Sim', 'Avisou pela agenda', null], // 2 nova (data e hora do Excel)
    [$pedro, 'Pedro Planilha', '4º A', $br($d2), '11:00', 'Saída antecipada', 'Consulta', 'Não', null, 'Rosa (mãe)'],     // 3 nova
    [$tina, null, null, $br($d3), '08:05', 'Entrada atrasada', null, null, null, null],                                   // 4 já registrada
    [$zeca, null, null, $br($d1), '07:30', 'Entrada atrasada', null, null, null, null],                                   // 5 aluno de outra escola
    [$paula, null, null, $br($sabadoSemAula), '08:00', 'Entrada atrasada', null, null, null, null],                       // 6 sábado
    [$paula, null, null, $br($d4), '07:15', 'Entrada atrasada', null, null, null, null],                                  // 7 na tolerância
    [$paula, null, null, $br($d1), '07:45', 'Entrada atrasada', null, null, null, null],                                  // 8 repetida
    [null, 'Paula Planilha', '4º A', $br($d4), '07:40', 'atraso', null, null, null, null],                                // 9 nova, pelo nome
    [$paula, null, null, $br($d5), '07:50', 'Entrada atrasada', null, null, null, null],                                  // 10 nova
]]);
$r = enviarPlanilha('registro/previaImportacao.php', $ocorrencias, $tImporta);
$previaOc = $r['json']['dados'] ?? [];
$situacoesOc = array_column($previaOc['linhas'] ?? [], 'situacao', 'linha');
verificar('ocorrências: prévia de cada linha (novas, já registrada e erros)', $r['status'] === 200 && $situacoesOc === [
    2 => 'nova', 3 => 'nova', 4 => 'existente', 5 => 'erro', 6 => 'erro', 7 => 'erro', 8 => 'erro', 9 => 'nova', 10 => 'nova',
], $r['texto']);
$errosOc = array_map(fn($l) => implode(' | ', $l['erros']), array_column($previaOc['linhas'] ?? [], null, 'linha'));
verificar('ocorrências: os erros dizem o motivo (outra escola, sábado, tolerância, repetida)', str_contains($errosOc[5] ?? '', "código {$zeca}")
    && str_contains($errosOc[6] ?? '', 'sábado') && str_contains($errosOc[7] ?? '', 'tolerância') && str_contains($errosOc[8] ?? '', 'linha 2'), json_encode($errosOc));
verificar('ocorrências: data e hora guardadas pelo Excel são lidas', ($previaOc['linhas'][0]['data'] ?? '') === $d1
    && ($previaOc['linhas'][0]['hora'] ?? '') === '07:30' && ($previaOc['linhas'][0]['aluno'] ?? '') === 'PAULA PLANILHA', json_encode($previaOc['linhas'][0] ?? null));
verificar('ocorrências: resumo da prévia', ($previaOc['resumo'] ?? []) === [
    'novas' => 4, 'existentes' => 1, 'com_erro' => 4, 'atrasos_novos' => 3, 'saidas_novas' => 1,
    'alunos_novos' => 0, 'turmas_novas' => 0, 'ja_cadastrados' => 0,
], json_encode($previaOc['resumo'] ?? null));
verificar('ocorrências: a prévia não grava nada', (int) valor("SELECT COUNT(*) FROM tb_atraso WHERE id_aluno = ?", [$paula]) === 0
    && (int) valor("SELECT COUNT(*) FROM tb_saida_antecipada WHERE id_aluno = ?", [$pedro]) === 0);
verificar('ocorrências: com linha com erro, a prévia avisa que nada será importado', ($previaOc['pode_importar'] ?? null) === false
    && str_contains((string) ($r['json']['mensagem'] ?? ''), '4 linhas com erro'), $r['texto']);

$r = enviarPlanilha('registro/confirmarImportacao.php', $ocorrencias, $tImporta, ['hash' => str_repeat('0', 64)]);
verificar('ocorrências: confirmar com outro arquivo que não o da prévia: 409', $r['status'] === 409, $r['texto']);
$r = enviarPlanilha('registro/confirmarImportacao.php', $ocorrencias, $tImporta, ['hash' => $previaOc['arquivo']['hash'] ?? '']);
verificar('ocorrências: com linha com erro, a confirmação recusa e nada é registrado (422)', $r['status'] === 422
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'nada foi importado')
    && (int) valor("SELECT COUNT(*) FROM tb_atraso WHERE id_aluno = ?", [$paula]) === 0, $r['texto']);
// A planilha corrigida: só as linhas válidas (a já registrada fica como está).
$ocorrenciasCorrigidas = planilhaDeTeste(['Ocorrências' => [
    $cabecalhoDeOcorrencias,
    [$paula, null, null, $serial($d1), 0.3125, 'Entrada atrasada', 'Ônibus quebrou', 'Sim', 'Avisou pela agenda', null],
    [$pedro, 'Pedro Planilha', '4º A', $br($d2), '11:00', 'Saída antecipada', 'Consulta', 'Não', null, 'Rosa (mãe)'],
    [$tina, null, null, $br($d3), '08:05', 'Entrada atrasada', null, null, null, null],
    [null, 'Paula Planilha', '4º A', $br($d4), '07:40', 'atraso', null, null, null, null],
    [$paula, null, null, $br($d5), '07:50', 'Entrada atrasada', null, null, null, null],
]]);
$r = enviarPlanilha('registro/previaImportacao.php', $ocorrenciasCorrigidas, $tImporta);
$previaCorrigida = $r['json']['dados'] ?? [];
verificar('ocorrências: a planilha corrigida pode ser importada', $r['status'] === 200 && ($previaCorrigida['pode_importar'] ?? null) === true
    && ($previaCorrigida['resumo']['novas'] ?? 0) === 4 && ($previaCorrigida['resumo']['existentes'] ?? 0) === 1, $r['texto']);
// Todos os avisos têm o assunto "Aviso da <Escola>: <Aluno>": o texto diz qual é.
$avisosDaRosa = fn(string $trecho) => count(array_filter(emailsPara('rosa@familia.test'), fn($m) => str_contains((string) ($m['texto'] ?? ''), $trecho)));
$emailsRegistroAntes = $avisosDaRosa(': registramos a ');
$r = enviarPlanilha('registro/confirmarImportacao.php', $ocorrenciasCorrigidas, $tImporta, ['hash' => $previaCorrigida['arquivo']['hash'] ?? '']);
verificar('ocorrências: confirmada - 3 entradas atrasadas e 1 saída antecipada', $r['status'] === 201
    && ($r['json']['dados']['atrasos_criados'] ?? 0) === 3 && ($r['json']['dados']['saidas_criadas'] ?? 0) === 1
    && ($r['json']['mensagem'] ?? '') === 'Importação concluída: 3 entradas atrasadas e 1 saída antecipada registradas.', $r['texto']);
$atrasoDaPaula = sql("SELECT origem, id_coordenacao, motivo_atraso, justificado_atraso::text AS justificado_atraso, observacao_atraso,
        to_char(dta_atraso AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo', 'YYYY-MM-DD HH24:MI') AS quando
    FROM tb_atraso WHERE id_aluno = ? ORDER BY dta_atraso DESC LIMIT 1", [$paula])[0] ?? [];
verificar('ocorrências: entrada atrasada gravada como lançamento da coordenação, com motivo, justificativa e observação',
    ($atrasoDaPaula['origem'] ?? '') === 'manual' && (int) ($atrasoDaPaula['id_coordenacao'] ?? 0) === $idCoord3
    && ($atrasoDaPaula['motivo_atraso'] ?? '') === 'Ônibus quebrou' && ($atrasoDaPaula['justificado_atraso'] ?? '') === 'true'
    && ($atrasoDaPaula['observacao_atraso'] ?? '') === 'Avisou pela agenda' && ($atrasoDaPaula['quando'] ?? '') === "$d1 07:30", json_encode($atrasoDaPaula));
verificar('ocorrências: saída antecipada com quem buscou', (string) valor(
    "SELECT retirado_por || '|' || motivo_saida || '|' || justificado_saida FROM tb_saida_antecipada WHERE id_aluno = ?", [$pedro]) === 'Rosa (mãe)|Consulta|false');
$r = post('registro/listar.php', ['data' => $d1], $tImporta);
verificar('ocorrências: os registros importados aparecem nos registros do dia', $r['status'] === 200 && str_contains($r['texto'], 'PAULA PLANILHA'), $r['texto']);
verificar('ocorrências: nenhum aviso por registro importado, mesmo com o aviso a cada registro ligado',
    $avisosDaRosa(': registramos a ') === $emailsRegistroAntes);
verificar('ocorrências: o aviso de limite continua (Paula com 3 entradas atrasadas em poucos dias)',
    ($r2 = count(array_filter(emailsComAssunto('rosa@familia.test', ': Paula Planilha'), fn($m) => str_contains((string) ($m['texto'] ?? ''), 'entradas atrasadas em')))) === 1, $r2);

$r = enviarPlanilha('registro/confirmarImportacao.php', $ocorrenciasCorrigidas, $tImporta, ['hash' => $previaCorrigida['arquivo']['hash'] ?? '']);
verificar('ocorrências: confirmar de novo não duplica nada (422, nada novo)', $r['status'] === 422
    && (int) valor("SELECT COUNT(*) FROM tb_atraso WHERE id_aluno = ?", [$paula]) === 3, $r['texto']);
$r = enviarPlanilha('registro/previaImportacao.php', $ocorrenciasCorrigidas, $tImporta);
verificar('ocorrências: a mesma planilha de novo: o que entrou aparece como já registrado', $r['status'] === 200
    && ($r['json']['dados']['resumo']['existentes'] ?? 0) === 5 && ($r['json']['dados']['resumo']['novas'] ?? -1) === 0, $r['texto']);

// .csv do Excel brasileiro, sem o código: o aluno é achado pelo nome e pela turma.
$csvOc = tempnam(sys_get_temp_dir(), 'csv') . '.csv';
$d1Br = $br($d1);
file_put_contents($csvOc, "\xEF\xBB\xBFNome do aluno;Turma;Data;Horário;Tipo;Quem buscou (saída)\nVera Csv;4º B;{$d1Br};14:00;Saída antecipada;Avó\n");
$r = enviarPlanilha('registro/previaImportacao.php', $csvOc, $tImporta, [], 'saidas.csv');
verificar('ocorrências: .csv com ponto e vírgula, pelo nome e turma', $r['status'] === 200
    && ($r['json']['dados']['linhas'][0]['situacao'] ?? '') === 'nova' && ($r['json']['dados']['linhas'][0]['tipo'] ?? '') === 'saida', $r['texto']);
$r = enviarPlanilha('registro/confirmarImportacao.php', $csvOc, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? ''], 'saidas.csv');
verificar('ocorrências: .csv confirmado', $r['status'] === 201 && ($r['json']['dados']['saidas_criadas'] ?? 0) === 1, $r['texto']);

// Outra escola: os códigos da Helen não são dela, e o modelo dela só tem os alunos dela.
$r = enviarPlanilha('registro/previaImportacao.php', $ocorrencias, $tOutra);
$linhasNaOutra = $r['json']['dados']['linhas'] ?? [];
// A linha do Zeca (aluno da outra escola) vale lá. Nenhuma linha pode apontar
// um aluno da Helen: só código é erro; nome e turma viram aluno NOVO daquela escola.
$apontamHelen = array_filter($linhasNaOutra, fn($l) => in_array($l['id_aluno'], [$paula, $pedro, $tina], true));
$soCodigoAceitas = array_filter($linhasNaOutra, fn($l) => $l['situacao'] !== 'erro' && $l['id_aluno'] !== $zeca && !$l['aluno_novo']);
verificar('ocorrências: em outra escola, os códigos da Helen não valem e nenhum aluno dela é alcançado', $r['status'] === 200
    && count($linhasNaOutra) === 9 && $apontamHelen === [] && $soCodigoAceitas === [], $r['texto']);
// Cadastro pela planilha de entradas e saídas: só nome e turma cadastram quem a escola não tem - numa turma que já existe.
$cadastroComErros = planilhaDeTeste([
    'Ocorrências' => [
        $cabecalhoDeOcorrencias,
        [null, 'Otto Novo', '9º Z', $br($d1), '13:30', 'Entrada atrasada', null, null, null, null], // turma que a escola não tem
    ],
    'Alunos' => [
        ['Código do aluno', 'Nome do aluno', 'Turma', 'Período'],
        [$paula, 'Paula Planilha', '4º A', null],   // já existe: só conta
        [9001, 'Nina Nova', '4A', null],            // nova, na 4º A (4A = 4º A); o código não é da escola: vale o nome
        [9002, 'Otto Novo', '9º Z', 'Vespertino'],  // turma que a escola não tem: a planilha não cria turma
        [9003, 'Paula Planiha', '4º A', null],      // erro de digitação: não vira aluno
    ],
]);
$r = enviarPlanilha('registro/previaImportacao.php', $cadastroComErros, $tImporta);
$linhasComErro = array_values(array_filter($r['json']['dados']['linhas'] ?? [], fn($l) => $l['situacao'] === 'erro'));
verificar('cadastro pela planilha: turma que a escola não tem é erro (não é criada) e bloqueia a planilha', $r['status'] === 200
    && ($r['json']['dados']['pode_importar'] ?? null) === false && ($r['json']['dados']['resumo']['turmas_novas'] ?? -1) === 0
    && count($linhasComErro) === 3 && str_contains(implode(' ', array_merge(...array_column($linhasComErro, 'erros'))), 'não está cadastrada'), $r['texto']);
$r = enviarPlanilha('registro/confirmarImportacao.php', $cadastroComErros, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('cadastro pela planilha: ...e a confirmação recusa sem cadastrar ninguém (422)', $r['status'] === 422
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno IN ('NINA NOVA', 'OTTO NOVO')") === 0
    && (int) valor("SELECT COUNT(*) FROM tb_sala WHERE nome_sala = '9º Z'") === 0, $r['texto']);
$cadastroPelaPlanilha = planilhaDeTeste([
    'Ocorrências' => [
        $cabecalhoDeOcorrencias,
        [null, 'Otto Novo', '4º B', $br($d1), '13:30', 'Entrada atrasada', null, null, null, null], // atraso do aluno novo
    ],
    'Alunos' => [
        ['Código do aluno', 'Nome do aluno', 'Turma', 'Período'],
        [$paula, 'Paula Planilha', '4º A', null],
        [9001, 'Nina Nova', '4A', null],
        [9002, 'Otto Novo', '4º B', 'Vespertino'],
    ],
]);
$r = enviarPlanilha('registro/previaImportacao.php', $cadastroPelaPlanilha, $tImporta);
$resumoCad = $r['json']['dados']['resumo'] ?? [];
verificar('cadastro pela planilha: prévia com 2 alunos novos e 1 entrada atrasada', $r['status'] === 200
    && ($resumoCad['alunos_novos'] ?? 0) === 2 && ($resumoCad['turmas_novas'] ?? -1) === 0 && ($resumoCad['novas'] ?? 0) === 1
    && ($resumoCad['ja_cadastrados'] ?? 0) === 1 && ($resumoCad['com_erro'] ?? -1) === 0 && ($r['json']['dados']['pode_importar'] ?? null) === true, $r['texto']);
verificar('cadastro pela planilha: a prévia não grava nada', (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno IN ('NINA NOVA', 'OTTO NOVO')") === 0);
$r = enviarPlanilha('registro/confirmarImportacao.php', $cadastroPelaPlanilha, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('cadastro pela planilha: confirmada - 2 alunos cadastrados e a entrada atrasada do novo', $r['status'] === 201
    && ($r['json']['dados']['alunos_criados'] ?? 0) === 2 && ($r['json']['dados']['turmas_criadas'] ?? -1) === 0
    && ($r['json']['dados']['atrasos_criados'] ?? 0) === 1
    && ($r['json']['mensagem'] ?? '') === 'Importação concluída: 1 entrada atrasada registrada; 2 alunos cadastrados.', $r['texto']);
verificar('cadastro pela planilha: Nina na 4º A da escola, sem data de nascimento e com gênero indefinido', (string) valor(
    "SELECT s.nome_sala || '|' || s.id_escola || '|' || COALESCE(a.dta_nasc_aluno::text, 'sem data') || '|' || a.genero_aluno
     FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE a.nome_aluno = 'NINA NOVA'") === "4º A|{$idHelen}|sem data|Indefinido");
verificar('cadastro pela planilha: Otto na 4º B (vespertino), com a entrada atrasada', (string) valor(
    "SELECT s.nome_sala || '|' || s.periodo_sala || '|' || (SELECT COUNT(*) FROM tb_atraso t WHERE t.id_aluno = a.id_aluno)
     FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE a.nome_aluno = 'OTTO NOVO'") === '4º B|Vespertino|1');
$r = enviarPlanilha('registro/previaImportacao.php', $cadastroPelaPlanilha, $tImporta);
verificar('cadastro pela planilha: a mesma planilha de novo não cadastra de novo', $r['status'] === 200
    && ($r['json']['dados']['resumo']['alunos_novos'] ?? -1) === 0 && ($r['json']['dados']['resumo']['existentes'] ?? 0) === 1
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE nome_aluno = 'NINA NOVA'") === 1, $r['texto']);

// Depois, a planilha de Turmas e alunos completa a Nina (não cria outra).
$completaNina = planilhaDeTeste(['Alunos' => [
    ['Nome completo', 'Turma', 'Data de nascimento', 'Gênero'],
    ['Nina Nova', '4º A', '10/02/2013', 'F'],
]]);
$r = enviarPlanilha('importacao/previa.php', $completaNina, $tImporta);
verificar('turmas e alunos: a Nina, cadastrada sem data, aparece para completar', $r['status'] === 200
    && ($r['json']['dados']['alunos'][0]['situacao'] ?? '') === 'completar' && ($r['json']['dados']['resumo']['alunos_completados'] ?? 0) === 1, $r['texto']);
$r = enviarPlanilha('importacao/confirmar.php', $completaNina, $tImporta, ['hash' => $r['json']['dados']['arquivo']['hash'] ?? '']);
verificar('turmas e alunos: completada (data e gênero), sem criar outra Nina', $r['status'] === 201
    && ($r['json']['dados']['alunos_completados'] ?? 0) === 1
    && (string) valor("SELECT COUNT(*) || '|' || MAX(dta_nasc_aluno)::text || '|' || MAX(genero_aluno) FROM tb_aluno WHERE nome_aluno = 'NINA NOVA'") === '1|2013-02-10|Feminino', $r['texto']);
post('escola/salvarConfiguracao.php', ['aviso_cada_registro' => false], $tImporta);

// ------------------------------------------------------------ avisos por tipo e mensagens da coordenação
secao('Avisos automáticos por tipo');
// As sessões das contas 1 e 2 já caíram nos testes de conta (senha nova
// desconecta todos os aparelhos): tokens novos, sem sessão, que valem até
// vencer - o login em si já foi testado lá em cima.
$tokenNovo = fn(int $idCoordenacao) => jwtHs256(['iss' => 'biofrequencia-api', 'iat' => time(), 'exp' => time() + 3600, 'sub' => $idCoordenacao], $jwtSecret);
$t1 = $tokenNovo($idCoord1);
$t2 = $tokenNovo($idCoord2);
// Escola 1. Carla tem a responsável A (WhatsApp 11 99999-0001) e a E (e-mail
// resp.e@exemplo.test); o último dia letivo da lista ($diasLetivos[5]) está livre.
$d6 = $diasLetivos[5];
$r = post('escola/salvarConfiguracao.php', ['aviso_entrada_atrasada' => true, 'aviso_saida_antecipada' => false], $t1);
verificar('a gestão liga só o aviso de entrada atrasada', $r['status'] === 200 && ($r['json']['dados']['aviso_entrada_atrasada'] ?? null) === true
    && ($r['json']['dados']['aviso_saida_antecipada'] ?? null) === false && ($r['json']['dados']['aviso_cada_registro'] ?? null) === true, $r['texto']);
$avisosDaCarla = fn(string $tipo) => (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = ?", [$carla, $tipo]);
[$atrasosAntes, $saidasAntes] = [$avisosDaCarla('registro_atraso'), $avisosDaCarla('registro_saida')];
$atraso($carla, "$d6 07:40", $t1);
$saida($carla, "$d6 10:00", $t1);
verificar('entrada atrasada avisa e saída antecipada não (cada tipo com a sua chave)', $avisosDaCarla('registro_atraso') > $atrasosAntes
    && $avisosDaCarla('registro_saida') === $saidasAntes, [$atrasosAntes, $avisosDaCarla('registro_atraso'), $saidasAntes, $avisosDaCarla('registro_saida')]);
$r = post('escola/salvarConfiguracao.php', ['aviso_cada_registro' => false], $t1);
verificar('programa antigo desligando "a cada registro" desliga os dois tipos', ($r['json']['dados']['aviso_entrada_atrasada'] ?? null) === false
    && ($r['json']['dados']['aviso_saida_antecipada'] ?? null) === false, $r['texto']);
$r = post('escola/configuracao.php', [], $t1);
verificar('a tela da escola recebe os quatro tipos e o padrão de cada um', array_key_exists('aviso_limite_saidas', $r['json']['dados']['configuracao'] ?? [])
    && ($r['json']['dados']['padroes']['aviso_limite_atrasos'] ?? null) === true, $r['texto']);

secao('Mensagens que a coordenação envia');
$r = post('notificacao/modelos.php', [], $t1);
verificar('modelos prontos, variáveis e provedores', $r['status'] === 200 && in_array('entrada_atrasada', array_column($r['json']['dados']['modelos'] ?? [], 'chave'), true)
    && ($r['json']['dados']['maximo'] ?? 0) === 1000 && ($r['json']['dados']['provedores'] ?? []) === ['whatsapp' => true, 'email' => true], $r['texto']);
$r = post('notificacao/contatos.php', ['id_aluno' => $carla], $t1);
$contatosCarla = array_column($r['json']['dados']['responsaveis'] ?? [], null, 'id_responsavel');
verificar('contatos da Carla: os responsáveis e por onde falar com cada um', $r['status'] === 200
    && ($contatosCarla[$respA]['whatsapp'] ?? null) === true && ($contatosCarla[$respE]['email_disponivel'] ?? null) === true
    && ($contatosCarla[$respE]['sugeridos'] ?? []) === ['email'], $r['texto']);
verificar('contatos de aluno de outra escola: 404', post('notificacao/contatos.php', ['id_aluno' => $zeca], $t1)['status'] === 404);

$mensagemManual = ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}. Mensagem de teste sobre {aluno} ({turma}).',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp'], ['id_responsavel' => $respE, 'canal' => 'email']]];
$r = post('notificacao/previa.php', $mensagemManual, $t1);
$previaManual = $r['json']['dados']['envios'] ?? [];
verificar('prévia: a mensagem montada para cada responsável, sem enviar nada', $r['status'] === 200 && count($previaManual) === 2
    && str_contains($previaManual[0]['mensagem'] ?? '', 'sobre Carla Teste (1A)') && ($previaManual[1]['saida'] ?? '') === 'biofrequencia'
    && str_ends_with($previaManual[0]['rodape'] ?? '', 'responda SAIR.')
    && (int) valor("SELECT count(*) FROM tb_notificacao WHERE tipo_aviso = 'manual'") === 0, $r['texto']);
verificar('prévia sem texto: 422', post('notificacao/previa.php', ['mensagem' => '  '] + $mensagemManual, $t1)['status'] === 422);
verificar('prévia para o responsável de outro aluno: 422', post('notificacao/previa.php',
    ['destinos' => [['id_responsavel' => $respC, 'canal' => 'whatsapp']]] + $mensagemManual, $t1)['status'] === 422);

$chave = 'teste-' . bin2hex(random_bytes(8));
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$emailsAntes = count(emailsPara('resp.e@exemplo.test'));
verificar('enviar sem a chave do envio: 422', post('notificacao/enviar.php', $mensagemManual, $t1)['status'] === 422);
$r = post('notificacao/enviar.php', $mensagemManual + ['chave' => $chave], $t1);
verificar('enviada pelos dois canais', $r['status'] === 200 && ($r['json']['dados']['resumo'] ?? []) === ['enviadas' => 2, 'pendentes' => 0, 'erros' => 0, 'repetidas' => 0], $r['texto']);
verificar('o WhatsApp e o e-mail saíram uma vez cada', count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1
    && count(emailsPara('resp.e@exemplo.test')) === $emailsAntes + 1);
$ultimoEmail = array_values(emailsPara('resp.e@exemplo.test'))[$emailsAntes] ?? [];
$idEmailManual = (int) valor("SELECT id_notificacao FROM tb_notificacao WHERE chave_envio = ? AND canal = 'email'", [$chave]);
verificar('o e-mail leva assunto "Aviso da <Escola>: <Aluno>" e a chave de idempotência da mensagem',
    str_starts_with((string) ($ultimoEmail['assunto'] ?? ''), 'Aviso da ') && str_ends_with((string) ($ultimoEmail['assunto'] ?? ''), ': Carla Teste')
    && ($ultimoEmail['chave'] ?? '') === "biofrequencia-notificacao-$idEmailManual", $ultimoEmail);
verificar('o e-mail sai pela conta dos avisos, com o nome da escola, HTML, texto e o rodapé',
    str_ends_with((string) ($ultimoEmail['from'] ?? ''), 'via BioFrequência" <avisos@biofrequencia.test>')
    && str_contains((string) ($ultimoEmail['html'] ?? ''), '<!DOCTYPE html>') && str_contains((string) ($ultimoEmail['html'] ?? ''), 'via BioFrequência.<br>')
    && str_contains((string) ($ultimoEmail['texto'] ?? ''), "\n--\nEnviado por "), $ultimoEmail);
$whatsManual = enviosWhatsapp('5511999990001');
verificar('o WhatsApp leva o rodapé: de quem é, que o número não lê respostas e o SAIR',
    str_contains((string) (end($whatsManual)['texto'] ?? ''), 'via BioFrequência. Este número não recebe respostas')
    && str_ends_with((string) (end($whatsManual)['texto'] ?? ''), 'responda SAIR.'), end($whatsManual));
$linhaManual = sql("SELECT id_coordenacao, tipo_aviso, status_notificacao, criado_em IS NOT NULL AS tem_data FROM tb_notificacao WHERE chave_envio = ? AND canal = 'whatsapp'", [$chave])[0] ?? [];
verificar('histórico: quem enviou, quando, o tipo e a situação', (int) ($linhaManual['id_coordenacao'] ?? 0) === $idCoord1
    && ($linhaManual['tipo_aviso'] ?? '') === 'manual' && ($linhaManual['status_notificacao'] ?? '') === 'Enviado' && !empty($linhaManual['tem_data']), $linhaManual);

$r = post('notificacao/enviar.php', $mensagemManual + ['chave' => $chave], $t1);
verificar('o mesmo envio de novo (conexão que caiu): nada sai outra vez', $r['status'] === 200
    && ($r['json']['dados']['resumo']['repetidas'] ?? 0) === 2 && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1
    && count(emailsPara('resp.e@exemplo.test')) === $emailsAntes + 1
    && (int) valor("SELECT count(*) FROM tb_notificacao WHERE chave_envio = ?", [$chave]) === 2, $r['texto']);
$chaveCorrida = 'corrida-' . bin2hex(random_bytes(8));
$soWhatsapp = ['destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => $chaveCorrida] + $mensagemManual;
$corridaEnvio = paralelo(array_fill(0, 4, ['notificacao/enviar.php', $soWhatsapp, $t1]));
verificar('4 cliques ao mesmo tempo: uma mensagem só', array_column($corridaEnvio, 'status') === [200, 200, 200, 200]
    && (int) valor("SELECT count(*) FROM tb_notificacao WHERE chave_envio = ?", [$chaveCorrida]) === 1
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 2, array_column($corridaEnvio, 'texto'));

// Gabi: o número do responsável simula falha do provedor (termina em 0000).
$falha = ['id_aluno' => $gabi, 'mensagem' => 'Teste de falha', 'destinos' => [['id_responsavel' => $respG, 'canal' => 'whatsapp']],
    'chave' => 'falha-' . bin2hex(random_bytes(8))];
$r = post('notificacao/enviar.php', $falha, $t1);
$idFalha = (int) ($r['json']['dados']['resultados'][0]['id_notificacao'] ?? 0);
verificar('falha do provedor: o resultado diz "erro"', $r['status'] === 200 && ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'erro'
    && ($r['json']['dados']['resumo']['erros'] ?? 0) === 1, $r['texto']);
$tentativasAntes = count(enviosWhatsapp('5511988880000'));
$r = post('notificacao/reenviar.php', ['id_notificacao' => $idFalha], $t1);
verificar('tentar de novo: manda outra vez e continua "erro"', $r['status'] === 200 && ($r['json']['dados']['status'] ?? '') === 'erro'
    && count(enviosWhatsapp('5511988880000')) === $tentativasAntes + 1, $r['texto']);
verificar('tentar de novo: fica registrado quem clicou e quando', ($r['json']['dados']['enviado_por'] ?? null) !== null
    && (int) valor("SELECT envio_manual_por FROM tb_notificacao WHERE id_notificacao = ?", [$idFalha]) === $idCoord1, $r['texto']);
verificar('tentar de novo uma mensagem enviada: 409', post('notificacao/reenviar.php', ['id_notificacao' => $idEmailManual], $t1)['status'] === 409);
verificar('outra escola tentando de novo: 404', post('notificacao/reenviar.php', ['id_notificacao' => $idFalha], $t2)['status'] === 404);

// Mensagens de antes da migração 011: o WhatsApp que falhou ficou gravado
// como o link wa.me, e nenhuma tinha assunto.
$textoAntigo = 'Aviso antigo: Gabi passou do limite & 50% dos dias.';
$idAntigaWhats = (int) valor("
    INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso)
    VALUES (?, ?, ?, 'Erro', 'whatsapp', 'limite_atrasos') RETURNING id_notificacao",
    [$gabi, $respG, 'https://wa.me/5511988880000?text=' . rawurlencode($textoAntigo)]);
$r = post('notificacao/reenviar.php', ['id_notificacao' => $idAntigaWhats], $t1);
$tentativasGabi = enviosWhatsapp('5511988880000');
verificar('tentar de novo um WhatsApp antigo gravado como link: sai o texto, não o link', $r['status'] === 200
    && str_starts_with((string) (end($tentativasGabi)['texto'] ?? ''), $textoAntigo . "\n\nEnviado por "), end($tentativasGabi) ?: $r['texto']);
$idAntigoEmail = (int) valor("
    INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso)
    VALUES (?, ?, 'Aviso antigo por e-mail.', 'Erro', 'email', 'registro_atraso') RETURNING id_notificacao", [$carla, $respE]);
$emailsAntes = count(emailsPara('resp.e@exemplo.test'));
$r = post('notificacao/reenviar.php', ['id_notificacao' => $idAntigoEmail], $t1);
$emailAntigo = array_values(emailsPara('resp.e@exemplo.test'))[$emailsAntes] ?? [];
verificar('tentar de novo um e-mail antigo, sem assunto: sai com assunto e fica "enviada"', $r['status'] === 200
    && ($r['json']['dados']['status'] ?? '') === 'enviada' && str_ends_with((string) ($emailAntigo['assunto'] ?? ''), ': Carla Teste')
    && str_starts_with((string) ($emailAntigo['texto'] ?? ''), "Aviso antigo por e-mail.\n\n--\n"), $emailAntigo ?: $r['texto']);
verificar('outra escola enviando para aluno daqui: 404', post('notificacao/enviar.php', $mensagemManual + ['chave' => 'outra-' . bin2hex(random_bytes(8))], $t2)['status'] === 404);

$r = post('notificacao/listarNotificacoes.php', ['origem' => 'manual'], $t1);
$historico = $r['json']['dados']['notificacoes'] ?? [];
$nomeCoord1 = (string) valor("SELECT nome_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]);
verificar('histórico das mensagens da coordenação: quem enviou e quando', $r['status'] === 200 && count($historico) === 4
    && ($historico[0]['enviado_por'] ?? '') === $nomeCoord1 && !empty($historico[0]['criado_em']) && ($historico[0]['tipo_aviso'] ?? '') === 'manual', $r['texto']);
$r = post('notificacao/listarNotificacoes.php', ['origem' => 'automatico'], $t1);
verificar('histórico dos avisos automáticos: sem "enviado por"', $r['status'] === 200 && ($r['json']['dados']['total_registros'] ?? 0) > 0
    && array_filter($r['json']['dados']['notificacoes'] ?? [], fn($n) => $n['enviado_por'] !== null) === [], $r['texto']);
verificar('origem desconhecida no filtro: 422', post('notificacao/listarNotificacoes.php', ['origem' => 'sms'], $t1)['status'] === 422);

// ------------------------------------------------------------ migração 012
secao('Contato próprio de cada escola');
// Contas: gestão da escola 1 e da escola 2, e uma coordenadora (sem ser
// gestão) da escola 1 - a coord7, que a equipe moveu para cá.
$pdo->prepare("UPDATE tb_coordenacao SET papel = 'gestor', situacao = 'ativo' WHERE id_coordenacao IN (?, ?)")->execute([$idCoord1, $idCoord2]);
$pdo->prepare("UPDATE tb_coordenacao SET id_escola = 1, papel = 'coordenador', situacao = 'ativo' WHERE id_coordenacao = ?")->execute([$idCoord7]);
$tGestao1 = $tokenNovo($idCoord1);
$tGestao2 = $tokenNovo($idCoord2);
$tComum1 = $tokenNovo($idCoord7);
$nomeCoord7 = (string) valor("SELECT nome_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord7]);
$nomeEscola1 = (string) valor("SELECT nome_escola FROM tb_escola WHERE id_escola = 1");

$r = post('escola/salvarContato.php', ['email_contato' => 'contato@escolaa.test', 'telefone_contato' => '(11) 99999-1111'], $tComum1);
verificar('coordenação (sem ser gestão) não altera o contato da escola: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/salvarContato.php', ['email_contato' => ' Contato@EscolaA.test ', 'telefone_contato' => '(11) 99999-1111'], $tGestao1);
verificar('a gestão da escola 1 cadastra o contato dela', $r['status'] === 200 && ($r['json']['dados']['email'] ?? '') === 'contato@escolaa.test'
    && ($r['json']['dados']['telefone'] ?? '') === '11999991111', $r['texto']);
$r = post('escola/salvarContato.php', ['email_contato' => 'contato@escolab.test', 'telefone_contato' => '11 99999-2222'], $tGestao2);
verificar('a gestão da escola 2 cadastra outro contato', $r['status'] === 200 && ($r['json']['dados']['telefone'] ?? '') === '11999992222', $r['texto']);
verificar('cada escola guarda o próprio contato, sem compartilhar',
    valor("SELECT email_contato || '|' || telefone_contato FROM tb_escola WHERE id_escola = 1") === 'contato@escolaa.test|11999991111'
    && valor("SELECT email_contato || '|' || telefone_contato FROM tb_escola WHERE id_escola = ?", [$escola2]) === 'contato@escolab.test|11999992222');
verificar('a tela Escola mostra o contato de cada uma', (post('escola/configuracao.php', [], $tComum1)['json']['dados']['contato']['email'] ?? '') === 'contato@escolaa.test'
    && (post('escola/configuracao.php', [], $tGestao2)['json']['dados']['contato']['email'] ?? '') === 'contato@escolab.test');
verificar('contato inválido: 422 (e-mail sem @, telefone sem DDD)', post('escola/salvarContato.php', ['email_contato' => 'sem-arroba'], $tGestao1)['status'] === 422
    && post('escola/salvarContato.php', ['telefone_contato' => '9999-1111'], $tGestao1)['status'] === 422);

$emailsAntes = count(emailsPara('resp.e@exemplo.test'));
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}. Teste de contato.',
    'destinos' => [['id_responsavel' => $respE, 'canal' => 'email'], ['id_responsavel' => $respA, 'canal' => 'whatsapp']],
    'chave' => 'contato-a-' . bin2hex(random_bytes(8))], $tGestao1);
$emailA = array_values(emailsPara('resp.e@exemplo.test'))[$emailsAntes] ?? [];
$whatsA = array_values(enviosWhatsapp('5511999990001'))[$whatsAntes] ?? [];
verificar('mensagem da escola 1: e-mail com "responder para" o contato da escola 1 e a assinatura com o telefone dela', $r['status'] === 200
    && ($emailA['reply_to'] ?? null) === 'contato@escolaa.test'
    && str_contains((string) ($emailA['texto'] ?? ''), "Contato da $nomeEscola1: (11) 99999-1111 · contato@escolaa.test.")
    && !str_contains((string) ($emailA['texto'] ?? ''), '99999-2222'), $emailA ?: $r['texto']);
verificar('...e o WhatsApp também leva o contato da escola 1', str_contains((string) ($whatsA['texto'] ?? ''), '(11) 99999-1111'), $whatsA);

$respZeca = (int) ($addResp($tGestao2, $zeca, gerarCpf(91), '(11) 97777-0091', 'Outro',
    ['email_responsavel' => 'resp.zeca@exemplo.test', 'canal_preferido' => 'email'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('notificacao/enviar.php', ['id_aluno' => $zeca, 'mensagem' => 'Olá, {responsavel}.',
    'destinos' => [['id_responsavel' => $respZeca, 'canal' => 'email']], 'chave' => 'contato-b-' . bin2hex(random_bytes(8))], $tGestao2);
$emailB = array_values(emailsPara('resp.zeca@exemplo.test'))[0] ?? [];
verificar('mensagem da escola 2: o contato da escola 2, nunca o da escola 1', $r['status'] === 200 && ($emailB['reply_to'] ?? null) === 'contato@escolab.test'
    && str_contains((string) ($emailB['texto'] ?? ''), '(11) 99999-2222') && !str_contains((string) ($emailB['texto'] ?? ''), 'escolaa'), $emailB ?: $r['texto']);

// Aviso automático (a cada entrada atrasada) da escola 2: o contato vem da turma do aluno.
post('escola/salvarConfiguracao.php', ['aviso_entrada_atrasada' => true], $tGestao2);
$diaZeca = null;
foreach ($diasLetivos as $diaLivre) {
    if ((int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ? AND cancelado_em IS NULL AND " . dia('dta_atraso') . " = ?::date", [$zeca, $diaLivre]) === 0) {
        $diaZeca = $diaLivre;
        break;
    }
}
$emailsZecaAntes = count(emailsPara('resp.zeca@exemplo.test'));
$r = $atraso($zeca, "$diaZeca 07:45", $tGestao2);
$avisoZeca = array_values(emailsPara('resp.zeca@exemplo.test'))[$emailsZecaAntes] ?? [];
verificar('aviso automático da escola 2 sai com o contato da escola 2', $r['status'] === 200 && ($avisoZeca['reply_to'] ?? null) === 'contato@escolab.test'
    && str_contains((string) ($avisoZeca['texto'] ?? ''), 'Contato da Escola Vizinha: (11) 99999-2222'), $avisoZeca ?: $r['texto']);

secao('Falha no envio: o motivo fica gravado e o sistema não finge que enviou');
$respRecusado = (int) ($addResp($tGestao1, $fabio, gerarCpf(92), '(11) 97777-0092', 'Outro',
    ['email_responsavel' => 'familia@recusado.test', 'canal_preferido' => 'email'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('notificacao/enviar.php', ['id_aluno' => $fabio, 'mensagem' => 'Olá, {responsavel}.',
    'destinos' => [['id_responsavel' => $respRecusado, 'canal' => 'email']], 'chave' => 'recusa-' . bin2hex(random_bytes(8))], $tGestao1);
$resultadoRecusa = $r['json']['dados']['resultados'][0] ?? [];
$idRecusada = (int) ($resultadoRecusa['id_notificacao'] ?? 0);
verificar('provedor recusou: "erro", com o código e a explicação do provedor, sem o endereço', $r['status'] === 200
    && ($resultadoRecusa['status'] ?? '') === 'erro' && str_contains((string) ($resultadoRecusa['erro'] ?? ''), 'HTTP 403')
    && str_contains((string) ($resultadoRecusa['erro'] ?? ''), 'testing emails')
    && !str_contains((string) ($resultadoRecusa['erro'] ?? ''), 'familia@recusado.test')
    && !str_contains((string) valor("SELECT erro_envio FROM tb_notificacao WHERE id_notificacao = ?", [$idRecusada]), 'recusado.test'), $r['texto']);
verificar('no banco: Erro, sem data de envio, com o motivo', valor("SELECT status_notificacao || '|' || (data_envio_notificacao IS NULL)::text
    || '|' || (erro_envio LIKE '%HTTP 403%')::text FROM tb_notificacao WHERE id_notificacao = ?", [$idRecusada]) === 'Erro|true|true');
$daLista = fn(int $id, string $token) => array_values(array_filter(post('notificacao/listarNotificacoes.php', ['por_pagina' => 100], $token)['json']['dados']['notificacoes'] ?? [],
    fn($n) => (int) $n['id_notificacao'] === $id))[0] ?? [];
$linhaRecusada = $daLista($idRecusada, $tGestao1);
verificar('a lista de notificações mostra por que falhou', str_contains((string) ($linhaRecusada['erro_envio'] ?? ''), 'HTTP 403')
    && ($linhaRecusada['status_notificacao'] ?? '') === 'erro' && array_key_exists('forma_envio', $linhaRecusada) && $linhaRecusada['forma_envio'] === null, $linhaRecusada);
$r = post('notificacao/reenviar.php', ['id_notificacao' => $idRecusada], $tGestao1);
verificar('tentar de novo e falhar de novo: continua "erro", com o motivo', ($r['json']['dados']['status'] ?? '') === 'erro'
    && str_contains((string) ($r['json']['dados']['erro'] ?? ''), 'HTTP 403'), $r['texto']);
$idAdmin = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'admin@escola.test'");
$r = post('admin/diagnosticoEnvio.php', [], $tokenNovo($idAdmin));
verificar('diagnóstico do envio (equipe): o que está configurado e o último erro do e-mail, sem nenhum segredo', $r['status'] === 200
    && ($r['json']['dados']['email']['configurado'] ?? null) === true && ($r['json']['dados']['whatsapp']['configurado'] ?? null) === true
    && ($r['json']['dados']['email_avisos']['separado'] ?? null) === true && ($r['json']['dados']['whatsapp']['webhook'] ?? null) === true
    && str_contains((string) ($r['json']['dados']['ultimos_30_dias']['email']['ultimo_erro'] ?? ''), 'HTTP 403')
    && !str_contains($r['texto'], 'token-email-somente-teste') && !str_contains($r['texto'], 'token-somente-teste'), $r['texto']);
verificar('diagnóstico do envio: outras contas não veem (404)', post('admin/diagnosticoEnvio.php', [], $tGestao1)['status'] === 404);
$tAdminEnvio = $tokenNovo($idAdmin);
$r = post('admin/testarEnvio.php', ['canal' => 'email', 'destino' => 'equipe-teste@escola.test'], $tAdminEnvio);
verificar('mensagem de teste por e-mail: o provedor aceita e ela sai pelo mesmo caminho dos avisos', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'enviado'
    && count(emailsComAssunto('equipe-teste@escola.test', 'Teste de envio')) === 1, $r['texto']);
$r = post('admin/testarEnvio.php', ['canal' => 'email', 'destino' => 'equipe@falha.test'], $tAdminEnvio);
verificar('mensagem de teste: provedor que falha volta "falhou", com o motivo e sem o destino', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'falhou' && str_contains((string) ($r['json']['dados']['motivo'] ?? ''), 'HTTP 500')
    && !str_contains($r['texto'], 'falha.test'), $r['texto']);
$r = post('admin/testarEnvio.php', ['canal' => 'whatsapp', 'destino' => '(11) 98888-1212'], $tAdminEnvio);
verificar('mensagem de teste por WhatsApp: sai para o número com 55', ($r['json']['dados']['resultado'] ?? '') === 'enviado'
    && count(enviosWhatsapp('5511988881212')) === 1, $r['texto']);
verificar('mensagem de teste: destino inválido é recusado (400)', post('admin/testarEnvio.php', ['canal' => 'whatsapp', 'destino' => '123'], $tAdminEnvio)['status'] === 400
    && post('admin/testarEnvio.php', ['canal' => 'sms', 'destino' => '11988881212'], $tAdminEnvio)['status'] === 400);
verificar('mensagem de teste: outras contas não veem (404)', post('admin/testarEnvio.php', ['canal' => 'email', 'destino' => 'x@escola.test'], $tGestao1)['status'] === 404);
verificar('mensagem de teste: não entra em Notificações', (int) valor("SELECT COUNT(*) FROM tb_notificacao WHERE mensagem LIKE 'Mensagem de teste do BioFrequência%'") === 0);
$r = post('notificacao/marcarEnviada.php', ['id_notificacao' => $idRecusada], $tComum1);
$linhaMarcada = $daLista($idRecusada, $tGestao1);
verificar('"avisado por fora": vira enviada, mas marcada como manual e com quem confirmou', $r['status'] === 200
    && ($linhaMarcada['status_notificacao'] ?? '') === 'enviada' && ($linhaMarcada['forma_envio'] ?? '') === 'manual'
    && ($linhaMarcada['confirmado_por'] ?? '') === $nomeCoord7, $linhaMarcada);
$idEnviadaPeloSistema = (int) valor("SELECT id_notificacao FROM tb_notificacao WHERE id_responsavel = ? AND status_notificacao = 'Enviado' ORDER BY id_notificacao DESC LIMIT 1", [$respZeca]);
verificar('enviada pelo provedor aparece como "sistema"', ($daLista($idEnviadaPeloSistema, $tGestao2)['forma_envio'] ?? '') === 'sistema');

secao('Cancelamento de registros, com histórico de auditoria');
$hugo = (int) ($novoAluno($tGestao1, $sala1, 'Hugo Teste')['json']['dados']['id_aluno'] ?? 0);
// Aluno "antigo" na escola, para os dias de aula da janela contarem.
$pdo->prepare("UPDATE tb_aluno SET criado_em = NOW() - INTERVAL '60 days' WHERE id_aluno = ?")->execute([$hugo]);
$dC = $diasLetivos[2];
$idAtrasoHugo = (int) ($atraso($hugo, "$dC 07:45", $tComum1)['json']['dados']['id_atraso'] ?? 0);
$idSaidaHugo = (int) ($saida($hugo, "$dC 10:00", $tGestao1)['json']['dados']['id_saida'] ?? 0);
verificar('preparo: entrada atrasada (pela coordenadora) e saída antecipada (pela gestão) do Hugo', $idAtrasoHugo > 0 && $idSaidaHugo > 0, [$idAtrasoHugo, $idSaidaHugo]);
$atrasosNoIndicador = fn() => (int) (post('user/historicoAluno.php', ['id_aluno' => $hugo], $tGestao1)['json']['dados']['indicador']['atrasos'] ?? -1);
$antesDoCancelamento = $atrasosNoIndicador();

$cancelar = fn(string $tipo, int $id, string $token, ?string $motivo = 'Registro feito por engano') => post('registro/remover.php',
    ['tipo' => $tipo, 'id' => $id] + ($motivo === null ? [] : ['motivo' => $motivo]), $token);
$restaurar = fn(string $tipo, int $id, string $token) => post('registro/restaurar.php', ['tipo' => $tipo, 'id' => $id, 'motivo' => 'Cancelado por engano'], $token);
verificar('a coordenação não cancela registro de outra pessoa: 403', $cancelar('saida', $idSaidaHugo, $tComum1)['status'] === 403);
verificar('outra escola não cancela: 404', $cancelar('atraso', $idAtrasoHugo, $tGestao2)['status'] === 404);
verificar('tipo desconhecido: 422', $cancelar('falta', $idAtrasoHugo, $tGestao1)['status'] === 422);
$r = $cancelar('atraso', $idAtrasoHugo, $tComum1, 'Aluno errado');
verificar('quem registrou desfaz nos primeiros minutos', $r['status'] === 200
    && ($r['json']['dados']['cancelados'] ?? []) === [['tipo' => 'atraso', 'id' => $idAtrasoHugo]], $r['texto']);
$linhaAtraso = sql("SELECT cancelado_em, cancelado_por, motivo_cancelamento FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoHugo])[0] ?? [];
verificar('nada é apagado: o registro fica, cancelado, com quem, quando e o motivo', !empty($linhaAtraso['cancelado_em'])
    && (int) ($linhaAtraso['cancelado_por'] ?? 0) === $idCoord7 && ($linhaAtraso['motivo_cancelamento'] ?? '') === 'Aluno errado', $linhaAtraso);
$auditoria = sql("SELECT acao, id_coordenacao, motivo, antes->>'cancelado_em' AS antes_cancelado, depois->>'cancelado_em' AS depois_cancelado,
    antes->>'id_atraso' AS id_antes FROM tb_auditoria_registro WHERE tipo = 'atraso' AND id_registro = ?", [$idAtrasoHugo]);
verificar('auditoria: quem fez, qual registro, quando e como estava antes', count($auditoria) === 1 && $auditoria[0]['acao'] === 'cancelar'
    && (int) $auditoria[0]['id_coordenacao'] === $idCoord7 && $auditoria[0]['antes_cancelado'] === null && $auditoria[0]['depois_cancelado'] !== null
    && (int) $auditoria[0]['id_antes'] === $idAtrasoHugo && $auditoria[0]['motivo'] === 'Aluno errado', $auditoria);
$apagou = true;
try {
    $pdo->exec("DELETE FROM tb_auditoria_registro");
} catch (PDOException $e) {
    $apagou = false;
}
$alterou = true;
try {
    $pdo->exec("UPDATE tb_auditoria_registro SET motivo = 'mudado'");
} catch (PDOException $e) {
    $alterou = false;
}
verificar('o histórico de auditoria só aceita inclusões (o banco recusa UPDATE e DELETE)', !$apagou && !$alterou);
verificar('o cancelado sai do indicador do aluno (alertas e avisos)', $antesDoCancelamento === 1 && $atrasosNoIndicador() === 0, [$antesDoCancelamento, $atrasosNoIndicador()]);

$doHugo = fn(array $registros) => array_values(array_filter($registros, fn($x) => (int) $x['id_aluno'] === $hugo));
$r = post('registro/listar.php', ['data' => $dC], $tGestao1);
verificar('o cancelado sai da lista do dia', array_column($doHugo($r['json']['dados']['registros'] ?? []), 'tipo') === ['saida'], $r['texto']);
$r = post('registro/listar.php', ['data' => $dC, 'incluir_cancelados' => true], $tComum1);
$canceladoNaLista = array_values(array_filter($doHugo($r['json']['dados']['registros'] ?? []), fn($x) => $x['tipo'] === 'atraso'))[0] ?? [];
verificar('com incluir_cancelados: aparece marcado, com quem cancelou e o motivo, e sem poder cancelar de novo', ($canceladoNaLista['cancelado'] ?? false) === true
    && ($canceladoNaLista['cancelado_por'] ?? '') === $nomeCoord7 && ($canceladoNaLista['motivo_cancelamento'] ?? '') === 'Aluno errado'
    && ($canceladoNaLista['pode_cancelar'] ?? true) === false && ($r['json']['dados']['pode_restaurar'] ?? true) === false, $canceladoNaLista);
$r = post('user/historicoAluno.php', ['id_aluno' => $hugo, 'data_inicio' => $dC, 'data_fim' => $dC, 'incluir_cancelados' => true], $tGestao1);
verificar('a ficha do aluno guarda o histórico: o cancelado aparece, marcado', count($r['json']['dados']['atrasos'] ?? []) === 1
    && ($r['json']['dados']['atrasos'][0]['cancelado'] ?? false) === true && ($r['json']['dados']['pode_restaurar'] ?? false) === true, $r['texto']);

$r = $atraso($hugo, "$dC 07:50", $tComum1);
$idAtrasoHugo2 = (int) ($r['json']['dados']['id_atraso'] ?? 0);
verificar('com o errado cancelado, o certo pode ser lançado no mesmo dia', $r['status'] === 200 && $idAtrasoHugo2 > 0 && $idAtrasoHugo2 !== $idAtrasoHugo, $r['texto']);
verificar('só a gestão restaura: 403 para a coordenação', $restaurar('atraso', $idAtrasoHugo, $tComum1)['status'] === 403);
verificar('restaurar com outro ativo no mesmo dia: 409', $restaurar('atraso', $idAtrasoHugo, $tGestao1)['status'] === 409);
verificar('cancelar de novo um cancelado: 409', $cancelar('atraso', $idAtrasoHugo, $tGestao1)['status'] === 409);
$pdo->prepare("UPDATE tb_atraso SET criado_em = NOW() - INTERVAL '2 days' WHERE id_atraso = ?")->execute([$idAtrasoHugo2]);
$r = $cancelar('atraso', $idAtrasoHugo2, $tComum1);
verificar('no outro dia, quem registrou não cancela mais: 403 explicando o prazo', $r['status'] === 403
    && str_contains($r['json']['mensagem'] ?? '', 'prazo'), $r['texto']);
verificar('a gestão cancela a qualquer momento', $cancelar('atraso', $idAtrasoHugo2, $tGestao1, 'Lançado em dobro')['status'] === 200);
$r = $restaurar('atraso', $idAtrasoHugo, $tGestao1);
verificar('a gestão restaura o primeiro: volta a contar, e a restauração também vai para a auditoria', $r['status'] === 200
    && valor("SELECT cancelado_em IS NULL FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoHugo]) === true
    && (int) valor("SELECT count(*) FROM tb_auditoria_registro WHERE tipo = 'atraso' AND id_registro = ? AND acao = 'restaurar'", [$idAtrasoHugo]) === 1
    && $atrasosNoIndicador() === 1, $r['texto']);
$r = post('registro/historicoCorrecoes.php', ['id_aluno' => $hugo], $tGestao1);
$correcoes = $r['json']['dados']['correcoes'] ?? [];
verificar('histórico de correções (gestão): cada ação, quem fez, quando, o motivo e o registro', $r['status'] === 200 && count($correcoes) === 3
    && ($correcoes[0]['acao'] ?? '') === 'restaurar' && ($correcoes[2]['feito_por'] ?? '') === $nomeCoord7
    && ($correcoes[2]['motivo'] ?? '') === 'Aluno errado' && !empty($correcoes[2]['antes']['momento']) && ($correcoes[2]['antes']['cancelado'] ?? true) === false
    && ($correcoes[2]['depois']['cancelado'] ?? false) === true && ($correcoes[2]['registrado_por'] ?? '') === $nomeCoord7, $r['texto']);
verificar('histórico de correções: só a gestão (403 para a coordenação)', post('registro/historicoCorrecoes.php', [], $tComum1)['status'] === 403);

// Presença cancelada leva junto a entrada atrasada que ela gerou.
$r = post('presenca/registrar.php', ['id_aluno' => $hugo, 'metodo' => 'manual'], $tGestao1);
$idPresencaHugo = (int) ($r['json']['dados']['presenca']['id_presenca'] ?? 0);
$momentoPresenca = (string) valor("SELECT registrada_em FROM tb_presenca WHERE id_presenca = ?", [$idPresencaHugo]);
$derivadosAtivos = fn() => (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ? AND origem = 'presenca' AND cancelado_em IS NULL
    AND " . dia('dta_atraso') . " = " . dia('?::timestamp'), [$hugo, $momentoPresenca]);
if ($derivadosAtivos() === 0) {
    // Fora do horário da turma a presença não vira atraso sozinha; aqui o
    // teste cria a entrada atrasada "da presença" para conferir a cascata.
    $pdo->prepare("INSERT INTO tb_atraso (id_aluno, id_coordenacao, dta_atraso, origem, observacao_atraso) VALUES (?, ?, ?, 'presenca', 'Pela presença')")
        ->execute([$hugo, $idCoord1, $momentoPresenca]);
}
$r = $cancelar('presenca', $idPresencaHugo, $tGestao1, 'Reconhecimento apontou o aluno errado');
$tiposCancelados = array_column($r['json']['dados']['cancelados'] ?? [], 'tipo');
verificar('cancelar a presença cancela junto a entrada atrasada que ela gerou (e audita as duas)', $r['status'] === 200
    && $tiposCancelados[0] === 'presenca' && in_array('atraso', $tiposCancelados, true) && $derivadosAtivos() === 0
    && (int) valor("SELECT count(*) FROM tb_auditoria_registro WHERE tipo = 'presenca' AND id_registro = ?", [$idPresencaHugo]) === 1, $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $hugo, 'metodo' => 'manual'], $tGestao1);
verificar('a presença cancelada não impede a presença certa do mesmo dia', $r['status'] === 201
    && (int) ($r['json']['dados']['presenca']['id_presenca'] ?? 0) !== $idPresencaHugo, $r['texto']);
$presentesHugo = array_values(array_filter(post('presenca/listar.php', [], $tGestao1)['json']['dados']['presentes'] ?? [], fn($p) => (int) $p['id_aluno'] === $hugo));
verificar('a lista de presenças mostra só a ativa, e a gestão pode cancelá-la', count($presentesHugo) === 1 && ($presentesHugo[0]['pode_cancelar'] ?? false) === true);

secao('Reconhecimento facial: só grava com certeza; na dúvida, pede confirmação');
$lara = (int) ($novoAluno($tGestao1, $sala1, 'Lara Facial')['json']['dados']['id_aluno'] ?? 0);
$kaio = (int) ($novoAluno($tGestao1, $sala1, 'Kaio Facial')['json']['dados']['id_aluno'] ?? 0);
post('biometria/consentimento.php', ['id_aluno' => $lara, 'nome_responsavel' => 'Mãe da Lara'], $tGestao1);
post('biometria/consentimento.php', ['id_aluno' => $kaio, 'nome_responsavel' => 'Pai do Kaio'], $tGestao1);
$rostoLara = $vetor(404);
$rostoKaio = $vetor(505);
verificar('cadastrar o rosto da Lara e do Kaio', $cadastrarFacial($lara, [$variacao($rostoLara, 21), $variacao($rostoLara, 22), $variacao($rostoLara, 23)], $tGestao1)['status'] === 200
    && $cadastrarFacial($kaio, [$variacao($rostoKaio, 31), $variacao($rostoKaio, 32)], $tGestao1)['status'] === 200);
$identificarFotos = fn(array $fotos, string $token) => post('biometria/identificarFacial.php', ['embeddings' => $fotos, 'modelo' => 'faceapi-resnet34-128'], $token);
$confirmarIdentificacao = fn(int $id, bool $sim, string $token) => post('biometria/confirmarIdentificacao.php', ['id_identificacao' => $id, 'confirmar' => $sim], $token);
// Uma foto "a 0,42 do rosto" (luz ruim, ângulo): parece, mas sem certeza.
$poucoParecida = function (array $base, int $semente) use ($vetor): array {
    $direcao = $vetor($semente);
    return array_map(fn($x, $d) => $x + 0.42 * $d, $base, $direcao);
};
$presencasDe = fn(int $aluno) => (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ? AND cancelado_em IS NULL", [$aluno]);

$r = $identificarFotos([$poucoParecida($rostoLara, 601), $poucoParecida($rostoLara, 602)], $tComum1);
$confirmacao = $r['json']['dados']['confirmacao'] ?? [];
$idIncerta = (int) ($confirmacao['id_identificacao'] ?? 0);
verificar('semelhança sem certeza: NÃO grava presença; devolve o candidato para quem está no tablet confirmar', $r['status'] === 200
    && ($r['json']['dados']['reconhecido'] ?? null) === false && ($confirmacao['aluno']['id_aluno'] ?? 0) === $lara
    && $presencasDe($lara) === 0 && !empty($confirmacao['motivo']), $r['texto']);
$tentativa = sql("SELECT situacao, id_candidato, id_aluno, amostras FROM tb_identificacao_biometrica WHERE id_identificacao = ?", [$idIncerta])[0] ?? [];
verificar('a tentativa fica registrada como incerta, com o candidato, sem aluno reconhecido e sem dado biométrico', ($tentativa['situacao'] ?? '') === 'incerto'
    && (int) ($tentativa['id_candidato'] ?? 0) === $lara && $tentativa['id_aluno'] === null && (int) ($tentativa['amostras'] ?? 0) === 2, $tentativa);
verificar('outra conta não confirma a tentativa de quem está no tablet: 409', $confirmarIdentificacao($idIncerta, true, $tGestao1)['status'] === 409);
$r = $confirmarIdentificacao($idIncerta, true, $tComum1);
verificar('"Sim, é a Lara": grava a presença dela, como facial', $r['status'] === 200 && ($r['json']['dados']['aluno']['id_aluno'] ?? 0) === $lara
    && $presencasDe($lara) === 1 && valor("SELECT situacao FROM tb_identificacao_biometrica WHERE id_identificacao = ?", [$idIncerta]) === 'confirmado'
    && valor("SELECT metodo FROM tb_presenca WHERE id_aluno = ? AND cancelado_em IS NULL", [$lara]) === 'facial', $r['texto']);
verificar('confirmar de novo: 409 (não grava duas vezes)', $confirmarIdentificacao($idIncerta, true, $tComum1)['status'] === 409 && $presencasDe($lara) === 1);

$r = $identificarFotos([$poucoParecida($rostoKaio, 701), $poucoParecida($rostoKaio, 702)], $tComum1);
$idRecusa = (int) ($r['json']['dados']['confirmacao']['id_identificacao'] ?? 0);
$r = $confirmarIdentificacao($idRecusa, false, $tComum1);
verificar('"Não é": nada é gravado e a tentativa fica como recusada', $r['status'] === 200 && ($r['json']['dados']['registrado'] ?? null) === false
    && $presencasDe($kaio) === 0 && valor("SELECT situacao FROM tb_identificacao_biometrica WHERE id_identificacao = ?", [$idRecusa]) === 'recusado', $r['texto']);
$r = $identificarFotos([$poucoParecida($rostoKaio, 703), $poucoParecida($rostoKaio, 704)], $tComum1);
$idVencida = (int) ($r['json']['dados']['confirmacao']['id_identificacao'] ?? 0);
$pdo->prepare("UPDATE tb_identificacao_biometrica SET criado_em = NOW() - INTERVAL '5 minutes' WHERE id_identificacao = ?")->execute([$idVencida]);
verificar('confirmação depois do prazo: 409, nada gravado', $idVencida > 0 && $confirmarIdentificacao($idVencida, true, $tComum1)['status'] === 409 && $presencasDe($kaio) === 0);
$r = $identificarFotos([$variacao($rostoLara, 41), $variacao($rostoKaio, 42)], $tComum1);
verificar('fotos que apontam alunos diferentes: não reconhecido, sem candidato, nada gravado', $r['status'] === 200
    && ($r['json']['dados']['reconhecido'] ?? null) === false && !isset($r['json']['dados']['confirmacao']) && $presencasDe($kaio) === 0, $r['texto']);
verificar('mais de 3 fotos: 422', $identificarFotos(array_fill(0, 4, $rostoKaio), $tComum1)['status'] === 422);

$r = $identificarFotos([$variacao($rostoKaio, 43), $variacao($rostoKaio, 44)], $tComum1);
$idPresencaKaio = (int) ($r['json']['dados']['presenca']['id_presenca'] ?? 0);
verificar('duas fotos que concordam, com semelhança alta: grava sozinho e oferece desfazer', $r['status'] === 200
    && ($r['json']['dados']['reconhecido'] ?? null) === true && ($r['json']['dados']['aluno']['id_aluno'] ?? 0) === $kaio
    && ($r['json']['dados']['pode_desfazer'] ?? null) === true && $idPresencaKaio > 0, $r['texto']);
verificar('a tentativa reconhecida aponta a presença que gerou', (int) valor("SELECT id_presenca FROM tb_identificacao_biometrica
    WHERE situacao = 'reconhecido' AND id_aluno = ? ORDER BY id_identificacao DESC LIMIT 1", [$kaio]) === $idPresencaKaio);
$r = $cancelar('presenca', $idPresencaKaio, $tComum1, 'Não era o Kaio');
verificar('"Não é este aluno" logo depois: quem estava no tablet desfaz a presença', $r['status'] === 200 && $presencasDe($kaio) === 0, $r['texto']);
$r = $identificar($variacao($rostoKaio, 45), $tComum1);
verificar('app antigo (uma foto em "embedding"): continua reconhecendo quando a semelhança é alta', $r['status'] === 200
    && ($r['json']['dados']['reconhecido'] ?? null) === true && ($r['json']['dados']['aluno']['id_aluno'] ?? 0) === $kaio
    && ($r['json']['dados']['presenca']['nova'] ?? null) === true, $r['texto']);

// ------------------------------------------------------------ fim do ano letivo
secao('Encerrar o ano letivo e alunos que saíram');
$tGestao1 = $tokenNovo($idCoord1);
$turmaAno = fn(string $nome) => (int) (post('user/addSala.php', ['nome_sala' => $nome, 'periodo_sala' => 'Matutino',
    'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $tGestao1)['json']['dados']['id_sala'] ?? 0);
[$sala8, $sala9] = [$turmaAno('8º Ano Letivo'), $turmaAno('9º Ano Letivo')];
$alunoAno = fn(int $sala, string $nome) => (int) ($novoAluno($tGestao1, $sala, $nome)['json']['dados']['id_aluno'] ?? 0);
[$olga, $paulo, $quel] = [$alunoAno($sala8, 'Olga Passa'), $alunoAno($sala8, 'Paulo Repete'), $alunoAno($sala8, 'Quel Transferida')];
$rita = $alunoAno($sala9, 'Rita Formanda');
verificar('turmas e alunos do fim do ano criados', $sala8 > 0 && $sala9 > 0 && min($olga, $paulo, $quel, $rita) > 0);
sql("INSERT INTO tb_biometria_digital (id_aluno, dedo, template, formato, id_coordenacao) VALUES (?, 'indicador_direito', 'cifrado-de-teste', 'ISO 19794-2', ?)", [$quel, $idCoord1]);

$r = post('escola/anoLetivo.php', [], $tComum1);
verificar('coordenação (sem gestão) não encerra o ano: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/anoLetivo.php', [], $tGestao1);
$turmaNaTela = array_values(array_filter($r['json']['dados']['turmas'] ?? [], fn($t) => $t['id_sala'] === $sala8));
verificar('a gestão vê as turmas com os alunos ativos', $r['status'] === 200 && count($turmaNaTela) === 1
    && array_column($turmaNaTela[0]['alunos'], 'id_aluno') === [$olga, $paulo, $quel], $r['texto']);
$r = post('escola/encerrarAnoLetivo.php', ['turmas' => [['id_sala' => $sala2, 'destino' => 'concluiu']]], $tGestao1);
verificar('turma de outra escola no encerramento: 422', $r['status'] === 422, $r['texto']);
$r = post('escola/encerrarAnoLetivo.php', [
    'turmas' => [['id_sala' => $sala8, 'destino' => $sala9], ['id_sala' => $sala9, 'destino' => 'concluiu']],
    'excecoes' => [['id_aluno' => $paulo, 'destino' => 'manter'], ['id_aluno' => $quel, 'destino' => 'transferido']],
], $tGestao1);
verificar('encerrar o ano: 8º -> 9º, o 9º conclui, quem repete fica e a transferida sai', $r['status'] === 200
    && ($r['json']['dados']['movidos'] ?? null) === 1 && ($r['json']['dados']['sairam'] ?? null) === 2
    && ($r['json']['dados']['biometrias_apagadas'] ?? null) === 1, $r['texto']);
verificar('no banco: Olga no 9º, Paulo no 8º, Rita concluiu e Quel transferida (com a data)',
    (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$olga]) === $sala9
    && (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$paulo]) === $sala8
    && valor("SELECT situacao_aluno FROM tb_aluno WHERE id_aluno = ?", [$rita]) === 'concluiu'
    && valor("SELECT situacao_aluno || '|' || (saiu_em IS NOT NULL) FROM tb_aluno WHERE id_aluno = ?", [$quel]) === 'transferido|true');
verificar('a biometria de quem saiu é apagada', (int) valor("SELECT count(*) FROM tb_biometria_digital WHERE id_aluno = ?", [$quel]) === 0);
$r = post('user/filtroAluno.php', ['pagina' => 1, 'por_pagina' => 500], $tGestao1);
$idsNaLista = array_column($r['json']['dados']['alunos'] ?? [], 'id_aluno');
verificar('quem saiu some da lista de alunos; quem ficou continua', in_array($olga, $idsNaLista, true) && in_array($paulo, $idsNaLista, true)
    && !in_array($rita, $idsNaLista, true) && !in_array($quel, $idsNaLista, true), $r['texto']);
$r = post('biometria/alunos.php', [], $tGestao1);
verificar('quem saiu some do app de biometria', $r['status'] === 200
    && !in_array($rita, array_map('intval', array_column($r['json']['dados'] ?? [], 'id_aluno')), true), $r['texto']);
$r = post('user/listarSalas.php', [], $tGestao1);
$contagem9 = array_values(array_filter($r['json']['dados'] ?? [], fn($t) => (int) $t['id_sala'] === $sala9));
verificar('a contagem da turma conta só os ativos (Olga no 9º)', (int) ($contagem9[0]['total_alunos'] ?? -1) === 1, $r['texto']);
$r = $atraso($rita, "$d1 07:40", $tGestao1);
verificar('registrar entrada atrasada de quem saiu: 409 com o motivo', $r['status'] === 409 && str_contains($r['json']['mensagem'] ?? '', 'saiu da escola'), $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $rita], $tGestao1);
verificar('a ficha de quem saiu continua aberta, com a situação', $r['status'] === 200
    && ($r['json']['dados']['aluno']['situacao_aluno'] ?? '') === 'concluiu' && !empty($r['json']['dados']['aluno']['saiu_em']), $r['texto']);
$r = post('user/exAlunos.php', [], $tGestao1);
verificar('lista de quem saiu: Rita e Quel', $r['status'] === 200
    && array_diff([$rita, $quel], array_column($r['json']['dados']['alunos'] ?? [], 'id_aluno')) === [], $r['texto']);
$r = post('user/exAlunos.php', ['busca' => 'rita'], $tGestao1);
verificar('busca na lista de quem saiu', array_column($r['json']['dados']['alunos'] ?? [], 'id_aluno') === [$rita], $r['texto']);
$r = post('user/exAlunos.php', [], $t2);
verificar('outra escola não vê os ex-alunos desta', ($r['json']['dados']['total_registros'] ?? -1) === 0, $r['texto']);
$r = post('user/situacaoAluno.php', ['id_aluno' => $rita, 'situacao' => 'ativo'], $tComum1);
verificar('coordenação (sem gestão) não traz aluno de volta: 403', $r['status'] === 403, $r['texto']);
$r = post('user/situacaoAluno.php', ['id_aluno' => $rita, 'situacao' => 'ativo'], $tGestao1);
verificar('a gestão traz a Rita de volta', $r['status'] === 200
    && valor("SELECT situacao_aluno || '|' || (saiu_em IS NULL) FROM tb_aluno WHERE id_aluno = ?", [$rita]) === 'ativo|true', $r['texto']);
verificar('trazer de volta quem já está ativo: 409', post('user/situacaoAluno.php', ['id_aluno' => $rita, 'situacao' => 'ativo'], $tGestao1)['status'] === 409);
$r = post('user/situacaoAluno.php', ['id_aluno' => $zeca, 'situacao' => 'transferido'], $tGestao1);
verificar('retirar aluno de outra escola: 404', $r['status'] === 404, $r['texto']);
$r = post('user/situacaoAluno.php', ['id_aluno' => $rita, 'situacao' => 'apagado'], $tGestao1);
verificar('situação estranha: 422', $r['status'] === 422, $r['texto']);

// ------------------------------------------------------------ resumo periódico
secao('Resumo periódico às famílias');
$chaveAgendador = getenv('AGENDADOR_CHAVE') ?: '';
$resumo = fn(?string $chave, array $corpo = []) => post('notificacao/resumoPeriodico.php', $corpo, null, $chave === null ? [] : ["X-Chave-Agendador: $chave"]);
verificar('resumo sem a chave do agendador: 401', $resumo(null)['status'] === 401);
verificar('resumo com a chave errada: 401', $resumo('chave-errada-mas-comprida')['status'] === 401);
// A Carla teve entrada atrasada em $d6: a segunda-feira seguinte manda o
// resumo da semana dela para a responsável E (e-mail) e a A (WhatsApp).
$segunda = (new DateTimeImmutable($d6))->modify('next monday')->format('Y-m-d');
$terca = (new DateTimeImmutable($segunda))->modify('+1 day')->format('Y-m-d');
$r = $resumo($chaveAgendador, ['data' => $terca]);
verificar('resumo numa terça: nenhuma escola no dia', $r['status'] === 200 && ($r['json']['dados']['escolas'] ?? null) === 0, $r['texto']);
$r = $resumo($chaveAgendador, ['data' => $segunda]);
verificar('resumo na segunda: manda para quem teve registro na semana', $r['status'] === 200
    && ($r['json']['dados']['alunos'] ?? 0) >= 1 && ($r['json']['dados']['enviados'] ?? 0) >= 1, $r['texto']);
$resumoCarla = array_values(array_filter(emailsPara('resp.e@exemplo.test'), fn($m) => str_contains((string) ($m['texto'] ?? ''), 'resumo de Carla Teste')));
verificar('o e-mail do resumo chega à responsável, com a contagem da semana', count($resumoCarla) === 1
    && str_contains((string) $resumoCarla[0]['texto'], 'entrada'), $resumoCarla);
verificar('o resumo fica nas notificações como "resumo"',
    (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'resumo' AND status_notificacao = 'Enviado'", [$carla]) >= 1);
$r = $resumo($chaveAgendador, ['data' => $segunda]);
verificar('o agendador rodando de novo no mesmo dia não manda outra vez', $r['status'] === 200
    && ($r['json']['dados']['enviados'] ?? -1) === 0 && ($r['json']['dados']['repetidos'] ?? 0) >= 1, $r['texto']);
$r = post('escola/salvarConfiguracao.php', ['resumo_periodico' => 'desligado'], $tGestao1);
verificar('a gestão desliga o resumo', $r['status'] === 200 && ($r['json']['dados']['resumo_periodico'] ?? '') === 'desligado', $r['texto']);
$proxima = (new DateTimeImmutable($segunda))->modify('+7 days')->format('Y-m-d');
$antesResumo = (int) valor("SELECT count(*) FROM tb_notificacao WHERE tipo_aviso = 'resumo' AND id_aluno = ?", [$carla]);
$resumo($chaveAgendador, ['data' => $proxima]);
verificar('com o resumo desligado, a escola não manda nada',
    (int) valor("SELECT count(*) FROM tb_notificacao WHERE tipo_aviso = 'resumo' AND id_aluno = ?", [$carla]) === $antesResumo);

secao('Avisos pelo número e pelo e-mail do BioFrequência');
$r = post('escola/canais.php', [], $tComum1);
verificar('a escola vê os canais do BioFrequência e o e-mail para respostas, sem nada de provedor', $r['status'] === 200
    && ($r['json']['dados']['canais'] ?? null) === ['whatsapp' => true, 'email' => true]
    && ($r['json']['dados']['email_respostas'] ?? '') === 'contato@escolaa.test' && ($r['json']['dados']['pode_editar'] ?? true) === false
    && !array_key_exists('sistema', $r['json']['dados'] ?? []) && !array_key_exists('chave_servidor', $r['json']['dados'] ?? []), $r['texto']);
verificar('a configuração de provedor por escola não existe mais (404)', post('escola/salvarCanal.php', ['canal' => 'email', 'provedor' => 'brevo',
    'remetente' => 'sec@escola1.test', 'credencial' => 'xkeysib-' . bin2hex(random_bytes(16))], $tGestao1)['status'] === 404
    && post('escola/testarCanal.php', ['canal' => 'email', 'destino' => 'x@escola.test'], $tGestao1)['status'] === 404);
// Um canal próprio guardado antes da mudança fica no banco, sem uso.
$pdo->prepare("INSERT INTO tb_canal_envio (id_escola, canal, provedor, remetente, credencial_cifrada) VALUES (1, 'email', 'brevo', 'antigo@escola1.test', 'gcm1:x')
    ON CONFLICT (id_escola, canal) DO NOTHING")->execute();
$antesE = count(emailsPara('resp.e@exemplo.test'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}.',
    'destinos' => [['id_responsavel' => $respE, 'canal' => 'email']], 'chave' => 'canal-antigo-' . bin2hex(random_bytes(8))], $tGestao1);
$saiuAvisos = array_values(emailsPara('resp.e@exemplo.test'))[$antesE] ?? [];
$idSaiuAvisos = (int) ($r['json']['dados']['resultados'][0]['id_notificacao'] ?? 0);
verificar('com um canal antigo guardado, o aviso sai pela conta dos avisos, com resposta para a escola', $r['status'] === 200
    && str_ends_with((string) ($saiuAvisos['from'] ?? ''), '<avisos@biofrequencia.test>') && ($saiuAvisos['reply_to'] ?? '') === 'contato@escolaa.test'
    && (int) valor("SELECT count(*) FROM tb_canal_envio WHERE id_escola = 1") === 1, $saiuAvisos ?: $r['texto']);
verificar('a notificação guarda por onde saiu (o e-mail dos avisos)', ($daLista($idSaiuAvisos, $tGestao1)['remetente_envio'] ?? '') === 'avisos@biofrequencia.test');

// Webhook do WhatsApp: o SAIR dos responsáveis.
$segredoMeta = (string) getenv('WHATSAPP_APP_SECRET');
$tokenMeta = (string) getenv('WHATSAPP_WEBHOOK_VERIFY_TOKEN');
$r = req('GET', 'notificacao/whatsappWebhook.php?hub.mode=subscribe&hub.verify_token=' . rawurlencode($tokenMeta) . '&hub.challenge=desafio123');
verificar('webhook: a Meta confirma o endereço com o token certo', $r['status'] === 200 && $r['texto'] === 'desafio123', $r['texto']);
verificar('webhook: token errado é recusado (403)',
    req('GET', 'notificacao/whatsappWebhook.php?hub.mode=subscribe&hub.verify_token=errado&hub.challenge=1')['status'] === 403);
$saida = json_encode(['object' => 'whatsapp_business_account', 'entry' => [['changes' => [['field' => 'messages', 'value' => ['messages' => [
    ['from' => '5511999990001', 'type' => 'text', 'text' => ['body' => 'Sair']],
]]]]]]]);
verificar('webhook: aviso sem a assinatura da Meta é recusado (401) e não descadastra', req('POST', 'notificacao/whatsappWebhook.php', $saida)['status'] === 401
    && req('POST', 'notificacao/whatsappWebhook.php', $saida, null, ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $saida, 'outro')])['status'] === 401
    && (int) valor("SELECT count(*) FROM tb_descadastro_whatsapp") === 0);
$r = req('POST', 'notificacao/whatsappWebhook.php', $saida, null, ['X-Hub-Signature-256: sha256=' . hash_hmac('sha256', $saida, $segredoMeta)]);
verificar('webhook: SAIR assinado descadastra o telefone (só o hash fica guardado)', $r['status'] === 200
    && ($r['json']['dados']['descadastrados'] ?? 0) === 1
    && valor("SELECT telefone_hash FROM tb_descadastro_whatsapp") === hash('sha256', '5511999990001'), $r['texto']);
$antesA = count(enviosWhatsapp('5511999990001'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'descadastrado-' . bin2hex(random_bytes(8))], $tGestao1);
verificar('quem respondeu SAIR não recebe mais pelo WhatsApp: erro explicado, nada sai', ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'erro'
    && str_contains((string) ($r['json']['dados']['resultados'][0]['erro'] ?? ''), 'SAIR') && count(enviosWhatsapp('5511999990001')) === $antesA, $r['texto']);
// Os testes seguintes mandam de novo para este número.
$pdo->exec("DELETE FROM tb_descadastro_whatsapp");


secao('LGPD: aceites, descadastro do e-mail, consentimento, exportação, anonimização e pedidos');
$docAtual = fn(string $documento, string $versao = '2026-12-rascunho-1') => ['documento' => $documento, 'versao' => $versao,
    'hash_sha256' => hash('sha256', "texto de $documento")];
$r = post('conta/perfil.php', [], $tComum1);
verificar('aceites: com TERMOS_ATIVOS desligado, nada fica pendente', $r['status'] === 200
    && ($r['json']['dados']['termos_ativos'] ?? null) === false && ($r['json']['dados']['aceites_pendentes'] ?? null) === [], $r['texto']);
$r = post('conta/aceitar.php', ['aceites' => [$docAtual('termos-de-uso'), $docAtual('politica-de-privacidade'), $docAtual('acordo-tratamento-dados')]],
    $tGestao1, ['User-Agent: Navegador de teste']);
$aceiteGravado = sql("SELECT documento, versao, hash_sha256, ip, user_agent, id_escola FROM tb_aceite_documento WHERE id_coordenacao = ? ORDER BY documento", [$idCoord1]);
verificar('aceites: a gestão aceita os três documentos; fica a versão, o hash, o IP e o navegador', $r['status'] === 200
    && count($aceiteGravado) === 3 && $aceiteGravado[0]['documento'] === 'acordo-tratamento-dados'
    && $aceiteGravado[1]['hash_sha256'] === hash('sha256', 'texto de politica-de-privacidade') && $aceiteGravado[1]['user_agent'] === 'Navegador de teste'
    && $aceiteGravado[1]['ip'] !== null && (int) $aceiteGravado[1]['id_escola'] === 1, $aceiteGravado ?: $r['texto']);
verificar('aceites: a coordenação não aceita o acordo da gestão (422); versão antiga pede recarregar (409); lista vazia (422)',
    post('conta/aceitar.php', ['aceites' => [$docAtual('acordo-tratamento-dados')]], $tComum1)['status'] === 422
    && post('conta/aceitar.php', ['aceites' => [$docAtual('termos-de-uso', '2020-01')]], $tComum1)['status'] === 409
    && post('conta/aceitar.php', ['aceites' => []], $tComum1)['status'] === 422);
$r = post('conta/aceites.php', [], $tGestao1);
verificar('"Meus aceites": os aceites da conta com data UTC e as versões atuais', $r['status'] === 200
    && count($r['json']['dados']['aceites'] ?? []) === 3 && preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', (string) ($r['json']['dados']['aceites'][0]['aceito_em'] ?? '')) === 1
    && count($r['json']['dados']['documentos'] ?? []) === 3 && count(post('conta/aceites.php', [], $tComum1)['json']['dados']['documentos'] ?? []) === 2, $r['texto']);
$recusado = false;
try { $pdo->exec("UPDATE tb_aceite_documento SET versao = 'x'"); } catch (PDOException $e) { $recusado = true; }
verificar('aceites: a tabela só aceita inclusões (UPDATE recusado pelo banco)', $recusado);
$r = naApiComCobranca(fn() => post('conta/perfil.php', [], $tComum1));
verificar('aceites: com TERMOS_ATIVOS ligado, a conta vê os dois documentos pendentes', ($r['json']['dados']['termos_ativos'] ?? null) === true
    && array_column($r['json']['dados']['aceites_pendentes'] ?? [], 'documento') === ['termos-de-uso', 'politica-de-privacidade'], $r['texto']);
$r = naApiComCobranca(fn() => post('conta/aceitar.php', ['aceites' => [$docAtual('termos-de-uso'), $docAtual('politica-de-privacidade')]], $tComum1));
verificar('aceites: depois de aceitar, nada pendente', $r['status'] === 200 && ($r['json']['dados']['aceites_pendentes'] ?? null) === [], $r['texto']);
$cadastroTermos = ['nome' => 'Pessoa Termos', 'email' => 'termos@escola.test', 'senha' => 'SenhaForte#2026', 'cargo' => 'secretaria',
    'nome_escola' => 'Escola dos Termos'];
$r = naApiComCobranca(fn() => post('user/addCoord.php', $cadastroTermos));
verificar('cadastro com TERMOS_ATIVOS: sem o aceite, 422 no campo aceites', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'aceites', $r['texto']);
$r = naApiComCobranca(fn() => post('user/addCoord.php', $cadastroTermos + ['aceites' => [$docAtual('termos-de-uso'), $docAtual('politica-de-privacidade')]]));
$idTermos = (int) valor("SELECT id_coordenacao FROM tb_coordenacao WHERE email_coordenacao = 'termos@escola.test'");
verificar('cadastro com o aceite: os dois documentos ficam registrados para a conta nova', $r['status'] === 200 && $idTermos > 0
    && (int) valor("SELECT count(*) FROM tb_aceite_documento WHERE id_coordenacao = ?", [$idTermos]) === 2, $r['texto']);
$escolaTermos = (int) valor("SELECT id_escola FROM tb_coordenacao WHERE id_coordenacao = ?", [$idTermos]);
$pdo->prepare("DELETE FROM tb_verificacao_email WHERE id_coordenacao = ?")->execute([$idTermos]);
$pdo->prepare("DELETE FROM tb_coordenacao WHERE id_coordenacao = ?")->execute([$idTermos]);
$pdo->prepare("DELETE FROM tb_escola WHERE id_escola = ?")->execute([$escolaTermos]);

// Descadastro do e-mail.
$antesE = count(emailsPara('resp.e@exemplo.test'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}.',
    'destinos' => [['id_responsavel' => $respE, 'canal' => 'email']], 'chave' => 'lgpd-1-' . bin2hex(random_bytes(8))], $tGestao1);
$emailLgpd = array_values(emailsPara('resp.e@exemplo.test'))[$antesE] ?? [];
preg_match('#https://api-teste\.example/publico/descadastrar\.php\?t=([A-Za-z0-9._-]+)#', (string) ($emailLgpd['texto'] ?? ''), $m);
$tokenSair = $m[1] ?? '';
verificar('e-mail de aviso: rodapé com a escola controladora, a política e o link de descadastro; List-Unsubscribe de um clique',
    $tokenSair !== '' && str_contains((string) $emailLgpd['texto'], 'A escola é a controladora')
    && str_contains((string) $emailLgpd['texto'], 'https://site-teste.example/politica-de-privacidade')
    && ($emailLgpd['headers']['List-Unsubscribe'] ?? '') === "<https://api-teste.example/publico/descadastrar.php?t=$tokenSair>"
    && ($emailLgpd['headers']['List-Unsubscribe-Post'] ?? '') === 'List-Unsubscribe=One-Click', $emailLgpd ?: $r['texto']);
$r = req('GET', "publico/descadastrar.php?t=$tokenSair");
verificar('descadastro: abrir o link mostra a página com o botão e não descadastra (antivírus abrem links)', $r['status'] === 200
    && str_contains($r['texto'], '<form method="post">') && str_starts_with($r['h']['content-type'] ?? '', 'text/html')
    && (int) valor("SELECT count(*) FROM tb_descadastro_email") === 0, $r['texto']);
verificar('descadastro: link alterado é recusado (400)', req('GET', 'publico/descadastrar.php?t=9' . substr($tokenSair, 1))['status'] === 400
    && req('POST', 'publico/descadastrar.php?t=' . substr($tokenSair, 0, -2) . 'AA', 'List-Unsubscribe=One-Click')['status'] === 400
    && (int) valor("SELECT count(*) FROM tb_descadastro_email") === 0);
$r = req('POST', "publico/descadastrar.php?t=$tokenSair", 'List-Unsubscribe=One-Click');
verificar('descadastro: o "um clique" do programa de e-mail grava só o hash do endereço', $r['status'] === 200
    && valor("SELECT id_escola || '|' || email_hash || '|' || origem FROM tb_descadastro_email") === '1|' . hash('sha256', 'resp.e@exemplo.test') . '|um-clique', $r['texto']);
$antesE = count(emailsPara('resp.e@exemplo.test'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá.',
    'destinos' => [['id_responsavel' => $respE, 'canal' => 'email']], 'chave' => 'lgpd-2-' . bin2hex(random_bytes(8))], $tGestao1);
verificar('descadastrado não recebe mais e-mail da escola: erro explicado, nada sai', ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'erro'
    && str_contains((string) ($r['json']['dados']['resultados'][0]['erro'] ?? ''), 'descadastro') && count(emailsPara('resp.e@exemplo.test')) === $antesE, $r['texto']);
// Os testes seguintes mandam de novo para este endereço.
$pdo->exec("DELETE FROM tb_descadastro_email");

// Gênero opcional, consentimento da biometria com histórico.
$r = post('user/addaluno.php', ['nome_aluno' => 'Lia Lgpd', 'id_sala' => $sala1, 'dta_nasc_aluno' => '2012-03-04'], $tGestao1);
$lia = (int) ($r['json']['dados']['id_aluno'] ?? 0);
verificar('aluno sem gênero: cadastrado com o gênero vazio (minimização)', $r['status'] === 200 && $lia > 0
    && valor("SELECT genero_aluno FROM tb_aluno WHERE id_aluno = ?", [$lia]) === null, $r['texto']);
verificar('gênero do aluno inválido ainda é recusado (422)',
    post('user/addaluno.php', ['nome_aluno' => 'X', 'id_sala' => $sala1, 'dta_nasc_aluno' => '2012-03-04', 'genero_aluno' => 'Z'], $tGestao1)['status'] === 422);
$respLia = (int) ($addResp($tGestao1, $lia, gerarCpf(601), '(11) 96666-0601', 'Feminino',
    ['nome_responsavel' => 'Rosa Lgpd', 'email_responsavel' => 'rosa.lgpd@exemplo.test', 'parentesco' => 'Mãe'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('biometria/consentimento.php', ['id_aluno' => $lia, 'id_responsavel' => $respLia, 'metodo' => 'termo_assinado',
    'versao_termo' => 'termo-biometria-v1', 'evidencia' => 'Termo arquivado na secretaria'], $tGestao1);
verificar('consentimento pelo cadastro do responsável: o nome vem do cadastro e o estado atual é gravado', $r['status'] === 200 && $respLia > 0
    && valor("SELECT nome_responsavel FROM tb_consentimento_biometria WHERE id_aluno = ?", [$lia]) === 'Rosa Lgpd', $r['texto']);
verificar('consentimento: responsável de outro aluno é recusado (422); método desconhecido (422)',
    post('biometria/consentimento.php', ['id_aluno' => $lia, 'id_responsavel' => $respE], $tGestao1)['status'] === 422
    && post('biometria/consentimento.php', ['id_aluno' => $lia, 'nome_responsavel' => 'Rosa', 'metodo' => 'whatsapp'], $tGestao1)['status'] === 422);
post('biometria/consentimento.php', ['id_aluno' => $lia, 'revogar' => true, 'evidencia' => 'Pedido da mãe por escrito'], $tGestao1);
post('biometria/consentimento.php', ['id_aluno' => $lia, 'nome_responsavel' => 'Rosa Lgpd', 'metodo' => 'presencial'], $tGestao1);
$r = post('biometria/historicoConsentimento.php', ['id_aluno' => $lia], $tComum1);
$eventosLia = $r['json']['dados']['eventos'] ?? [];
verificar('consentimento: concessão, revogação e nova concessão ficam no histórico, com o responsável, o método e a evidência',
    $r['status'] === 200 && array_column($eventosLia, 'acao') === ['concedido', 'revogado', 'concedido']
    && ($eventosLia[0]['id_responsavel'] ?? null) === $respLia && ($eventosLia[0]['metodo'] ?? '') === 'termo_assinado'
    && ($eventosLia[1]['evidencia'] ?? '') === 'Pedido da mãe por escrito' && ($eventosLia[1]['nome_responsavel'] ?? '') === 'Rosa Lgpd', $r['texto']);
verificar('consentimento: histórico de aluno de outra escola (404)', post('biometria/historicoConsentimento.php', ['id_aluno' => $lia], $t2)['status'] === 404);
$recusado = false;
try { $pdo->exec("DELETE FROM tb_evento_consentimento_biometria"); } catch (PDOException $e) { $recusado = true; }
verificar('consentimento: o histórico só aceita inclusões (DELETE recusado)', $recusado);

// Ficha do aluno, exportação e registro de acesso.
$logsAntes = (int) valor("SELECT count(*) FROM tb_log_acesso_dado WHERE tipo_dado = 'ficha_aluno' AND id_registro = ?", [$lia]);
post('user/historicoAluno.php', ['id_aluno' => $lia], $tComum1);
verificar('abrir a ficha do aluno fica registrado (quem e quando)',
    (int) valor("SELECT count(*) FROM tb_log_acesso_dado WHERE tipo_dado = 'ficha_aluno' AND id_registro = ? AND id_coordenacao = ?", [$lia, $idCoord7]) === $logsAntes + 1);
verificar('exportar dados: só a gestão (403)', post('lgpd/exportarAluno.php', ['id_aluno' => $lia], $tComum1)['status'] === 403
    && post('lgpd/exportarResponsavel.php', ['id_responsavel' => $respLia], $tComum1)['status'] === 403);
$r = post('lgpd/exportarAluno.php', ['id_aluno' => $lia], $tGestao1);
$exportLia = $r['json']['dados']['dados'] ?? [];
verificar('exportar aluno (JSON): cadastro, responsáveis, consentimento e biometria sem os vetores', $r['status'] === 200
    && ($exportLia['aluno']['nome_aluno'] ?? '') === 'LIA LGPD' && ($exportLia['responsaveis'][0]['nome_responsavel'] ?? '') === 'Rosa Lgpd'
    && count($exportLia['consentimento_biometria'] ?? []) === 3 && ($exportLia['biometria']['facial_cadastrada'] ?? null) === false
    && !str_contains($r['texto'], 'embedding'), $r['texto']);
$r = post('lgpd/exportarAluno.php', ['id_aluno' => $lia, 'formato' => 'csv'], $tGestao1);
verificar('exportar aluno (CSV): arquivo para baixar, com o BOM e uma linha por campo', $r['status'] === 200
    && str_starts_with($r['h']['content-type'] ?? '', 'text/csv') && str_contains($r['h']['content-disposition'] ?? '', 'aluno-' . $lia . '.csv')
    && str_starts_with($r['texto'], "\xEF\xBB\xBFsecao,item,campo,valor") && str_contains($r['texto'], 'aluno,1,nome_aluno,"LIA LGPD"'), substr($r['texto'], 0, 200));
$r = post('lgpd/exportarResponsavel.php', ['id_responsavel' => $respLia], $tGestao1);
verificar('exportar responsável: o CPF inteiro, os alunos e as preferências de contato', $r['status'] === 200
    && ($r['json']['dados']['dados']['responsavel']['cpf_responsavel'] ?? '') !== '' && ($r['json']['dados']['dados']['alunos'][0]['parentesco'] ?? '') === 'Mãe'
    && ($r['json']['dados']['dados']['preferencias_de_contato']['email_descadastrado'] ?? null) === false, $r['texto']);
verificar('exportar: aluno ou responsável de outra escola (404)', post('lgpd/exportarAluno.php', ['id_aluno' => $zeca], $tGestao1)['status'] === 404
    && post('lgpd/exportarResponsavel.php', ['id_responsavel' => $respLia + 100000], $tGestao1)['status'] === 404);
verificar('cada exportação fica registrada', (int) valor("SELECT count(*) FROM tb_log_acesso_dado WHERE tipo_dado = 'exportacao' AND tabela = 'tb_aluno' AND id_registro = ?", [$lia]) === 2
    && (int) valor("SELECT count(*) FROM tb_log_acesso_dado WHERE tipo_dado = 'exportacao' AND tabela = 'tb_responsavel' AND id_registro = ?", [$respLia]) === 1);

// Pedidos dos titulares e anonimização.
$hojeLgpd = (new DateTimeImmutable('now', $fuso))->format('Y-m-d');
$r = post('lgpd/registrarPedido.php', ['tipo' => 'anonimizacao', 'titular' => 'aluno', 'id_aluno' => $lia, 'solicitante' => 'Rosa Lgpd (mãe)',
    'descricao' => 'Pediu a exclusão dos dados depois da transferência.'], $tGestao1);
$pedidoLia = (int) ($r['json']['dados']['id_pedido'] ?? 0);
verificar('pedido do titular: registrado com o prazo de 15 dias', $r['status'] === 201 && $pedidoLia > 0
    && ($r['json']['dados']['prazo_em'] ?? '') === (new DateTimeImmutable($hojeLgpd))->modify('+15 days')->format('Y-m-d'), $r['texto']);
verificar('pedido do titular: só a gestão; aluno de outra escola (404); data futura (422)',
    post('lgpd/registrarPedido.php', ['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => $lia, 'solicitante' => 'X'], $tComum1)['status'] === 403
    && post('lgpd/registrarPedido.php', ['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => $zeca, 'solicitante' => 'X'], $tGestao1)['status'] === 404
    && post('lgpd/registrarPedido.php', ['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => $lia, 'solicitante' => 'X',
        'recebido_em' => (new DateTimeImmutable($hojeLgpd))->modify('+1 day')->format('Y-m-d')], $tGestao1)['status'] === 422);
$r = post('lgpd/pedidos.php', ['situacao' => 'aberto'], $tGestao1);
verificar('pedidos: lista com o titular e a situação do prazo', $r['status'] === 200
    && ($r['json']['dados']['pedidos'][0]['id_pedido'] ?? 0) === $pedidoLia && ($r['json']['dados']['pedidos'][0]['prazo'] ?? '') === 'no_prazo'
    && ($r['json']['dados']['pedidos'][0]['nome_titular'] ?? '') === 'LIA LGPD' && ($r['json']['dados']['prazo_dias'] ?? 0) === 15, $r['texto']);
verificar('anonimizar: sem a confirmação (422); aluno ainda ativo (409); só a gestão (403)',
    post('lgpd/anonimizarAluno.php', ['id_aluno' => $lia], $tGestao1)['status'] === 422
    && post('lgpd/anonimizarAluno.php', ['id_aluno' => $lia, 'confirmacao' => 'ANONIMIZAR'], $tGestao1)['status'] === 409
    && post('lgpd/anonimizarAluno.php', ['id_aluno' => $lia, 'confirmacao' => 'ANONIMIZAR'], $tComum1)['status'] === 403
    && valor("SELECT nome_aluno FROM tb_aluno WHERE id_aluno = ?", [$lia]) === 'LIA LGPD');
$pdo->prepare("INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, assunto) VALUES (?, ?, 'Lia chegou atrasada.', 'Enviado', 'email', 'Aviso: Lia')")
    ->execute([$lia, $respLia]);
$pdo->prepare("INSERT INTO tb_atraso (id_aluno, id_coordenacao, motivo_atraso, observacao_atraso) VALUES (?, ?, 'Transporte', 'A mãe ligou')")->execute([$lia, $idCoord1]);
$r = post('user/situacaoAluno.php', ['id_aluno' => $lia, 'situacao' => 'transferido'], $tGestao1);
verificar('anonimizar: o aluno sai da escola antes (transferido)', $r['status'] === 200, $r['texto']);
$r = post('lgpd/anonimizarAluno.php', ['id_aluno' => $lia, 'confirmacao' => 'ANONIMIZAR', 'id_pedido' => $pedidoLia], $tGestao1);
$liaDepois = sql("SELECT nome_aluno, dta_nasc_aluno, genero_aluno, anonimizado_em FROM tb_aluno WHERE id_aluno = ?", [$lia])[0] ?? [];
$rosaDepois = sql("SELECT nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel, anonimizado_em FROM tb_responsavel WHERE id_responsavel = ?", [$respLia])[0] ?? [];
verificar('anonimizar aluno que saiu: nome trocado, sem nascimento e gênero; o cadastro e os registros continuam', $r['status'] === 200
    && ($liaDepois['nome_aluno'] ?? '') === "ALUNO ANONIMIZADO #$lia" && $liaDepois['dta_nasc_aluno'] === null && $liaDepois['anonimizado_em'] !== null
    && valor("SELECT motivo_atraso || '|' || COALESCE(observacao_atraso, '-') FROM tb_atraso WHERE id_aluno = ?", [$lia]) === 'Transporte|-'
    && (int) valor("SELECT count(*) FROM tb_matricula WHERE id_aluno = ?", [$lia]) >= 1, $r['texto']);
verificar('anonimizar aluno: consentimento apagado (com o evento), textos dos avisos apagados, responsável só dele anonimizado',
    (int) valor("SELECT count(*) FROM tb_consentimento_biometria WHERE id_aluno = ?", [$lia]) === 0
    && valor("SELECT origem FROM tb_evento_consentimento_biometria WHERE id_aluno = ? ORDER BY id_evento DESC LIMIT 1", [$lia]) === 'anonimizacao'
    && valor("SELECT mensagem || '|' || COALESCE(assunto, '-') FROM tb_notificacao WHERE id_aluno = ?", [$lia]) === '[apagado na anonimização]|-'
    && ($rosaDepois['nome_responsavel'] ?? '') === "RESPONSÁVEL ANONIMIZADO #$respLia" && $rosaDepois['cpf_responsavel'] === null
    && $rosaDepois['email_responsavel'] === null && $rosaDepois['telefone_responsavel'] === null
    && ($r['json']['dados']['responsaveis_anonimizados'] ?? 0) === 1 && ($r['json']['dados']['pedido_concluido'] ?? null) === true, [$r['texto'], $rosaDepois]);
$avisoLia = (int) valor("SELECT id_notificacao FROM tb_notificacao WHERE id_aluno = ? LIMIT 1", [$lia]);
sql("UPDATE tb_notificacao SET status_notificacao = 'Pendente' WHERE id_notificacao = ?", [$avisoLia]);
$r = post('notificacao/reenviar.php', ['id_notificacao' => $avisoLia], $tGestao1);
verificar('aviso pendente de aluno anonimizado não sai pelo "Enviar"', in_array($r['status'], [404, 409], true)
    && valor("SELECT status_notificacao FROM tb_notificacao WHERE id_notificacao = ?", [$avisoLia]) === 'Pendente', $r['texto']);
verificar('anonimizar de novo: 409; o pedido ficou concluído', post('lgpd/anonimizarAluno.php', ['id_aluno' => $lia, 'confirmacao' => 'ANONIMIZAR'], $tGestao1)['status'] === 409
    && valor("SELECT situacao FROM tb_pedido_titular WHERE id_pedido = ?", [$pedidoLia]) === 'concluido');
$respSolo = (int) ($addResp($tGestao1, $carla, gerarCpf(602), '(11) 96666-0602', 'Masculino', ['nome_responsavel' => 'Tio Lgpd'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('lgpd/anonimizarResponsavel.php', ['id_responsavel' => $respSolo, 'confirmacao' => 'ANONIMIZAR'], $tGestao1);
verificar('anonimizar responsável: sem nome, CPF e vínculos; o aluno continua', $r['status'] === 200 && $respSolo > 0
    && valor("SELECT nome_responsavel || '|' || COALESCE(cpf_responsavel, '-') FROM tb_responsavel WHERE id_responsavel = ?", [$respSolo]) === "RESPONSÁVEL ANONIMIZADO #$respSolo|-"
    && (int) valor("SELECT count(*) FROM tb_aluno_responsavel WHERE id_responsavel = ?", [$respSolo]) === 0
    && valor("SELECT anonimizado_em FROM tb_aluno WHERE id_aluno = ?", [$carla]) === null, $r['texto']);
verificar('anonimizar responsável de outra escola (404)', post('lgpd/anonimizarResponsavel.php', ['id_responsavel' => $respE, 'confirmacao' => 'ANONIMIZAR'], $t2)['status'] === 404);
$r = post('lgpd/registrarPedido.php', ['tipo' => 'correcao', 'titular' => 'responsavel', 'id_responsavel' => $respE, 'solicitante' => 'Resp E'], $tGestao1);
$pedidoE = (int) ($r['json']['dados']['id_pedido'] ?? 0);
verificar('responder pedido: recusado com a resposta; de novo, 404', post('lgpd/responderPedido.php', ['id_pedido' => $pedidoE, 'situacao' => 'recusado',
    'resposta' => 'Os dados já estavam corretos.'], $tGestao1)['status'] === 200
    && post('lgpd/responderPedido.php', ['id_pedido' => $pedidoE, 'situacao' => 'concluido', 'resposta' => 'x'], $tGestao1)['status'] === 404
    && valor("SELECT situacao FROM tb_pedido_titular WHERE id_pedido = ?", [$pedidoE]) === 'recusado');
$r = post('lgpd/logAcesso.php', ['id_aluno' => $lia], $tGestao1);
verificar('registro de acesso: a gestão vê quem abriu, exportou e anonimizou; a coordenação não (403)', $r['status'] === 200
    && count(array_intersect(['ficha_aluno', 'exportacao', 'anonimizacao'], array_unique(array_column($r['json']['dados']['registros'] ?? [], 'tipo_dado')))) === 3
    && post('lgpd/logAcesso.php', [], $tComum1)['status'] === 403, $r['texto']);

// Retenção depois do cancelamento: configurável e comunicada, sem exclusão automática.
$r = post('lgpd/retencao.php', [], $tComum1);
verificar('retenção: 12 meses por padrão, nada apagado sozinho', $r['status'] === 200 && ($r['json']['dados']['retencao_meses'] ?? 0) === 12
    && ($r['json']['dados']['exclusao_automatica'] ?? null) === false && ($r['json']['dados']['pode_editar'] ?? null) === false
    && str_contains((string) ($r['json']['dados']['texto'] ?? ''), 'não apaga nada automaticamente'), $r['texto']);
verificar('retenção: só a gestão muda; de 1 a 120 meses', post('lgpd/salvarRetencao.php', ['retencao_meses' => 24], $tComum1)['status'] === 403
    && post('lgpd/salvarRetencao.php', ['retencao_meses' => 0], $tGestao1)['status'] === 422
    && post('lgpd/salvarRetencao.php', ['retencao_meses' => 24], $tGestao1)['status'] === 200
    && (int) valor("SELECT retencao_meses FROM tb_configuracao_escola WHERE id_escola = 1") === 24
    && (post('lgpd/retencao.php', [], $tGestao1)['json']['dados']['retencao_meses'] ?? 0) === 24);
$pdo->exec("UPDATE tb_configuracao_escola SET retencao_meses = 12 WHERE id_escola = 1");

// ------------------------------------------------------------ ciclo de vida (migração 016)
// No fim do arquivo de propósito: encerra o ano letivo da escola Helen Keller.
secao('Ciclo de vida: cadastro, matrículas, turmas encerradas e nomes em maiúsculas');
require_once $raizDoCodigo . '/helpers/validacao.php';
foreach (["  joão  da conceição ", "maria d'ávila", "ângela müller", "çeliño ýago\tpérez"] as $nomeAmostra) {
    $noBanco = valor("SELECT upper(translate(btrim(regexp_replace(?::text, '\\s+', ' ', 'g')),
        'áàâãäåéèêëíìîïóòôõöúùûüçñýÿ', 'ÁÀÂÃÄÅÉÈÊËÍÌÎÏÓÒÔÕÖÚÙÛÜÇÑÝŸ'))", [$nomeAmostra]);
    verificar("nome em maiúsculas: o banco (migração 016) e a API dão o mesmo resultado para \"$nomeAmostra\"",
        $noBanco === nomeDeAlunoPadronizado($nomeAmostra), [$noBanco, nomeDeAlunoPadronizado($nomeAmostra)]);
}
verificar('o gatilho da turma do registro existe nas três tabelas', (int) valor("
    SELECT COUNT(*) FROM pg_trigger WHERE tgname IN ('tg_atraso_turma', 'tg_saida_turma', 'tg_presenca_turma') AND NOT tgisinternal") === 3);

$turmaCiclo = fn(string $nome) => (int) (post('user/addSala.php', ['nome_sala' => $nome, 'periodo_sala' => 'Matutino',
    'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $t3)['json']['dados']['id_sala'] ?? 0);
[$sala6c, $sala7c, $sala9c] = [$turmaCiclo('6º C'), $turmaCiclo('7º C'), $turmaCiclo('9º C')];
verificar('turmas do ciclo criadas', min($sala6c, $sala7c, $sala9c) > 0);
$r = $novoAluno($t3, $sala6c, '  ana  ciclo ');
$ana = (int) ($r['json']['dados']['id_aluno'] ?? 0);
verificar('aluno novo fica com o nome em maiúsculas (resposta e banco)', in_array($r['status'], [200, 201], true)
    && ($r['json']['dados']['nome_aluno'] ?? '') === 'ANA CICLO'
    && valor("SELECT nome_aluno FROM tb_aluno WHERE id_aluno = ?", [$ana]) === 'ANA CICLO', $r['texto']);
verificar('o aluno novo ganha a matrícula aberta na turma', valor("
    SELECT id_sala || '|' || (fim IS NULL) FROM tb_matricula WHERE id_aluno = ?", [$ana]) === "$sala6c|true");
$alunoCiclo = fn(int $sala, string $nome) => (int) ($novoAluno($t3, $sala, $nome)['json']['dados']['id_aluno'] ?? 0);
[$beto, $caio, $duda, $eva, $fabio, $gil] = [
    $alunoCiclo($sala6c, 'Beto Repete'), $alunoCiclo($sala9c, 'Caio Formando'), $alunoCiclo($sala6c, 'Duda Abandona'),
    $alunoCiclo($sala7c, 'Eva Remanejada'), $alunoCiclo($sala6c, 'Fábio Engano'), $alunoCiclo($sala6c, 'Gil Com Histórico'),
];
verificar('alunos do ciclo criados', min($beto, $caio, $duda, $eva, $fabio, $gil) > 0);

// Edição do cadastro (qualquer conta da escola).
$r = post('user/atualizarAluno.php', ['id_aluno' => $ana, 'nome_aluno' => 'ana maria ciclo', 'genero_aluno' => 'Indefinido',
    'dta_nasc_aluno' => null], $t4);
verificar('a coordenação corrige o cadastro: nome em maiúsculas, gênero e sem data', $r['status'] === 200
    && ($r['json']['dados']['nome_aluno'] ?? '') === 'ANA MARIA CICLO' && array_key_exists('dta_nasc_aluno', $r['json']['dados'] ?? [])
    && $r['json']['dados']['dta_nasc_aluno'] === null
    && valor("SELECT nome_aluno || '|' || genero_aluno FROM tb_aluno WHERE id_aluno = ?", [$ana]) === 'ANA MARIA CICLO|Indefinido', $r['texto']);
$r = post('user/historicoAluno.php', ['id_aluno' => $ana], $t4);
verificar('a ficha traz o nascimento e o gênero (para o formulário de edição)', $r['status'] === 200
    && array_key_exists('dta_nasc_aluno', $r['json']['dados']['aluno'] ?? []) && $r['json']['dados']['aluno']['dta_nasc_aluno'] === null
    && ($r['json']['dados']['aluno']['genero_aluno'] ?? '') === 'Indefinido', $r['texto']);
verificar('gênero estranho: 422', post('user/atualizarAluno.php', ['id_aluno' => $ana, 'genero_aluno' => 'X'], $t4)['status'] === 422);
verificar('aluno de outra escola: 404', post('user/atualizarAluno.php', ['id_aluno' => $ana, 'nome_aluno' => 'x'], $t1)['status'] === 404);
verificar('turma de outra escola: 422', post('user/atualizarAluno.php', ['id_aluno' => $ana, 'id_sala' => $sala1], $t4)['status'] === 422);
$r = $atraso($eva, "$d1 07:40", $t3);
verificar('entrada atrasada da Eva no 7º C', in_array($r['status'], [200, 201], true), $r['texto']);
verificar('o registro guarda a turma em que aconteceu (gatilho)', (int) valor("SELECT id_sala FROM tb_atraso WHERE id_aluno = ?", [$eva]) === $sala7c);
$r = post('user/atualizarAluno.php', ['id_aluno' => $eva, 'id_sala' => $sala6c], $t4);
verificar('remanejamento: a Eva vai para o 6º C', $r['status'] === 200 && ($r['json']['dados']['nome_sala'] ?? '') === '6º C', $r['texto']);
verificar('remanejamento: a matrícula do 7º C fecha "remanejado" e outra abre no 6º C', valor("
    SELECT string_agg(id_sala || ':' || COALESCE(resultado, 'aberta'), ',' ORDER BY id_matricula) FROM tb_matricula WHERE id_aluno = ?", [$eva])
    === "$sala7c:remanejado,$sala6c:aberta");
$r = post('user/historicoAluno.php', ['id_aluno' => $eva, 'data_inicio' => $d1, 'data_fim' => $d1], $t3);
verificar('a ficha mostra a turma do registro (7º C) e as matrículas', $r['status'] === 200
    && ($r['json']['dados']['atrasos'][0]['nome_sala'] ?? '') === '7º C'
    && array_column($r['json']['dados']['matriculas'] ?? [], 'resultado') === [null, 'remanejado'], $r['texto']);

// Excluir cadastro feito por engano (só a gestão, só sem histórico).
$r = $atraso($gil, "$d1 07:50", $t3);
verificar('o Gil tem uma entrada atrasada', in_array($r['status'], [200, 201], true), $r['texto']);
verificar('a coordenação não exclui cadastro: 403', post('user/excluirAluno.php', ['id_aluno' => $fabio], $t4)['status'] === 403);
$r = post('user/excluirAluno.php', ['id_aluno' => $gil], $t3);
verificar('com histórico: 409, com as contagens, e nada é apagado', $r['status'] === 409
    && ($r['json']['dados']['historico']['atrasos'] ?? 0) === 1 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Retirar da escola')
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE id_aluno = ?", [$gil]) === 1, $r['texto']);
$respFabio = (int) ($addResp($t3, $fabio, gerarCpf(94), '(11) 96666-0094', 'Feminino', ['email_responsavel' => 'resp.fabio@exemplo.test'])['json']['dados']['id_responsavel'] ?? 0);
$r = post('user/excluirAluno.php', ['id_aluno' => $fabio], $t3);
verificar('sem histórico: o cadastro sai (com a matrícula)', $r['status'] === 200
    && (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE id_aluno = ?", [$fabio]) === 0
    && (int) valor("SELECT COUNT(*) FROM tb_matricula WHERE id_aluno = ?", [$fabio]) === 0, $r['texto']);
verificar('o responsável que ficou sem aluno continua cadastrado, sem telefone nem e-mail', $respFabio > 0
    && valor("SELECT COALESCE(telefone_responsavel, '-') || '|' || COALESCE(email_responsavel, '-') FROM tb_responsavel WHERE id_responsavel = ?", [$respFabio]) === '-|-');
verificar('excluir aluno de outra escola: 404', post('user/excluirAluno.php', ['id_aluno' => $gil], $tGestao1)['status'] === 404);

// Deixou a escola (abandono).
$r = post('user/situacaoAluno.php', ['id_aluno' => $duda, 'situacao' => 'abandonou'], $t3);
verificar('"deixou a escola": a Duda sai, com a matrícula fechada "abandonou"', $r['status'] === 200
    && valor("SELECT situacao_aluno FROM tb_aluno WHERE id_aluno = ?", [$duda]) === 'abandonou'
    && valor("SELECT resultado FROM tb_matricula WHERE id_aluno = ? ORDER BY id_matricula DESC LIMIT 1", [$duda]) === 'abandonou', $r['texto']);
$r = post('user/exAlunos.php', ['busca' => 'duda'], $t3);
verificar('a lista de quem saiu mostra "abandonou"', array_column($r['json']['dados']['alunos'] ?? [], 'situacao') === ['abandonou'], $r['texto']);
verificar('editar quem saiu: 409', post('user/atualizarAluno.php', ['id_aluno' => $duda, 'nome_aluno' => 'Outra'], $t3)['status'] === 409);

// Turmas: encerrar, reabrir e excluir.
$salaVazia = $turmaCiclo('Turma Vazia');
$r = post('escola/encerrarTurma.php', ['id_sala' => $salaVazia], $t4);
verificar('a coordenação não encerra turma: 403', $r['status'] === 403, $r['texto']);
$r = post('escola/encerrarTurma.php', ['id_sala' => $sala6c], $t3);
verificar('turma com alunos ativos não encerra: 409 com quantos', $r['status'] === 409 && ($r['json']['dados']['alunos_ativos'] ?? 0) === 4, $r['texto']);
$r = post('escola/encerrarTurma.php', ['id_sala' => $salaVazia], $t3);
verificar('a gestão encerra a turma vazia', $r['status'] === 200 && ($r['json']['dados']['situacao_sala'] ?? '') === 'encerrada', $r['texto']);
$ativas = array_column(post('user/listarSalas.php', [], $t3)['json']['dados'] ?? [], 'situacao_sala', 'id_sala');
$todas = array_column(post('user/listarSalas.php', ['incluir_encerradas' => true], $t3)['json']['dados'] ?? [], 'situacao_sala', 'id_sala');
verificar('a lista de turmas só traz as ativas; com incluir_encerradas, também a encerrada',
    !isset($ativas[$salaVazia]) && ($ativas[$sala6c] ?? '') === 'ativa' && ($todas[$salaVazia] ?? '') === 'encerrada');
$r = $novoAluno($t3, $salaVazia, 'Ninguém Entra');
verificar('aluno novo em turma encerrada: 409', $r['status'] === 409 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'encerrada'), $r['texto']);
verificar('mudar aluno para turma encerrada: 409', post('user/atualizarAluno.php', ['id_aluno' => $ana, 'id_sala' => $salaVazia], $t3)['status'] === 409);
$r = post('user/addSala.php', ['nome_sala' => 'turma vazia', 'periodo_sala' => 'Matutino', 'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $t3);
verificar('turma nova com o nome de uma encerrada: 409, reabra', $r['status'] === 409 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'reabra'), $r['texto']);
verificar('encerrar de novo: 409', post('escola/encerrarTurma.php', ['id_sala' => $salaVazia], $t3)['status'] === 409);
verificar('encerrar turma de outra escola: 404', post('escola/encerrarTurma.php', ['id_sala' => $sala8], $t3)['status'] === 404);
$r = post('escola/encerrarTurma.php', ['id_sala' => $salaVazia, 'reabrir' => true], $t3);
verificar('a gestão reabre a turma', $r['status'] === 200 && valor("SELECT situacao_sala FROM tb_sala WHERE id_sala = ?", [$salaVazia]) === 'ativa', $r['texto']);
$r = post('escola/excluirTurma.php', ['id_sala' => $sala6c], $t3);
verificar('excluir turma com histórico: 409, encerre', $r['status'] === 409 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'encerre'), $r['texto']);
$r = post('escola/excluirTurma.php', ['id_sala' => $salaVazia], $t3);
verificar('excluir a turma criada por engano', $r['status'] === 200 && (int) valor("SELECT COUNT(*) FROM tb_sala WHERE id_sala = ?", [$salaVazia]) === 0, $r['texto']);
verificar('excluir turma de outra escola: 404', post('escola/excluirTurma.php', ['id_sala' => $sala8], $t3)['status'] === 404);

// Fim do ano: sugestão, repetente, formando, turma que fica vazia e ano que não encerra duas vezes.
$anoNovoHelen = (int) (post('escola/anoLetivo.php', [], $t3)['json']['dados']['ano_novo'] ?? 0);
// Hugo entrou depois da virada do calendário (encerramento atrasado, em janeiro): já está no ano novo.
$hugo = $alunoCiclo($sala6c, 'Hugo Chegou Depois');
sql("UPDATE tb_matricula SET ano_letivo = ? WHERE id_aluno = ? AND fim IS NULL", [$anoNovoHelen, $hugo]);
$r = post('escola/anoLetivo.php', [], $t3);
$telaAno = array_column($r['json']['dados']['turmas'] ?? [], null, 'id_sala');
verificar('a tela do fim do ano sugere 6º C -> 7º C e 9º C conclui', $r['status'] === 200
    && ($telaAno[$sala6c]['sugestao']['destino'] ?? null) === $sala7c && ($telaAno[$sala9c]['sugestao']['destino'] ?? null) === 'concluiu'
    && ($r['json']['dados']['ano_novo'] ?? null) === $anoNovoHelen && ($r['json']['dados']['ano_a_encerrar'] ?? null) === $anoNovoHelen - 1
    && array_key_exists('lembrete', $r['json']['dados'] ?? []), $r['texto']);
verificar('quem já está no ano novo não aparece na tela do fim do ano', $hugo > 0
    && in_array($beto, array_column($telaAno[$sala6c]['alunos'] ?? [], 'id_aluno'), true)
    && !in_array($hugo, array_column($telaAno[$sala6c]['alunos'] ?? [], 'id_aluno'), true), $telaAno[$sala6c] ?? $r['texto']);
$r = post('escola/encerrarAnoLetivo.php', ['ano_novo' => $anoNovoHelen - 1, 'turmas' => [['id_sala' => $sala6c, 'destino' => $sala7c]]], $t3);
verificar('o ano novo não é livre: só o seguinte ao ano a encerrar (422)', $r['status'] === 422
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Ano letivo novo inválido'), $r['texto']);

// Os destinos seguem a ordem das séries: Iara vai do 9º ano para a 1ª série; Jonas repete no 6º D (outra letra).
[$sala1emE, $sala6d] = [$turmaCiclo('1ª Série E'), $turmaCiclo('6º D')];
[$iara, $jonas] = [$alunoCiclo($sala9c, 'Iara Nove'), $alunoCiclo($sala6c, 'Jonas Outra Letra')];
verificar('turmas e alunos da ordem das séries criados', min($sala1emE, $sala6d, $iara, $jonas) > 0);
$recusado = function (string $descricao, array $pedido, string $trecho) use ($t3, $beto) {
    $r = post('escola/encerrarAnoLetivo.php', $pedido, $t3);
    verificar($descricao, $r['status'] === 422 && str_contains((string) ($r['json']['mensagem'] ?? ''), $trecho)
        && (int) valor("SELECT COUNT(*) FROM tb_matricula WHERE id_aluno = ? AND fim IS NOT NULL", [$beto]) === 0, $r['texto']);
};
$recusado('ordem das séries: o 6º C não pula para o 9º C (422 com a turma)',
    ['turmas' => [['id_sala' => $sala6c, 'destino' => $sala9c]]], 'turma 6º C passaram de ano: só podem ir para uma turma da série seguinte (7º ano)');
$recusado('ordem das séries: aluno do 9º ano não volta para o 6º C (422 com o nome)',
    ['turmas' => [['id_sala' => $sala6c, 'destino' => $sala7c]], 'excecoes' => [['id_aluno' => $iara, 'destino' => $sala6c]]], 'IARA NOVE (9º C)');
$recusado('ordem das séries: quem repetiu não vai para a série seguinte',
    ['turmas' => [], 'excecoes' => [['id_aluno' => $jonas, 'destino' => $sala7c, 'resultado' => 'reprovado']]], 'JONAS OUTRA LETRA (6º C) repetiu o ano');
$recusado('ordem das séries: o 6º C não conclui (não é a última série)',
    ['turmas' => [['id_sala' => $sala6c, 'destino' => 'concluiu']]], 'última série');
$recusado('ordem das séries: o 6º C não fica na turma com a escola tendo o 7º ano',
    ['turmas' => [['id_sala' => $sala6c, 'destino' => 'manter'], ['id_sala' => $sala9c, 'destino' => 'concluiu']]], 'série seguinte (7º ano)');

$r = post('escola/encerrarAnoLetivo.php', [
    'turmas' => [['id_sala' => $sala6c, 'destino' => $sala7c], ['id_sala' => $sala9c, 'destino' => 'concluiu']],
    'excecoes' => [['id_aluno' => $beto, 'destino' => 'manter', 'resultado' => 'reprovado'], ['id_aluno' => $iara, 'destino' => $sala1emE],
        ['id_aluno' => $jonas, 'destino' => $sala6d, 'resultado' => 'reprovado']],
    'encerrar_turmas_vazias' => true,
], $t3);
verificar('encerrar o ano: o 6º C sobe, o Beto repete, o Caio conclui e o 9º C (vazio) é encerrado', $r['status'] === 200
    && ($r['json']['dados']['reprovados'] ?? null) === 2 && ($r['json']['dados']['sairam'] ?? null) === 1
    && ($r['json']['dados']['turmas_encerradas'] ?? null) === 1 && ($r['json']['dados']['movidos'] ?? 0) >= 3, $r['texto']);
verificar('no banco: Ana, Eva e Gil no 7º C; Beto no 6º C; Caio concluiu; 9º C encerrada',
    (int) valor("SELECT COUNT(*) FROM tb_aluno WHERE id_aluno IN (?, ?, ?) AND id_sala = ?", [$ana, $eva, $gil, $sala7c]) === 3
    && (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$beto]) === $sala6c
    && valor("SELECT situacao_aluno FROM tb_aluno WHERE id_aluno = ?", [$caio]) === 'concluiu'
    && valor("SELECT situacao_sala FROM tb_sala WHERE id_sala = ?", [$sala9c]) === 'encerrada');
verificar('matrículas: Beto "reprovado" e de novo no 6º C no ano novo; Ana "aprovado" e no 7º C', valor("
    SELECT string_agg(id_sala || ':' || ano_letivo || ':' || COALESCE(resultado, 'aberta'), ',' ORDER BY id_matricula) FROM tb_matricula WHERE id_aluno = ?", [$beto])
    === $sala6c . ':' . ($anoNovoHelen - 1) . ":reprovado,$sala6c:$anoNovoHelen:aberta"
    && valor("SELECT id_sala || ':' || ano_letivo FROM tb_matricula WHERE id_aluno = ? AND fim IS NULL", [$ana]) === "$sala7c:$anoNovoHelen"
    && valor("SELECT resultado FROM tb_matricula WHERE id_aluno = ? AND fim IS NOT NULL ORDER BY id_matricula DESC LIMIT 1", [$ana]) === 'aprovado'
    && valor("SELECT resultado FROM tb_matricula WHERE id_aluno = ?", [$caio]) === 'concluiu');
verificar('ordem das séries: Iara do 9º ano na 1ª série ("aprovado"); Jonas repete no 6º D ("reprovado")', valor("
    SELECT string_agg(id_sala || ':' || COALESCE(resultado, 'aberta'), ',' ORDER BY id_matricula) FROM tb_matricula WHERE id_aluno = ?", [$iara])
    === "$sala9c:aprovado,$sala1emE:aberta"
    && valor("SELECT string_agg(id_sala || ':' || COALESCE(resultado, 'aberta'), ',' ORDER BY id_matricula) FROM tb_matricula WHERE id_aluno = ?", [$jonas])
    === "$sala6c:reprovado,$sala6d:aberta");
verificar('a escola guarda o ano encerrado', (int) valor("SELECT ano_letivo_encerrado FROM tb_configuracao_escola WHERE id_escola = ?", [$idHelen]) === $anoNovoHelen - 1);
verificar('o encerramento não mexe em quem já estava no ano novo: Hugo no 6º C, só com a matrícula do ano novo',
    (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$hugo]) === $sala6c
    && valor("SELECT string_agg(id_sala || ':' || ano_letivo || ':' || (fim IS NULL), ',') FROM tb_matricula WHERE id_aluno = ?", [$hugo])
        === "$sala6c:$anoNovoHelen:true");
$r = post('escola/encerrarAnoLetivo.php', ['ano_novo' => $anoNovoHelen, 'turmas' => [['id_sala' => $sala6c, 'destino' => $sala7c]]], $t3);
verificar('o mesmo ano não encerra duas vezes: 409 (ninguém sobe duas séries)', $r['status'] === 409
    && (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$beto]) === $sala6c, $r['texto']);
verificar('ano novo fora do intervalo: 422', post('escola/encerrarAnoLetivo.php', ['ano_novo' => 1999,
    'turmas' => [['id_sala' => $sala6c, 'destino' => $sala7c]]], $t3)['status'] === 422);
$r = post('escola/anoLetivo.php', [], $t3);
verificar('a tela do fim do ano não traz a turma encerrada e conta as encerradas', $r['status'] === 200
    && !in_array($sala9c, array_column($r['json']['dados']['turmas'] ?? [], 'id_sala'), true)
    && ($r['json']['dados']['encerradas'] ?? 0) >= 1 && ($r['json']['dados']['ano_letivo_encerrado'] ?? null) === $anoNovoHelen - 1, $r['texto']);
$r = post('user/situacaoAluno.php', ['id_aluno' => $caio, 'situacao' => 'ativo'], $t3);
verificar('trazer de volta aluno de turma encerrada: 409, reabra a turma', $r['status'] === 409
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'reabra'), $r['texto']);
$r = post('user/dashboard.php', [], $t4);
verificar('o painel da coordenação não tem lembrete do ano letivo', $r['status'] === 200
    && array_key_exists('lembrete_ano_letivo', $r['json']['dados'] ?? []) && $r['json']['dados']['lembrete_ano_letivo'] === null, $r['texto']);
$r = post('user/dashboard.php', [], $t3);
verificar('o painel não lista a turma encerrada', $r['status'] === 200
    && !in_array($sala9c, array_map('intval', array_column($r['json']['dados']['turmas'] ?? [], 'id_sala')), true), $r['texto']);

// Ensino Médio escrito "1°A".."3°A" (sem "série"): a 3ª conclui, as outras sobem uma série.
$escolaMedio = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES ('Escola do Médio') RETURNING id_escola");
$idGestorMedio = (int) valor("INSERT INTO tb_coordenacao (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel)
    VALUES ('Gestão do Médio', 'gestao.medio@escola.test', ?, ?, 'gestor') RETURNING id_coordenacao", [password_hash('Senha@123', PASSWORD_BCRYPT), $escolaMedio]);
$tMedio = $tokenNovo($idGestorMedio);
$turmaMedio = fn(string $nome) => (int) (post('user/addSala.php', ['nome_sala' => $nome, 'periodo_sala' => 'Matutino',
    'horario_inicio' => '07:00', 'horario_fim' => '12:20'], $tMedio)['json']['dados']['id_sala'] ?? 0);
[$sala1m, $sala2m, $sala3m] = [$turmaMedio('1°A'), $turmaMedio('2°A'), $turmaMedio('3°A')];
[$livia, $mauro, $nina] = [(int) ($novoAluno($tMedio, $sala1m, 'Livia Primeiro')['json']['dados']['id_aluno'] ?? 0),
    (int) ($novoAluno($tMedio, $sala2m, 'Mauro Segundo')['json']['dados']['id_aluno'] ?? 0),
    (int) ($novoAluno($tMedio, $sala3m, 'Nina Formanda')['json']['dados']['id_aluno'] ?? 0)];
verificar('escola do Médio "1°A".."3°A" criada', min($sala1m, $sala2m, $sala3m, $livia, $mauro, $nina) > 0);
$r = post('escola/anoLetivo.php', [], $tMedio);
$sugestoesMedio = array_column(array_map(fn($t) => [$t['id_sala'], $t['sugestao']['destino'] ?? null], $r['json']['dados']['turmas'] ?? []), 1, 0);
verificar('Médio "1°A".."3°A": a tela sugere 1°A -> 2°A, 2°A -> 3°A e o 3°A conclui', $r['status'] === 200
    && ($sugestoesMedio[$sala1m] ?? null) === $sala2m && ($sugestoesMedio[$sala2m] ?? null) === $sala3m
    && ($sugestoesMedio[$sala3m] ?? null) === 'concluiu', $r['texto']);
$r = post('escola/encerrarAnoLetivo.php', ['turmas' => [['id_sala' => $sala2m, 'destino' => 'concluiu']]], $tMedio);
verificar('Médio "1°A".."3°A": o 2°A não conclui (422)', $r['status'] === 422
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'turma 2°A não estão na última série'), $r['texto']);
$r = post('escola/encerrarAnoLetivo.php', ['turmas' => [['id_sala' => $sala1m, 'destino' => $sala2m],
    ['id_sala' => $sala2m, 'destino' => $sala3m], ['id_sala' => $sala3m, 'destino' => 'concluiu']]], $tMedio);
verificar('Médio "1°A".."3°A": o 3°A conclui e as outras sobem', $r['status'] === 200
    && (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$livia]) === $sala2m
    && (int) valor("SELECT id_sala FROM tb_aluno WHERE id_aluno = ?", [$mauro]) === $sala3m
    && valor("SELECT situacao_aluno FROM tb_aluno WHERE id_aluno = ?", [$nina]) === 'concluiu', $r['texto']);

// ------------------------------------------------------------ planos e cobrança (migração 019)
secao('Planos e cobrança: com a cobrança desligada, nada muda');
$tPlano1 = $tokenNovo($idCoord1);
$tPlano2 = $tokenNovo($idCoord2);
$tPlanoComum1 = $tokenNovo($idCoord7);
$tPlanoAdmin = $tokenNovo($idAdmin);
$noCobranca = fn(string $caminho, array $corpo = [], ?string $token = null, array $cabecalhos = []) =>
    naApiComCobranca(fn() => post($caminho, $corpo, $token, $cabecalhos));
$diaLocal = fn(int $dias) => (new DateTimeImmutable('today', $fuso))->modify(($dias >= 0 ? '+' : '') . "$dias days")->format('Y-m-d');
$assinaturaDaEscola = fn(int $idEscola) => sql("SELECT plano, plano_pendente, situacao, asaas_cliente_id, asaas_assinatura_id, cobranca_atual_id,
    link_pagamento, vencimento::text AS vencimento, pago_ate::text AS pago_ate, em_atraso_desde::text AS em_atraso_desde,
    pagador_cpf_cnpj, atualizado_por, processando_desde FROM tb_assinatura WHERE id_escola = ?", [$idEscola])[0] ?? null;
$pedidoPro = ['plano' => 'pro', 'cpf_cnpj' => '11.222.333/0001-81', 'nome' => 'APM da Escola Um', 'email' => 'apm@escola1.test'];

$r = post('assinatura/situacao.php', [], $tPlano1);
verificar('situação do plano sem a cobrança: tudo liberado, nada a pagar', $r['status'] === 200
    && ($r['json']['dados']['cobranca_ativa'] ?? null) === false && ($r['json']['dados']['plano_efetivo'] ?? '') === 'pro'
    && ($r['json']['dados']['recursos']['envio_automatico'] ?? null) === true && array_key_exists('motivo_envio_manual', $r['json']['dados'] ?? [])
    && $r['json']['dados']['motivo_envio_manual'] === null && ($r['json']['dados']['pode_gerenciar'] ?? null) === true
    && array_column($r['json']['dados']['planos'] ?? [], 'preco', 'plano') == ['basico' => 300, 'pro' => 450]
    && array_column($r['json']['dados']['planos'] ?? [], 'preco_anual', 'plano') == ['basico' => 3000, 'pro' => 4500]
    && array_column($r['json']['dados']['planos'] ?? [], 'limite_contas', 'plano') == ['basico' => 5, 'pro' => 15], $r['texto']);
$r = post('assinatura/assinar.php', $pedidoPro, $tPlano1);
verificar('assinar com a cobrança desligada: 409 cobranca_desligada, nada no Asaas nem no banco', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'cobranca_desligada' && pedidosAoAsaas() === []
    && (int) valor("SELECT count(*) FROM tb_assinatura") === 0, $r['texto']);
$r = post('conta/perfil.php', [], $tPlano1);
verificar('perfil com a cobrança desligada: plano liberado', ($r['json']['dados']['plano']['cobranca_ativa'] ?? null) === false
    && ($r['json']['dados']['plano']['envio_automatico'] ?? null) === true, $r['texto']);

secao('Planos e cobrança: período de teste e bloqueio da escola sem plano');
// A API com a cobrança tem DIAS_DE_TESTE=14: o teste conta da primeira conta aprovada da escola.
sql("UPDATE tb_coordenacao SET criado_em = ?, aprovado_em = NULL WHERE id_escola = 1", [localParaUtcTeste($diaLocal(-3) . ' 12:00')]);
$r = $noCobranca('conta/perfil.php', [], $tPlano1);
$planoPerfil = $r['json']['dados']['plano'] ?? [];
verificar('teste: escola sem plano com a primeira conta há 3 dias: liberada, faltam 11 dias, no Básico', $r['status'] === 200
    && ($planoPerfil['acesso'] ?? '') === 'liberado' && ($planoPerfil['motivo_acesso'] ?? '') === 'periodo_de_teste'
    && ($planoPerfil['em_teste'] ?? null) === true && ($planoPerfil['dias_restantes_teste'] ?? 0) === 11
    && ($planoPerfil['teste_ate'] ?? '') === $diaLocal(10) && ($planoPerfil['acesso_ate'] ?? '') === $diaLocal(10)
    && ($planoPerfil['plano_efetivo'] ?? '') === 'basico' && ($planoPerfil['envio_automatico'] ?? null) === false
    && ($planoPerfil['pode_gerenciar'] ?? null) === true && str_contains((string) ($planoPerfil['mensagem_acesso'] ?? ''), 'faltam 11 dias'), $r['texto']);
verificar('teste: a escola usa o sistema normalmente', $noCobranca('user/dashboard.php', [], $tPlano1)['status'] === 200);
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá. No teste.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'teste-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('teste: como no Básico, a mensagem que a equipe envia sai pelo número do BioFrequência', $r['status'] === 200
    && ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'enviada' && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1, $r['texto']);

// Todas as escolas passam do teste: a partir daqui, só usa quem tem plano.
sql("UPDATE tb_coordenacao SET criado_em = ?, aprovado_em = NULL", [localParaUtcTeste($diaLocal(-20) . ' 12:00')]);
$r = $noCobranca('conta/perfil.php', [], $tPlano1);
$planoPerfil = $r['json']['dados']['plano'] ?? [];
verificar('teste acabou: o login continua, o perfil diz "bloqueado" (teste_encerrado) e o caminho do pagamento', $r['status'] === 200
    && ($planoPerfil['acesso'] ?? '') === 'bloqueado' && ($planoPerfil['motivo_acesso'] ?? '') === 'teste_encerrado'
    && ($planoPerfil['em_teste'] ?? null) === false && array_key_exists('dias_restantes_teste', $planoPerfil) && $planoPerfil['dias_restantes_teste'] === null
    && ($planoPerfil['teste_ate'] ?? '') === $diaLocal(-7)
    && str_contains((string) ($planoPerfil['mensagem_acesso'] ?? ''), 'Escola › Plano'), $r['texto']);
$r = $noCobranca('user/dashboard.php', [], $tPlano1);
verificar('bloqueada: o painel responde 403 assinatura_necessaria, com o caminho para a gestão pagar', $r['status'] === 403
    && ($r['json']['sucesso'] ?? null) === false && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria'
    && ($r['json']['dados']['motivo_acesso'] ?? '') === 'teste_encerrado' && ($r['json']['dados']['pode_gerenciar'] ?? null) === true
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Escola › Plano'), $r['texto']);
$r = $noCobranca('user/dashboard.php', [], $tPlanoComum1);
verificar('bloqueada: a coordenação (sem ser gestão) recebe "peça à gestão"', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria' && ($r['json']['dados']['pode_gerenciar'] ?? null) === false
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Peça à gestão da escola'), $r['texto']);
$atrasosDaCarla = fn() => (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$carla]);
$atrasosAntes = $atrasosDaCarla();
$r = naApiComCobranca(fn() => $atraso($carla, null, $tPlano1));
verificar('bloqueada: registrar entrada atrasada também é 403, e nada é gravado nem apagado', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria' && $atrasosDaCarla() === $atrasosAntes && $atrasosAntes > 0, $r['texto']);
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'bloqueada-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('bloqueada: enviar mensagem é 403 e nada sai', $r['status'] === 403 && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria'
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes, $r['texto']);
foreach (['biometria/identificarFacial.php', 'presenca/registrar.php', 'biometria/alunos.php', 'escola/canais.php', 'notificacao/listarNotificacoes.php',
          'registro/listar.php', 'responsavel/listarDaEscola.php', 'escola/configuracao.php', 'digital/listarCheckinsPendentes.php'] as $caminho) {
    $r = $noCobranca($caminho, [], $tPlano1);
    verificar("bloqueada: $caminho (site e tablet) responde 403 assinatura_necessaria", $r['status'] === 403
        && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria', $r['texto']);
}
foreach (['assinatura/situacao.php', 'conta/sessoes.php', 'conta/preferencias.php', 'suporte/listarChamados.php'] as $caminho) {
    $r = $noCobranca($caminho, [], $tPlano1);
    verificar("bloqueada: $caminho continua aberto (200)", $r['status'] === 200, $r['texto']);
}
$r = $noCobranca('assinatura/situacao.php', [], $tPlanoComum1);
verificar('bloqueada: a situação do plano diz o motivo, também para a coordenação', ($r['json']['dados']['acesso'] ?? '') === 'bloqueado'
    && ($r['json']['dados']['motivo_acesso'] ?? '') === 'teste_encerrado' && str_contains((string) ($r['json']['dados']['mensagem_acesso'] ?? ''), 'Peça à gestão'), $r['texto']);
$r = $noCobranca('suporte/abrirChamado.php', ['categoria' => 'duvida', 'assunto' => 'Plano da escola', 'mensagem' => 'Como pago a mensalidade da escola?'], $tPlanoComum1);
verificar('bloqueada: dá para pedir ajuda ao suporte', $r['status'] === 201 || $r['status'] === 200, $r['texto']);
$r = $noCobranca('user/dashboard.php', [], $tPlanoAdmin);
verificar('equipe do sistema (ADMIN_EMAILS) nunca é bloqueada, mesmo com a escola dela sem plano', $r['status'] === 200
    && ($noCobranca('conta/perfil.php', [], $tPlanoAdmin)['json']['dados']['plano']['acesso'] ?? '') === 'bloqueado', $r['texto']);
$buscaEscola1 = ['busca' => (string) valor("SELECT nome_escola FROM tb_escola WHERE id_escola = 1")];
$r = $noCobranca('admin/assinaturas.php', $buscaEscola1, $tPlanoAdmin);
$linhasAdmin = array_column($r['json']['dados']['escolas'] ?? [], null, 'id_escola');
verificar('lista da equipe: a escola 1 bloqueada, com o motivo e o fim do teste', ($linhasAdmin[1]['acesso'] ?? '') === 'bloqueado'
    && ($linhasAdmin[1]['motivo_acesso'] ?? '') === 'teste_encerrado' && ($linhasAdmin[1]['teste_ate'] ?? '') === $diaLocal(-7)
    && ($r['json']['dados']['bloqueadas_com_cobranca'] ?? 0) >= 2, $r['texto']);
$r = post('admin/assinaturas.php', $buscaEscola1, $tPlanoAdmin);
verificar('lista da equipe com a cobrança ainda desligada: já mostra quem ficaria bloqueado ao ligar', ($r['json']['dados']['cobranca_ativa'] ?? null) === false
    && (array_column($r['json']['dados']['escolas'] ?? [], null, 'id_escola')[1]['acesso'] ?? '') === 'bloqueado'
    && ($r['json']['dados']['bloqueadas_com_cobranca'] ?? 0) >= 2, $r['texto']);
$uuidBloqueio = 'aparelho-bloqueio-' . bin2hex(random_bytes(4));
$segredoBloqueio = bin2hex(random_bytes(32));
sql("INSERT INTO tb_dispositivo_aluno (id_aluno, device_uuid, device_secret) VALUES (?, ?, ?)", [$carla, $uuidBloqueio, $segredoBloqueio]);
$checkinsDaCarla = fn() => (int) valor("SELECT count(*) FROM tb_checkin_biometrico WHERE id_aluno = ?", [$carla]);
$checkinsAntes = $checkinsDaCarla();
$r = $noCobranca('digital/checkinBiometrico.php', assinado($uuidBloqueio, $segredoBloqueio, 'atraso'));
verificar('bloqueada: o celular do aluno (check-in assinado) também para, com a mensagem para avisar a coordenação', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria' && str_contains((string) ($r['json']['mensagem'] ?? ''), 'coordenação')
    && $checkinsDaCarla() === $checkinsAntes, $r['texto']);
sql("UPDATE tb_dispositivo_aluno SET ativo = FALSE WHERE device_uuid = ?", [$uuidBloqueio]);
verificar('cobrança desligada: a mesma escola usa tudo, como antes', post('user/dashboard.php', [], $tPlano1)['status'] === 200
    && (post('conta/perfil.php', [], $tPlano1)['json']['dados']['plano']['acesso'] ?? '') === 'liberado');

secao('Planos e cobrança: assinatura (Asaas falso)');
$r = $noCobranca('assinatura/situacao.php', [], $tPlanoComum1);
verificar('cobrança ligada e escola sem assinatura: Básico, "Plano Básico: envio manual", sem gerenciar (coordenação)', $r['status'] === 200
    && ($r['json']['dados']['cobranca_ativa'] ?? null) === true && ($r['json']['dados']['situacao'] ?? '') === 'sem_assinatura'
    && ($r['json']['dados']['plano_efetivo'] ?? '') === 'basico' && ($r['json']['dados']['motivo_envio_manual']['texto'] ?? '') === 'Plano Básico: envio manual.'
    && ($r['json']['dados']['pode_gerenciar'] ?? null) === false && !array_key_exists('pagador', $r['json']['dados'] ?? []), $r['texto']);
$r = $noCobranca('conta/perfil.php', [], $tPlano1);
verificar('perfil com a cobrança ligada: o plano da escola', ($r['json']['dados']['plano']['cobranca_ativa'] ?? null) === true
    && ($r['json']['dados']['plano']['plano_efetivo'] ?? '') === 'basico' && ($r['json']['dados']['plano']['envio_automatico'] ?? null) === false, $r['texto']);
$r = $noCobranca('assinatura/assinar.php', $pedidoPro, $tPlanoComum1);
verificar('coordenação (sem ser gestão) não assina: 403 somente_gestao', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'somente_gestao', $r['texto']);
verificar('sem login: 401', $noCobranca('assinatura/assinar.php', $pedidoPro)['status'] === 401);
$r = $noCobranca('assinatura/assinar.php', ['cpf_cnpj' => '11.222.333/0001-82'] + $pedidoPro, $tPlano1);
verificar('CNPJ inválido: 422 com o campo, nada no Asaas', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'cpf_cnpj'
    && pedidosAoAsaas() === [], $r['texto']);
verificar('plano inexistente: 422', ($noCobranca('assinatura/assinar.php', ['plano' => 'ouro'] + $pedidoPro, $tPlano1)['json']['dados']['campo'] ?? '') === 'plano');

$r = $noCobranca('assinatura/assinar.php', $pedidoPro, $tPlano1);
$assinatura1 = $assinaturaDaEscola(1);
verificar('a gestão assina o Pro: 201, aguardando o pagamento, com o link da primeira mensalidade (vence em 3 dias)', $r['status'] === 201
    && ($r['json']['dados']['situacao'] ?? '') === 'aguardando_pagamento' && ($r['json']['dados']['plano'] ?? '') === 'pro'
    && ($r['json']['dados']['plano_efetivo'] ?? '') === 'basico'
    && str_starts_with((string) ($r['json']['dados']['link_pagamento'] ?? ''), 'https://sandbox.asaas.test/i/pay_teste')
    && ($r['json']['dados']['vencimento'] ?? '') === $diaLocal(3)
    && ($r['json']['dados']['pagador']['cpf_cnpj'] ?? '') === '11.222.333/0001-81', $r['texto']);
verificar('no banco: ids do Asaas, quem paga, quem pediu, sem trava', str_starts_with((string) ($assinatura1['asaas_assinatura_id'] ?? ''), 'sub_teste')
    && str_starts_with((string) ($assinatura1['asaas_cliente_id'] ?? ''), 'cus_teste') && ($assinatura1['pagador_cpf_cnpj'] ?? '') === '11222333000181'
    && (int) ($assinatura1['atualizado_por'] ?? 0) === $idCoord1 && array_key_exists('processando_desde', $assinatura1 ?? [])
    && $assinatura1['processando_desde'] === null, $assinatura1);
$pedidosAsaas = pedidosAoAsaas();
$criacao = array_values(array_filter($pedidosAsaas, fn($p) => $p['metodo'] === 'POST' && $p['rota'] === '/subscriptions'))[0] ?? [];
$clienteCriado = array_values(array_filter($pedidosAsaas, fn($p) => $p['metodo'] === 'POST' && $p['rota'] === '/customers'))[0] ?? [];
verificar('Asaas: cliente "escola:1" com o CNPJ de quem paga', ($clienteCriado['corpo']['externalReference'] ?? '') === 'escola:1'
    && ($clienteCriado['corpo']['cpfCnpj'] ?? '') === '11222333000181', $clienteCriado);
verificar('Asaas: assinatura mensal, forma de pagamento livre (UNDEFINED), R$ 450 e o split de 50% para a carteira do sócio',
    ($criacao['corpo']['billingType'] ?? '') === 'UNDEFINED' && ($criacao['corpo']['cycle'] ?? '') === 'MONTHLY'
    && (float) ($criacao['corpo']['value'] ?? 0) === 450.0 && ($criacao['corpo']['nextDueDate'] ?? '') === $diaLocal(3)
    && count($criacao['corpo']['split'] ?? []) === 1 && ($criacao['corpo']['split'][0]['walletId'] ?? '') === getenv('ASAAS_CARTEIRA_SOCIO')
    && (float) ($criacao['corpo']['split'][0]['percentualValue'] ?? 0) === 50.0
    && ($criacao['corpo']['externalReference'] ?? '') === 'escola:1', $criacao);
verificar('Asaas: toda chamada leva a chave com o "$" e o User-Agent do sistema', $pedidosAsaas !== []
    && array_filter($pedidosAsaas, fn($p) => !str_starts_with((string) $p['chave'], '$aact_') || $p['user_agent'] !== 'BioFrequencia/1.0') === [],
    array_map(fn($p) => [$p['rota'], substr((string) $p['chave'], 0, 6), $p['user_agent']], $pedidosAsaas));
$r = $noCobranca('assinatura/assinar.php', $pedidoPro, $tPlano1);
verificar('assinar de novo: 409 assinatura_existente, nenhuma assinatura nova no Asaas', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_existente'
    && count(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'POST' && $p['rota'] === '/subscriptions')) === 1, $r['texto']);

secao('Planos e cobrança: avisos do Asaas (webhook)');
$tokenWebhook = (string) getenv('ASAAS_WEBHOOK_TOKEN');
$avisoAsaas = fn(array $evento, ?string $token = '') => $noCobranca('pagamento/webhook.php', $evento, null,
    $token === null ? [] : ['asaas-access-token: ' . ($token === '' ? $tokenWebhook : $token)]);
$sub1 = (string) $assinatura1['asaas_assinatura_id'];
$pay1 = (string) $assinatura1['cobranca_atual_id'];
$cobranca1 = simularNoAsaas("/_simular/payments/$pay1");
$eventosGravados = fn() => (int) valor("SELECT count(*) FROM tb_evento_pagamento");
$r = $avisoAsaas(['id' => 'evt_falso_1', 'event' => 'PAYMENT_CONFIRMED', 'payment' => ['status' => 'CONFIRMED'] + $cobranca1], 'token-errado-' . str_repeat('x', 32));
verificar('aviso com o token errado: 401 e nada gravado', $r['status'] === 401 && $eventosGravados() === 0
    && $assinaturaDaEscola(1)['situacao'] === 'aguardando_pagamento', $r['texto']);
verificar('aviso sem token: 401', $avisoAsaas(['id' => 'evt_falso_2', 'event' => 'PAYMENT_CONFIRMED', 'payment' => $cobranca1], null)['status'] === 401);
verificar('aviso sem id: 400', $avisoAsaas(['event' => 'PAYMENT_CONFIRMED', 'payment' => $cobranca1])['status'] === 400);
$r = $avisoAsaas(['id' => 'evt_criada_1', 'event' => 'PAYMENT_CREATED', 'payment' => $cobranca1]);
verificar('PAYMENT_CREATED: 200 processado, continua aguardando o pagamento', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'processado' && $assinaturaDaEscola(1)['situacao'] === 'aguardando_pagamento'
    && $assinaturaDaEscola(1)['cobranca_atual_id'] === $pay1, $r['texto']);
$r = $avisoAsaas(['id' => 'evt_outra_1', 'event' => 'PAYMENT_CREATED', 'payment' => ['id' => 'pay_de_outro', 'subscription' => 'sub_de_outro', 'dueDate' => $hoje, 'value' => 10]]);
verificar('aviso de cobrança que não é de nenhuma escola: 200 sem_escola (o Asaas não pausa a fila)', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'sem_escola', $r['texto']);

$cobranca1 = simularNoAsaas("/_simular/payments/$pay1", ['status' => 'CONFIRMED']);
$r = $avisoAsaas(['id' => 'evt_pago_1', 'event' => 'PAYMENT_CONFIRMED', 'payment' => $cobranca1]);
$assinatura1 = $assinaturaDaEscola(1);
verificar('PAYMENT_CONFIRMED: ativa, paga até o mesmo dia do mês seguinte, sem link', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'processado' && $assinatura1['situacao'] === 'ativa'
    && $assinatura1['pago_ate'] === mesSeguinte($diaLocal(3)) && $assinatura1['link_pagamento'] === null, [$r['texto'], $assinatura1]);
$r = $avisoAsaas(['id' => 'evt_pago_1', 'event' => 'PAYMENT_CONFIRMED', 'payment' => ['dueDate' => $diaLocal(60)] + $cobranca1]);
verificar('o mesmo aviso de novo: 200 repetido, aplicado uma vez só', $r['status'] === 200
    && ($r['json']['dados']['resultado'] ?? '') === 'repetido' && $assinaturaDaEscola(1)['pago_ate'] === mesSeguinte($diaLocal(3))
    && (int) valor("SELECT count(*) FROM tb_evento_pagamento WHERE id_evento = 'evt_pago_1'") === 1, $r['texto']);
$r = $noCobranca('assinatura/situacao.php', [], $tPlano1);
verificar('pago: Pro com envio automático, sem motivo de envio manual', ($r['json']['dados']['plano_efetivo'] ?? '') === 'pro'
    && ($r['json']['dados']['recursos']['envio_automatico'] ?? null) === true && $r['json']['dados']['motivo_envio_manual'] === null
    && $r['json']['dados']['link_pagamento'] === null, $r['texto']);
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}. Escola no Pro.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'pro-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('escola Pro: a mensagem sai sozinha pelo WhatsApp', ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'enviada'
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1, $r['texto']);

secao('Planos e cobrança: mensalidade em atraso');
$cobranca2 = simularNoAsaas("/_simular/subscriptions/$sub1/payments", ['dueDate' => $diaLocal(-3), 'status' => 'OVERDUE']);
$r = $avisoAsaas(['id' => 'evt_atraso_2', 'event' => 'PAYMENT_OVERDUE', 'payment' => $cobranca2]);
$r2 = $noCobranca('assinatura/situacao.php', [], $tPlano1);
verificar('vencida há 3 dias: em atraso, mas ainda Pro (carência de 7 dias), com o link da vencida', $r['status'] === 200
    && ($r2['json']['dados']['situacao'] ?? '') === 'em_atraso' && ($r2['json']['dados']['plano_efetivo'] ?? '') === 'pro'
    && ($r2['json']['dados']['em_carencia'] ?? null) === true && ($r2['json']['dados']['carencia_ate'] ?? '') === $diaLocal(4)
    && ($r2['json']['dados']['link_pagamento'] ?? '') === ($cobranca2['invoiceUrl'] ?? '-'), $r2['texto']);
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá. Na carência.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'carencia-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('na carência a mensagem ainda sai sozinha', ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'enviada'
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1, $r['texto']);

$cobranca3 = simularNoAsaas("/_simular/subscriptions/$sub1/payments", ['dueDate' => $diaLocal(-10), 'status' => 'OVERDUE']);
$avisoAsaas(['id' => 'evt_atraso_3', 'event' => 'PAYMENT_OVERDUE', 'payment' => $cobranca3]);
$r = $noCobranca('assinatura/situacao.php', [], $tPlano1);
verificar('vencida há 10 dias: passou da carência, volta ao envio manual (pagamento_em_atraso)', ($r['json']['dados']['plano_efetivo'] ?? '') === 'basico'
    && ($r['json']['dados']['motivo_envio_manual']['codigo'] ?? '') === 'pagamento_em_atraso'
    && ($r['json']['dados']['link_pagamento'] ?? '') === ($cobranca3['invoiceUrl'] ?? '-'), $r['texto']);
$r = $noCobranca('conta/perfil.php', [], $tPlano1);
verificar('passou da carência: o acesso fica bloqueado (pagamento_em_atraso), com o link para pagar', ($r['json']['dados']['plano']['acesso'] ?? '') === 'bloqueado'
    && ($r['json']['dados']['plano']['motivo_acesso'] ?? '') === 'pagamento_em_atraso'
    && ($r['json']['dados']['plano']['link_pagamento'] ?? '') === ($cobranca3['invoiceUrl'] ?? '-')
    && str_contains((string) ($r['json']['dados']['plano']['mensagem_acesso'] ?? ''), 'a mensalidade não foi paga'), $r['texto']);
[$whatsAntes, $emailsAntes] = [count(enviosWhatsapp('5511999990001')), count(emailsPara('resp.e@exemplo.test'))];
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá, {responsavel}. Reunião amanhã.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp'], ['id_responsavel' => $respE, 'canal' => 'email']],
    'chave' => 'atraso-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('passou da carência: mandar mensagem é 403 assinatura_necessaria e nada sai', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'assinatura_necessaria' && ($r['json']['dados']['motivo_acesso'] ?? '') === 'pagamento_em_atraso'
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes && count(emailsPara('resp.e@exemplo.test')) === $emailsAntes, $r['texto']);
verificar('passou da carência: canais e registros também 403', $noCobranca('escola/canais.php', [], $tPlano1)['status'] === 403
    && naApiComCobranca(fn() => $atraso($carla, null, $tPlano1))['status'] === 403);

// A API com a cobrança desligada ignora o atraso: tudo como antes.
$whatsAntes = count(enviosWhatsapp('5511999990001'));
$r = post('notificacao/enviar.php', ['id_aluno' => $carla, 'mensagem' => 'Olá. Sem cobrança.',
    'destinos' => [['id_responsavel' => $respA, 'canal' => 'whatsapp']], 'chave' => 'sem-cobranca-' . bin2hex(random_bytes(8))], $tPlano1);
verificar('cobrança desligada: a mesma escola em atraso manda sozinha, como antes', ($r['json']['dados']['resultados'][0]['status'] ?? '') === 'enviada'
    && count(enviosWhatsapp('5511999990001')) === $whatsAntes + 1, $r['texto']);
$r = post('escola/canais.php', [], $tPlano1);
verificar('cobrança desligada: canais com envio automático e sem motivo', ($r['json']['dados']['envio_automatico'] ?? null) === true
    && array_key_exists('motivo_envio_manual', $r['json']['dados'] ?? []) && $r['json']['dados']['motivo_envio_manual'] === null
    && ($r['json']['dados']['cobranca_ativa'] ?? null) === false, $r['texto']);

// Resumo às famílias: só para as escolas com envio automático.
post('escola/salvarConfiguracao.php', ['resumo_periodico' => 'mensal'], $tPlano1);
$diaDoResumo = (new DateTimeImmutable($d1))->modify('first day of next month')->format('Y-m-d');
$resumosDaCarla = fn() => (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'resumo'", [$carla]);
$resumosAntes = $resumosDaCarla();
$r = $noCobranca('notificacao/resumoPeriodico.php', ['data' => $diaDoResumo], null, ["X-Chave-Agendador: $chaveAgendador"]);
verificar('resumo mensal com a escola fora do plano: a escola fica de fora', $r['status'] === 200
    && ($r['json']['dados']['escolas_sem_plano'] ?? 0) >= 1 && $resumosDaCarla() === $resumosAntes, $r['texto']);

secao('Planos e cobrança: pagamento em dia de novo');
foreach ([[$cobranca2, 'evt_pago_2'], [$cobranca3, 'evt_pago_3']] as [$cobranca, $idEvento]) {
    $paga = simularNoAsaas('/_simular/payments/' . $cobranca['id'], ['status' => 'RECEIVED']);
    $avisoAsaas(['id' => $idEvento, 'event' => 'PAYMENT_RECEIVED', 'payment' => $paga]);
}
$assinatura1 = $assinaturaDaEscola(1);
verificar('as vencidas pagas: ativa de novo, paga até o mês seguinte da mais nova', $assinatura1['situacao'] === 'ativa'
    && $assinatura1['pago_ate'] === mesSeguinte($diaLocal(-3)) && $assinatura1['em_atraso_desde'] === null, $assinatura1);
$r = $noCobranca('notificacao/resumoPeriodico.php', ['data' => $diaDoResumo], null, ["X-Chave-Agendador: $chaveAgendador"]);
verificar('resumo mensal com a escola no Pro: sai para as famílias', $r['status'] === 200
    && ($r['json']['dados']['enviados'] ?? 0) >= 1 && $resumosDaCarla() > $resumosAntes, $r['texto']);
$cobranca4 = simularNoAsaas("/_simular/subscriptions/$sub1/payments", ['dueDate' => mesSeguinte($diaLocal(-3))]);
$avisoAsaas(['id' => 'evt_criada_4', 'event' => 'PAYMENT_CREATED', 'payment' => $cobranca4]);
$r = $noCobranca('assinatura/situacao.php', [], $tPlano1);
verificar('mensalidade seguinte criada: a tela já mostra o link dela', ($r['json']['dados']['link_pagamento'] ?? '') === ($cobranca4['invoiceUrl'] ?? '-')
    && ($r['json']['dados']['vencimento'] ?? '') === mesSeguinte($diaLocal(-3)) && ($r['json']['dados']['situacao'] ?? '') === 'ativa', $r['texto']);

secao('Planos e cobrança: troca de plano');
verificar('coordenação não troca o plano: 403', $noCobranca('assinatura/trocarPlano.php', ['plano' => 'basico'], $tPlanoComum1)['status'] === 403);
$r = $noCobranca('assinatura/trocarPlano.php', ['plano' => 'basico'], $tPlano1);
$troca = array_values(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'PUT' && $p['rota'] === "/subscriptions/$sub1"));
verificar('Pro -> Básico: o Pro continua até o fim do período pago; a próxima mensalidade já vem com R$ 300', $r['status'] === 200
    && ($r['json']['dados']['plano'] ?? '') === 'pro' && ($r['json']['dados']['plano_pendente'] ?? '') === 'basico'
    && ($r['json']['dados']['plano_efetivo'] ?? '') === 'pro' && str_contains((string) ($r['json']['mensagem'] ?? ''), 'R$ 300,00'), $r['texto']);
verificar('Asaas: a troca manda valor e updatePendingPayments, SEM o campo split (split vazio desligaria o repasse)',
    count($troca) === 1 && !array_key_exists('split', $troca[0]['corpo']) && (float) ($troca[0]['corpo']['value'] ?? 0) === 300.0
    && ($troca[0]['corpo']['updatePendingPayments'] ?? null) === true, $troca);
verificar('pedir o Básico de novo: 409 mesmo_plano', ($noCobranca('assinatura/trocarPlano.php', ['plano' => 'basico'], $tPlano1)['json']['dados']['codigo'] ?? '') === 'mesmo_plano');
$r = $noCobranca('assinatura/trocarPlano.php', ['plano' => 'pro'], $tPlano1);
verificar('voltar ao Pro antes do fim do período: desfaz a troca', $r['status'] === 200 && ($r['json']['dados']['plano'] ?? '') === 'pro'
    && array_key_exists('plano_pendente', $r['json']['dados'] ?? []) && $r['json']['dados']['plano_pendente'] === null, $r['texto']);
verificar('trocar de plano com a cobrança desligada: 409 cobranca_desligada',
    (post('assinatura/trocarPlano.php', ['plano' => 'basico'], $tPlano1)['json']['dados']['codigo'] ?? '') === 'cobranca_desligada');

secao('Planos e cobrança: troca entre mensal e anual');
verificar('coordenação não troca o ciclo: 403', $noCobranca('assinatura/trocarCiclo.php', ['ciclo' => 'anual'], $tPlanoComum1)['status'] === 403);
verificar('ciclo inválido: 422', $noCobranca('assinatura/trocarCiclo.php', ['ciclo' => 'semanal'], $tPlano1)['status'] === 422);
verificar('pedir o ciclo atual: 409 mesmo_ciclo',
    ($noCobranca('assinatura/trocarCiclo.php', ['ciclo' => 'mensal'], $tPlano1)['json']['dados']['codigo'] ?? '') === 'mesmo_ciclo');
$cicloNoBanco = fn() => sql('SELECT ciclo FROM tb_assinatura WHERE id_escola = 1')[0]['ciclo'] ?? null;
$r = $noCobranca('assinatura/trocarCiclo.php', ['ciclo' => 'anual'], $tPlano1);
$trocaCiclo = array_values(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'PUT' && $p['rota'] === "/subscriptions/$sub1"
    && isset($p['corpo']['cycle'])));
verificar('mensal -> anual: vale da próxima cobrança, sem proporcional; a tela já mostra o ciclo anual', $r['status'] === 200
    && ($r['json']['dados']['ciclo'] ?? '') === 'anual' && $cicloNoBanco() === 'anual'
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'R$ 4.500,00/ano') && str_contains((string) ($r['json']['mensagem'] ?? ''), 'sem cobrança proporcional'), $r['texto']);
verificar('Asaas: a troca de ciclo manda YEARLY, o preço anual do Pro e updatePendingPayments, SEM split', count($trocaCiclo) === 1
    && ($trocaCiclo[0]['corpo']['cycle'] ?? '') === 'YEARLY' && (float) ($trocaCiclo[0]['corpo']['value'] ?? 0) === 4500.0
    && ($trocaCiclo[0]['corpo']['updatePendingPayments'] ?? null) === true && !array_key_exists('split', $trocaCiclo[0]['corpo']), $trocaCiclo);
$r = $noCobranca('assinatura/trocarCiclo.php', ['ciclo' => 'mensal'], $tPlano1);
verificar('anual -> mensal: volta ao mensal do Pro', $r['status'] === 200 && ($r['json']['dados']['ciclo'] ?? '') === 'mensal'
    && $cicloNoBanco() === 'mensal' && str_contains((string) ($r['json']['mensagem'] ?? ''), 'R$ 450,00/mês'), $r['texto']);
verificar('trocar o ciclo com a cobrança desligada: 409 cobranca_desligada',
    (post('assinatura/trocarCiclo.php', ['ciclo' => 'anual'], $tPlano1)['json']['dados']['codigo'] ?? '') === 'cobranca_desligada');

secao('Planos e cobrança: escola no Básico (envio manual pelo BioFrequência)');
$r = $noCobranca('assinatura/assinar.php', ['plano' => 'basico', 'cpf_cnpj' => '529.982.247-25', 'nome' => 'Diretora da Vizinha', 'email' => 'diretora@vizinha.test'], $tPlano2);
$assinatura2 = $assinaturaDaEscola($escola2);
$criacao2 = array_values(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'POST' && $p['rota'] === '/subscriptions'))[1] ?? [];
verificar('a escola 2 assina o Básico com CPF: R$ 300 e o mesmo split', $r['status'] === 201
    && (float) ($criacao2['corpo']['value'] ?? 0) === 300.0 && count($criacao2['corpo']['split'] ?? []) === 1
    && ($criacao2['corpo']['externalReference'] ?? '') === "escola:$escola2" && ($assinatura2['pagador_cpf_cnpj'] ?? '') === '52998224725', $r['texto']);
$pagaEscola2 = simularNoAsaas('/_simular/payments/' . ($assinatura2['cobranca_atual_id'] ?? ''), ['status' => 'RECEIVED']);
$avisoAsaas(['id' => 'evt_pago_escola2', 'event' => 'PAYMENT_RECEIVED', 'payment' => $pagaEscola2]);
$r = $noCobranca('escola/canais.php', [], $tPlano2);
verificar('Básico pago: envio manual, pelos canais do BioFrequência', ($assinaturaDaEscola($escola2)['situacao'] ?? '') === 'ativa'
    && ($r['json']['dados']['envio_automatico'] ?? null) === false && ($r['json']['dados']['plano_efetivo'] ?? '') === 'basico'
    && ($r['json']['dados']['canais'] ?? null) === ['whatsapp' => true, 'email' => true]
    && ($r['json']['dados']['motivo_envio_manual']['texto'] ?? '') === 'Plano Básico: envio manual.', $r['texto']);
[$whatsZeca, $emailsZeca] = [count(enviosWhatsapp('5511977770091')), count(emailsPara('resp.zeca@exemplo.test'))];
$r = $noCobranca('notificacao/enviar.php', ['id_aluno' => $zeca, 'mensagem' => 'Olá, {responsavel}.',
    'destinos' => [['id_responsavel' => $respZeca, 'canal' => 'whatsapp'], ['id_responsavel' => $respZeca, 'canal' => 'email']],
    'chave' => 'basico-' . bin2hex(random_bytes(8))], $tPlano2);
$porCanal = array_column($r['json']['dados']['resultados'] ?? [], null, 'canal');
verificar('Básico: a mensagem que a equipe escreve e envia sai pelo número e pelo e-mail do BioFrequência',
    ($porCanal['whatsapp']['status'] ?? '') === 'enviada' && ($porCanal['email']['status'] ?? '') === 'enviada'
    && !array_key_exists('link', $porCanal['email'] ?? [])
    && count(enviosWhatsapp('5511977770091')) === $whatsZeca + 1 && count(emailsPara('resp.zeca@exemplo.test')) === $emailsZeca + 1, $r['texto']);
$r = $noCobranca('notificacao/previa.php', ['id_aluno' => $zeca, 'mensagem' => 'Oi.',
    'destinos' => [['id_responsavel' => $respZeca, 'canal' => 'whatsapp'], ['id_responsavel' => $respZeca, 'canal' => 'email']]], $tPlano2);
verificar('Básico: a prévia diz que sai pelo BioFrequência', array_column($r['json']['dados']['envios'] ?? [], 'saida') === ['biofrequencia', 'biofrequencia'], $r['texto']);
$r = $noCobranca('notificacao/contatos.php', ['id_aluno' => $zeca], $tPlano2);
verificar('Básico: contatos com os canais do BioFrequência e o motivo do envio manual', ($r['json']['dados']['provedores'] ?? []) === ['whatsapp' => true, 'email' => true]
    && ($r['json']['dados']['envio_automatico'] ?? null) === false && ($r['json']['dados']['motivo_envio_manual']['codigo'] ?? '') === 'plano_basico', $r['texto']);

// Aviso a cada registro no Básico: fica pendente até alguém da escola clicar "Enviar".
post('escola/salvarConfiguracao.php', ['aviso_entrada_atrasada' => true, 'resumo_periodico' => 'mensal'], $tPlano2);
$bia = (int) ($novoAluno($tPlano2, $sala2, 'Bia Plano')['json']['dados']['id_aluno'] ?? 0);
$respBia = (int) ($addResp($tPlano2, $bia, gerarCpf(77), '(11) 96666-0101', 'Feminino')['json']['dados']['id_responsavel'] ?? 0);
$whatsBia = count(enviosWhatsapp('5511966660101'));
$r = naApiComCobranca(fn() => $atraso($bia, "$d1 07:50", $tPlano2));
verificar('Básico: entrada atrasada com o aviso a cada registro ligado: o aviso fica na fila, nada sai', $r['status'] === 200
    && ($r['json']['dados']['avisos']['registro']['enviados'] ?? null) === 0 && ($r['json']['dados']['avisos']['registro']['na_fila'] ?? null) === 1
    && count(enviosWhatsapp('5511966660101')) === $whatsBia, $r['texto']);
$idAvisoBia = (int) valor("SELECT id_notificacao FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'registro_atraso'", [$bia]);
$avisoBia = $daLista($idAvisoBia, $tPlano2);
verificar('Básico: o aviso pendente da Bia guarda o texto (sem link wa.me nem mailto:)', $respBia > 0
    && ($avisoBia['status_notificacao'] ?? '') === 'pendente' && str_contains((string) ($avisoBia['mensagem'] ?? ''), 'Bia Plano')
    && !array_key_exists('link', $avisoBia) && !str_contains((string) ($avisoBia['mensagem'] ?? ''), 'wa.me'), $avisoBia);
$r = $noCobranca('notificacao/reenviar.php', ['id_notificacao' => $idAvisoBia], $tPlano2);
$nomeQuemEnviou = valor("SELECT c.nome_coordenacao FROM tb_notificacao n JOIN tb_coordenacao c ON c.id_coordenacao = n.envio_manual_por WHERE n.id_notificacao = ?", [$idAvisoBia]);
$avisoBia = $daLista($idAvisoBia, $tPlano2);
verificar('Básico: "Enviar" manda o aviso pelo número do BioFrequência e registra quem enviou e quando', $r['status'] === 200
    && ($r['json']['dados']['status'] ?? '') === 'enviada' && $nomeQuemEnviou !== null && ($r['json']['dados']['enviado_por'] ?? '') === $nomeQuemEnviou
    && ($avisoBia['envio_manual_por'] ?? '') === $nomeQuemEnviou && !empty($avisoBia['envio_manual_em']) && ($avisoBia['remetente_envio'] ?? '') === 'sistema'
    && count(enviosWhatsapp('5511966660101')) === $whatsBia + 1
    && str_contains((string) (array_slice(enviosWhatsapp('5511966660101'), -1)[0]['texto'] ?? ''), 'Escola Vizinha via BioFrequência'), [$r['texto'], $avisoBia]);
verificar('Básico: "Enviar" de novo no mesmo aviso: 409, nada sai outra vez', $noCobranca('notificacao/reenviar.php', ['id_notificacao' => $idAvisoBia], $tPlano2)['status'] === 409
    && count(enviosWhatsapp('5511966660101')) === $whatsBia + 1);
$idErroPlano = (int) valor("INSERT INTO tb_notificacao (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso, erro_envio)
    VALUES (?, ?, 'Teste de falha', 'Erro', 'whatsapp', 'manual', 'WhatsApp: o provedor recusou.') RETURNING id_notificacao", [$bia, $respBia]);
$corridaPlano = paralelo(array_fill(0, 3, ['notificacao/reenviar.php', ['id_notificacao' => $idErroPlano], $tPlano2]));
verificar('Básico: "Tentar de novo" com 3 cliques ao mesmo tempo sai uma vez só', count(array_filter($corridaPlano, fn($c) => ($c['json']['dados']['status'] ?? '') === 'enviada')) === 1
    && count(enviosWhatsapp('5511966660101')) === $whatsBia + 2, array_column($corridaPlano, 'texto'));
$resumosDaBia = fn() => (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = 'resumo'", [$bia]);
$r = $noCobranca('notificacao/resumoPeriodico.php', ['data' => $diaDoResumo], null, ["X-Chave-Agendador: $chaveAgendador"]);
verificar('Básico: o resumo mensal às famílias não sai (a escola fica de fora)', $r['status'] === 200
    && ($r['json']['dados']['escolas_sem_plano'] ?? 0) >= 1 && $resumosDaBia() === 0 && count(enviosWhatsapp('5511966660101')) === $whatsBia + 2, $r['texto']);

secao('Planos e cobrança: cancelamento, alertas e equipe do sistema');
verificar('coordenação não cancela: 403', $noCobranca('assinatura/cancelar.php', [], $tPlanoComum1)['status'] === 403);
$r = $noCobranca('assinatura/cancelar.php', [], $tPlano2);
verificar('a gestão da escola 2 cancela: removida no Asaas, nenhum dado apagado', $r['status'] === 200
    && ($r['json']['dados']['situacao'] ?? '') === 'cancelada'
    && count(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'DELETE' && $p['rota'] === '/subscriptions/' . ($assinatura2['asaas_assinatura_id'] ?? ''))) === 1
    && (int) valor("SELECT count(*) FROM tb_aluno WHERE id_aluno = ?", [$zeca]) === 1, $r['texto']);
verificar('cancelar de novo: 409 sem_assinatura', ($noCobranca('assinatura/cancelar.php', [], $tPlano2)['json']['dados']['codigo'] ?? '') === 'sem_assinatura');
$r = $avisoAsaas(['id' => 'evt_removida_escola2', 'event' => 'SUBSCRIPTION_DELETED', 'subscription' => ['id' => $assinatura2['asaas_assinatura_id'] ?? '', 'deleted' => true]]);
verificar('aviso da assinatura removida: continua cancelada', ($r['json']['dados']['resultado'] ?? '') === 'processado'
    && ($assinaturaDaEscola($escola2)['situacao'] ?? '') === 'cancelada', $r['texto']);

$alertasAntes = count(emailsComAssunto('admin@escola.test', 'SUBSCRIPTION_SPLIT_DISABLED'));
$r = $avisoAsaas(['id' => 'evt_split_1', 'event' => 'SUBSCRIPTION_SPLIT_DISABLED',
    'subscription' => ['id' => $sub1, 'split' => [['walletId' => getenv('ASAAS_CARTEIRA_SOCIO'), 'disabledReason' => 'Carteira não autorizada']]]]);
$alerta = array_values(emailsComAssunto('admin@escola.test', 'SUBSCRIPTION_SPLIT_DISABLED'))[$alertasAntes] ?? [];
verificar('split desligado pelo Asaas: e-mail para a equipe com o motivo; a escola não muda', ($r['json']['dados']['resultado'] ?? '') === 'processado'
    && str_contains((string) ($alerta['texto'] ?? ''), 'Carteira não autorizada') && ($assinaturaDaEscola(1)['situacao'] ?? '') === 'ativa', $alerta ?: $r['texto']);

verificar('lista de assinaturas: outras contas não veem (404, como o resto da área da equipe)', post('admin/assinaturas.php', [], $tPlano1)['status'] === 404
    && post('admin/atualizarAssinatura.php', ['id_escola' => 1, 'situacao' => 'cortesia'], $tPlano1)['status'] === 404);
$r = post('admin/assinaturas.php', [], $tPlanoAdmin);
$linhasAdmin = array_column($r['json']['dados']['escolas'] ?? [], null, 'id_escola');
verificar('lista de assinaturas: as escolas, a situação, os totais e os últimos avisos', $r['status'] === 200
    && ($linhasAdmin[1]['situacao'] ?? '') === 'ativa' && ($linhasAdmin[$escola2]['situacao'] ?? '') === 'cancelada'
    && ($r['json']['dados']['totais']['cancelada'] ?? 0) >= 1 && count($r['json']['dados']['eventos_recentes'] ?? []) >= 5
    && ($r['json']['dados']['configuracao_faltando'] ?? null) === [], $r['texto']);
$r = post('admin/atualizarAssinatura.php', ['id_escola' => $escola2, 'situacao' => 'ativa', 'plano' => 'pro'], $tPlanoAdmin);
verificar('marcar como paga sem dizer até quando: 422', $r['status'] === 422, $r['texto']);
$r = post('admin/atualizarAssinatura.php', ['id_escola' => $escola2, 'situacao' => 'cortesia', 'observacao' => 'Escola piloto'], $tPlanoAdmin);
verificar('a equipe dá cortesia (Pro sem cobrança), com quem mudou e o lembrete do Asaas', $r['status'] === 200
    && ($r['json']['dados']['situacao'] ?? '') === 'cortesia' && ($r['json']['dados']['plano'] ?? '') === 'pro'
    && ($r['json']['dados']['observacao'] ?? '') === 'Escola piloto' && str_contains((string) ($r['json']['dados']['aviso'] ?? ''), 'Asaas')
    && (int) ($assinaturaDaEscola($escola2)['atualizado_por'] ?? 0) === $idAdmin, $r['texto']);
$r = $noCobranca('assinatura/situacao.php', [], $tPlano2);
verificar('com a cortesia, a escola 2 volta ao envio automático', ($r['json']['dados']['plano_efetivo'] ?? '') === 'pro'
    && ($r['json']['dados']['recursos']['envio_automatico'] ?? null) === true, $r['texto']);
$r = $noCobranca('admin/atualizarAssinatura.php', ['id_escola' => 1, 'situacao' => 'ativa', 'plano' => 'pro', 'pago_ate' => $diaLocal(90)], $tPlanoAdmin);
verificar('pagamento fora do Asaas (empenho): a equipe marca paga até a data', $r['status'] === 200
    && ($assinaturaDaEscola(1)['pago_ate'] ?? '') === $diaLocal(90) && ($r['json']['dados']['plano_efetivo'] ?? '') === 'pro', $r['texto']);

secao('Planos e cobrança: assinatura anual, limite de contas e software desktop');
$escola3 = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES ('Escola Anual') RETURNING id_escola");
$contaAnual = fn(string $email, string $papel, string $situacao) => (int) valor("INSERT INTO tb_coordenacao
    (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel, situacao, email_verificado_em)
    VALUES (?, ?, ?, ?, ?, ?, NOW()) RETURNING id_coordenacao", ["Conta $email", $email, password_hash('Senha@123', PASSWORD_BCRYPT), $escola3, $papel, $situacao]);
$idGestorAnual = $contaAnual('gestao@anual.test', 'gestor', 'ativo');
foreach (range(1, 4) as $n) {
    $contaAnual("coord$n@anual.test", 'coordenador', 'ativo');
}
$idPendenteAnual = $contaAnual('pendente@anual.test', 'coordenador', 'pendente');
$idDesativadaAnual = $contaAnual('desativada@anual.test', 'coordenador', 'desativado');
$tAnual = $tokenNovo($idGestorAnual);
$desktop = ['X-BioFrequencia-Cliente: desktop'];
$situacaoDaConta = fn(int $id) => (string) valor("SELECT situacao FROM tb_coordenacao WHERE id_coordenacao = ?", [$id]);
$ativasAnual = fn() => (int) valor("SELECT count(*) FROM tb_coordenacao WHERE id_escola = ? AND situacao = 'ativo'", [$escola3]);

$r = $noCobranca('assinatura/assinar.php', ['plano' => 'basico', 'ciclo' => 'anual', 'cpf_cnpj' => '11.222.333/0001-81',
    'nome' => 'APM da Escola Anual', 'email' => 'apm@anual.test'], $tAnual);
$assinatura3 = $assinaturaDaEscola($escola3);
$criacao3 = array_values(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'POST' && $p['rota'] === '/subscriptions'
    && ($p['corpo']['externalReference'] ?? '') === "escola:$escola3"))[0] ?? [];
verificar('assinatura anual: 201 com ciclo "anual"; no Asaas YEARLY, R$ 3.000 e o split de 50% do sócio', $r['status'] === 201
    && ($r['json']['dados']['ciclo'] ?? '') === 'anual' && valor("SELECT ciclo FROM tb_assinatura WHERE id_escola = ?", [$escola3]) === 'anual'
    && ($criacao3['corpo']['cycle'] ?? '') === 'YEARLY' && (float) ($criacao3['corpo']['value'] ?? 0) === 3000.0
    && count($criacao3['corpo']['split'] ?? []) === 1 && ($criacao3['corpo']['split'][0]['walletId'] ?? '') === getenv('ASAAS_CARTEIRA_SOCIO')
    && (float) ($criacao3['corpo']['split'][0]['percentualValue'] ?? 0) === 50.0 && str_contains((string) ($r['json']['mensagem'] ?? ''), 'anuidade'), [$r['texto'], $criacao3]);
verificar('ciclo inválido: 422 no campo "ciclo"', ($noCobranca('assinatura/assinar.php', ['ciclo' => 'semanal'] + $pedidoPro, $tAnual)['json']['dados']['campo'] ?? '') === 'ciclo');
$sub3 = (string) ($assinatura3['asaas_assinatura_id'] ?? '');
$paga3 = simularNoAsaas('/_simular/payments/' . ($assinatura3['cobranca_atual_id'] ?? ''), ['status' => 'CONFIRMED']);
$avisoAsaas(['id' => 'evt_anual_1', 'event' => 'PAYMENT_CONFIRMED', 'payment' => $paga3]);
$assinatura3 = $assinaturaDaEscola($escola3);
verificar('anuidade paga: ativa e paga por um ano (até o mesmo dia do ano seguinte)', ($assinatura3['situacao'] ?? '') === 'ativa'
    && ($assinatura3['pago_ate'] ?? '') === anoSeguinte($diaLocal(3)), $assinatura3);

// Software desktop: só no Pro.
$r = $noCobranca('user/dashboard.php', [], $tAnual, $desktop);
verificar('desktop no Básico: 403 recurso_do_plano_pro com o caminho para o Pro', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'recurso_do_plano_pro'
    && ($r['json']['mensagem'] ?? '') === 'O software desktop faz parte do plano Pro. Use o BioFrequência pelo site ou mude para o Pro em Escola › Plano.', $r['texto']);
$r = $noCobranca('conta/perfil.php', [], $tAnual, $desktop);
verificar('desktop no Básico: perfil e situação do plano abertos (para mostrar o aviso)', $r['status'] === 200
    && ($r['json']['dados']['plano']['software_desktop'] ?? null) === false && ($r['json']['dados']['plano']['limite_contas'] ?? 0) === 5
    && ($r['json']['dados']['plano']['ciclo'] ?? '') === 'anual'
    && $noCobranca('assinatura/situacao.php', [], $tAnual, $desktop)['status'] === 200, $r['texto']);
verificar('Básico sem o cabeçalho do desktop (site): 200', $noCobranca('user/dashboard.php', [], $tAnual)['status'] === 200);
verificar('desktop com a cobrança desligada: 200', post('user/dashboard.php', [], $tAnual, $desktop)['status'] === 200);

// Limite de contas: Básico 5.
$r = $noCobranca('escola/atualizarMembro.php', ['id_coordenacao' => $idPendenteAnual, 'acao' => 'aprovar'], $tAnual);
verificar('Básico com 5 contas ativas: aprovar a 6ª é 409 limite_de_contas (limite 5, em uso 5) e nada muda', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'limite_de_contas' && ($r['json']['dados']['limite'] ?? 0) === 5
    && ($r['json']['dados']['em_uso'] ?? 0) === 5 && $situacaoDaConta($idPendenteAnual) === 'pendente' && $ativasAnual() === 5, $r['texto']);
$r = $noCobranca('escola/atualizarMembro.php', ['id_coordenacao' => $idDesativadaAnual, 'acao' => 'reativar'], $tAnual);
verificar('Básico no limite: reativar também é 409 limite_de_contas', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'limite_de_contas' && $situacaoDaConta($idDesativadaAnual) === 'desativado', $r['texto']);
$r = post('escola/atualizarMembro.php', ['id_coordenacao' => $idPendenteAnual, 'acao' => 'aprovar'], $tAnual);
verificar('cobrança desligada: sem limite de contas', $r['status'] === 200 && $situacaoDaConta($idPendenteAnual) === 'ativo', $r['texto']);
sql("UPDATE tb_coordenacao SET situacao = 'pendente' WHERE id_coordenacao = ?", [$idPendenteAnual]);
$r = $noCobranca('admin/atualizarConta.php', ['id_coordenacao' => $idPendenteAnual, 'acao' => 'aprovar'], $tPlanoAdmin);
verificar('equipe do sistema (ADMIN_EMAILS) aprova mesmo no limite', $r['status'] === 200 && $situacaoDaConta($idPendenteAnual) === 'ativo', $r['texto']);
sql("UPDATE tb_coordenacao SET situacao = 'pendente' WHERE id_coordenacao = ?", [$idPendenteAnual]);

// Troca de plano na anual: só na renovação.
$r = $noCobranca('assinatura/trocarPlano.php', ['plano' => 'pro'], $tAnual);
$troca3 = array_values(array_filter(pedidosAoAsaas(), fn($p) => $p['metodo'] === 'PUT' && $p['rota'] === "/subscriptions/$sub3"));
verificar('anual Básico -> Pro: pendente até a renovação (continua Básico), com a mensagem da renovação', $r['status'] === 200
    && ($r['json']['dados']['plano'] ?? '') === 'basico' && ($r['json']['dados']['plano_pendente'] ?? '') === 'pro'
    && ($r['json']['dados']['plano_efetivo'] ?? '') === 'basico' && ($r['json']['dados']['ciclo'] ?? '') === 'anual'
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'renovação') && str_contains((string) ($r['json']['mensagem'] ?? ''), 'R$ 4.500,00'), $r['texto']);
verificar('Asaas: a troca na anual manda o valor anual do Pro, sem o campo split', count($troca3) === 1
    && (float) ($troca3[0]['corpo']['value'] ?? 0) === 4500.0 && !array_key_exists('split', $troca3[0]['corpo']), $troca3);
verificar('trocar de ciclo pela troca de plano: 409 troca_de_ciclo (cancele e assine de novo)',
    ($noCobranca('assinatura/trocarPlano.php', ['plano' => 'basico', 'ciclo' => 'mensal'], $tAnual)['json']['dados']['codigo'] ?? '') === 'troca_de_ciclo');
$renovacao = simularNoAsaas("/_simular/subscriptions/$sub3/payments", ['dueDate' => $assinatura3['pago_ate'], 'status' => 'RECEIVED']);
$avisoAsaas(['id' => 'evt_anual_2', 'event' => 'PAYMENT_RECEIVED', 'payment' => $renovacao]);
$assinatura3 = $assinaturaDaEscola($escola3);
verificar('renovação paga com o valor do Pro: vira Pro e paga por mais um ano', (float) ($renovacao['value'] ?? 0) === 4500.0
    && ($assinatura3['plano'] ?? '') === 'pro' && $assinatura3['plano_pendente'] === null
    && ($assinatura3['pago_ate'] ?? '') === anoSeguinte(anoSeguinte($diaLocal(3))), $assinatura3);

verificar('desktop no Pro: 200', $noCobranca('user/dashboard.php', [], $tAnual, $desktop)['status'] === 200);
$r = $noCobranca('escola/atualizarMembro.php', ['id_coordenacao' => $idPendenteAnual, 'acao' => 'aprovar'], $tAnual);
$r2 = $noCobranca('escola/atualizarMembro.php', ['id_coordenacao' => $idDesativadaAnual, 'acao' => 'reativar'], $tAnual);
verificar('Pro: aprova e reativa acima de 5', $r['status'] === 200 && $r2['status'] === 200 && $ativasAnual() === 7, [$r['texto'], $r2['texto']]);
foreach (range(5, 12) as $n) {
    $contaAnual("coord$n@anual.test", 'coordenador', 'ativo');
}
$idPendente2Anual = $contaAnual('pendente2@anual.test', 'coordenador', 'pendente');
$r = $noCobranca('escola/atualizarMembro.php', ['id_coordenacao' => $idPendente2Anual, 'acao' => 'aprovar'], $tAnual);
verificar('Pro com 15 contas ativas: aprovar a 16ª é 409 limite_de_contas (limite 15, em uso 15)', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'limite_de_contas' && ($r['json']['dados']['limite'] ?? 0) === 15
    && ($r['json']['dados']['em_uso'] ?? 0) === 15 && $situacaoDaConta($idPendente2Anual) === 'pendente', $r['texto']);

// ------------------------------------------------------------ app da família (migração 023)
secao('App BioFrequência Família: escolas liberadas, código por e-mail e só os próprios filhos');
// A API com a cobrança ligada tem FAMILIA_ATIVA=1, que ali não vale (só o Pro);
// a sem a cobrança não tem: o app fica desligado (o padrão).
$redeFamilia = '203.0.113.10';
$naFamilia = fn(string $caminho, array $corpo = [], ?string $token = null, ?string $rede = null) =>
    naApiComCobranca(fn() => post($caminho, $corpo, $token, ['X-Forwarded-For: ' . ($rede ?? $redeFamilia)]));
$semCobrancaFamilia = fn(string $caminho, array $corpo = [], ?string $token = null) =>
    post($caminho, $corpo, $token, ['X-Forwarded-For: ' . $redeFamilia]);
$liberarPedidos = function (): void {
    sql("DELETE FROM tb_pedido_codigo_familia");
    sql("DELETE FROM tb_tentativa_login");
};
/** O código do e-mail de número $antes (0 = o primeiro) para o endereço, esperando o envio (sai depois da resposta). */
$codigoFamilia = function (string $email, int $antes): string {
    for ($i = 0; $i < 50 && count(emailsPara($email)) <= $antes; $i++) {
        usleep(100000);
    }
    $mensagem = array_values(emailsPara($email))[$antes] ?? [];
    return preg_match('/\n(\d{6})\n/', (string) ($mensagem['texto'] ?? ''), $m) ? $m[1] : '';
};
$esperarSemEmail = function (string $email, int $antes): bool {
    usleep(1500000);
    return count(emailsPara($email)) === $antes;
};

$escolaFamPro = (int) valor("INSERT INTO tb_escola (nome_escola, municipio) VALUES ('Escola Família Pro', 'Campinas') RETURNING id_escola");
$escolaFamBasico = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES ('Escola Família Básico') RETURNING id_escola");
sql("INSERT INTO tb_assinatura (id_escola, plano, situacao) VALUES (?, 'pro', 'cortesia')", [$escolaFamPro]);
sql("INSERT INTO tb_assinatura (id_escola, plano, situacao, pago_ate) VALUES (?, 'basico', 'ativa', ?)", [$escolaFamBasico, $diaLocal(30)]);
$coordFam = fn(int $idEscola, string $email) => (int) valor("INSERT INTO tb_coordenacao
    (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel, situacao, email_verificado_em)
    VALUES (?, ?, ?, ?, 'gestor', 'ativo', NOW()) RETURNING id_coordenacao", ["Gestão $email", $email, password_hash('Senha@123', PASSWORD_BCRYPT), $idEscola]);
$idCoordFamPro = $coordFam($escolaFamPro, 'gestao@familiapro.test');
$idCoordFamBasico = $coordFam($escolaFamBasico, 'gestao@familiabasico.test');
$salaFamPro = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('5A', 'Matutino', ?) RETURNING id_sala", [$escolaFamPro]);
$salaFamBasico = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('3B', 'Vespertino', ?) RETURNING id_sala", [$escolaFamBasico]);
$alunoFam = fn(string $nome, int $sala, string $situacao = 'ativo') => (int) valor("INSERT INTO tb_aluno (nome_aluno, id_sala, genero_aluno, situacao_aluno)
    VALUES (?, ?, 'Indefinido', ?) RETURNING id_aluno", [$nome, $sala, $situacao]);
$filhoPro = $alunoFam('LUIZA FAMÍLIA', $salaFamPro);
$filhoPro2 = $alunoFam('PEDRO FAMÍLIA', $salaFamPro);
$filhoBasico = $alunoFam('RAFAEL FAMÍLIA', $salaFamBasico);
$alunoDeOutro = $alunoFam('OUTRA CRIANÇA', $salaFamPro);
$exAlunoFam = $alunoFam('JÚLIA TRANSFERIDA', $salaFamPro, 'transferido');
$respFam = function (string $nome, string $cpf, ?string $email, int $idEscola, array $alunos) {
    $id = (int) valor("INSERT INTO tb_responsavel (nome_responsavel, cpf_responsavel, email_responsavel, genero_responsavel, canal_preferido, id_escola)
        VALUES (?, ?, ?, 'Feminino', ?, ?) RETURNING id_responsavel", [$nome, $cpf, $email, $email === null ? 'whatsapp' : 'email', $idEscola]);
    foreach ($alunos as $idAluno) {
        sql("INSERT INTO tb_aluno_responsavel (id_aluno, id_responsavel, parentesco) VALUES (?, ?, 'mãe')", [$idAluno, $id]);
    }
    return $id;
};
$cpfFam = gerarCpf(900);
$cpfFamFormatado = substr($cpfFam, 0, 3) . '.' . substr($cpfFam, 3, 3) . '.' . substr($cpfFam, 6, 3) . '-' . substr($cpfFam, 9);
$cpfOutroFam = gerarCpf(901);
$cpfSoBasico = gerarCpf(902);
$cpfSemEmail = gerarCpf(903);
$cpfInexistente = gerarCpf(904);
// A mesma mãe (mesmo CPF) nas duas escolas, com um e-mail em cada uma.
$respFamPro = $respFam('Maria Família', $cpfFam, 'maria@familia.test', $escolaFamPro, [$filhoPro, $filhoPro2, $exAlunoFam]);
$respFamBasico = $respFam('Maria Família', $cpfFam, 'maria.basico@familia.test', $escolaFamBasico, [$filhoBasico]);
$respOutroFam = $respFam('Outra Mãe', $cpfOutroFam, 'outra@familia.test', $escolaFamPro, [$alunoDeOutro]);
$respFam('Só Básico', $cpfSoBasico, 'sobasico@familia.test', $escolaFamBasico, [$filhoBasico]);
$respFam('Sem E-mail', $cpfSemEmail, null, $escolaFamPro, [$alunoDeOutro]);

[$dFam1, $dFam2] = [$diasLetivos[0], $diasLetivos[1]];
$atrasoFam = fn(int $aluno, int $coord, string $quando, ?string $motivo = null, bool $cancelado = false) => (int) valor("INSERT INTO tb_atraso
    (id_aluno, id_coordenacao, dta_atraso, motivo_atraso, observacao_atraso, cancelado_em) VALUES (?, ?, ?, ?, 'Nota interna da escola', ?) RETURNING id_atraso",
    [$aluno, $coord, localParaUtcTeste($quando), $motivo, $cancelado ? gmdate('Y-m-d H:i:s') : null]);
$atrasoVisivel = $atrasoFam($filhoPro, $idCoordFamPro, "$dFam1 07:40", 'Ônibus atrasou');
$atrasoFam($filhoPro, $idCoordFamPro, "$dFam2 07:50", 'Cancelado pela escola', true);
$atrasoAntigo = $atrasoFam($filhoPro, $idCoordFamPro, $diaLocal(-60) . ' 07:35');
$atrasoFam($alunoDeOutro, $idCoordFamPro, "$dFam1 07:45");
$atrasoFam($filhoBasico, $idCoordFamBasico, "$dFam1 13:20");
sql("INSERT INTO tb_saida_antecipada (id_aluno, id_coordenacao, dta_saida, motivo_saida, justificado_saida, observacao_saida, retirado_por)
    VALUES (?, ?, ?, 'Consulta médica', true, 'Nota interna da escola', 'Maria (mãe)')", [$filhoPro, $idCoordFamPro, localParaUtcTeste("$dFam2 10:15")]);
sql("INSERT INTO tb_presenca (id_aluno, dia_letivo, registrada_em, metodo, id_coordenacao) VALUES (?, ?, ?, 'facial', ?)",
    [$filhoPro, $dFam1, localParaUtcTeste("$dFam1 07:40"), $idCoordFamPro]);
sql("INSERT INTO tb_presenca (id_aluno, dia_letivo, registrada_em, metodo, id_coordenacao) VALUES (?, ?, ?, 'manual', ?)",
    [$filhoPro2, $dFam1, localParaUtcTeste("$dFam1 07:00"), $idCoordFamPro]);
$avisoFam = fn(int $aluno, int $resp, string $mensagem, string $status, string $canal) => sql("INSERT INTO tb_notificacao
    (id_aluno, id_responsavel, mensagem, status_notificacao, canal, tipo_aviso, data_envio_notificacao, assunto)
    VALUES (?, ?, ?, ?, ?, 'atrasos', ?, 'Aviso da escola')", [$aluno, $resp, $mensagem, $status, $canal, $status === 'Enviado' ? gmdate('Y-m-d H:i:00') : null]);
$avisoFam($filhoPro, $respFamPro, 'Luiza chegou atrasada hoje.', 'Enviado', 'email');
$avisoFam($filhoPro, $respFamPro, 'Luiza chegou atrasada hoje.', 'Enviado', 'whatsapp');
$avisoFam($filhoPro, $respFamPro, 'Mensagem que não saiu.', 'Pendente', 'email');
$avisoFam($alunoDeOutro, $respOutroFam, 'Aviso de outra família.', 'Enviado', 'email');
$avisoFam($filhoBasico, $respFamBasico, 'Aviso da escola do Básico.', 'Enviado', 'email');
$liberarPedidos();

// Cobrança desligada, sem FAMILIA_ATIVA: o app fica desligado.
$emailsMaria = count(emailsPara('maria@familia.test'));
$r = $semCobrancaFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
verificar('cobrança desligada, sem FAMILIA_ATIVA: a mesma resposta genérica e nenhum código sai', $r['status'] === 200
    && ($r['json']['mensagem'] ?? '') === 'Se o CPF estiver cadastrado, enviamos um código para o e-mail informado à escola.'
    && $esperarSemEmail('maria@familia.test', $emailsMaria) && (int) valor("SELECT count(*) FROM tb_codigo_familia") === 0, $r['texto']);
verificar('cobrança desligada: entrar com qualquer código é recusado (401)',
    $semCobrancaFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => '123456'])['status'] === 401);
$liberarPedidos();

// Pedido do código: a mesma resposta para todo CPF válido.
$respostas = [];
foreach ([$cpfInexistente, $cpfSoBasico, $cpfSemEmail, $cpfFamFormatado] as $i => $cpfPedido) {
    $respostas[] = $naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfPedido], null, "203.0.113.2$i");
}
verificar('pedido do código: CPF inexistente, só no Básico, sem e-mail e cadastrado recebem exatamente a mesma resposta',
    count(array_unique(array_map(fn($r) => $r['status'] . $r['texto'], $respostas))) === 1 && $respostas[0]['status'] === 200
    && ($respostas[0]['json']['mensagem'] ?? '') === 'Se o CPF estiver cadastrado, enviamos um código para o e-mail informado à escola.'
    && array_key_exists('dados', $respostas[0]['json'] ?? []) && $respostas[0]['json']['dados'] === null, array_column($respostas, 'texto'));
$codigo1 = $codigoFamilia('maria@familia.test', $emailsMaria);
$emailCodigo = array_values(emailsPara('maria@familia.test'))[$emailsMaria] ?? [];
verificar('o código vai só ao e-mail do cadastro da escola Pro, em português', preg_match('/^\d{6}$/', $codigo1) === 1
    && ($emailCodigo['assunto'] ?? '') === 'Seu código de acesso ao BioFrequência Família'
    && str_contains((string) ($emailCodigo['texto'] ?? ''), 'Olá, Maria!') && str_contains((string) ($emailCodigo['texto'] ?? ''), 'vale por 10 minutos')
    && emailsPara('maria.basico@familia.test') === [] && emailsPara('sobasico@familia.test') === [], $emailCodigo);
verificar('o banco guarda só os HMACs: nem o código nem o CPF em texto', (int) valor("SELECT count(*) FROM tb_codigo_familia") === 1
    && (int) valor("SELECT count(*) FROM tb_codigo_familia WHERE codigo_hash LIKE ? OR chave_cpf LIKE ?", ["%$codigo1%", "%$cpfFam%"]) === 0
    && (int) valor("SELECT count(*) FROM tb_pedido_codigo_familia WHERE chave_cpf LIKE ? OR chave_rede LIKE '%203.0.113%'", ["%$cpfFam%"]) === 0
    && (int) valor("SELECT count(*) FROM tb_pedido_codigo_familia") === 4);
verificar('CPF inválido: 422 no campo cpf', ($naFamilia('familia/solicitarCodigo.php', ['cpf' => '123.456.789-00'])['json']['dados']['campo'] ?? '') === 'cpf');

$r = $naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam], null, '203.0.113.30');
$r2 = $naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfInexistente], null, '203.0.113.31');
verificar('outro pedido antes de 1 minuto: 429 com a espera, com ou sem cadastro (a espera não revela o CPF)', $r['status'] === 429
    && $r2['status'] === 429 && ($r['json']['dados']['espera_segundos'] ?? 0) > 0 && ($r['json']['dados']['espera_segundos'] ?? 99) <= 60
    && ($r['json']['mensagem'] ?? '') === ($r2['json']['mensagem'] ?? '-') && ($r['h']['retry-after'] ?? '') !== '', [$r['texto'], $r2['texto']]);

// Entrar com o código.
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigo1 === '000000' ? '000001' : '000000']);
verificar('código errado: 401 genérico e a tentativa contada', $r['status'] === 401
    && ($r['json']['mensagem'] ?? '') === 'Código inválido ou vencido. Confira o código ou peça um novo.'
    && (int) valor("SELECT tentativas FROM tb_codigo_familia ORDER BY id_codigo DESC LIMIT 1") === 1, $r['texto']);
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfInexistente, 'codigo' => '123456']);
verificar('CPF sem código: a mesma recusa do código errado', $r['status'] === 401
    && ($r['json']['mensagem'] ?? '') === 'Código inválido ou vencido. Confira o código ou peça um novo.', $r['texto']);
verificar('código fora do formato: 422 no campo codigo', ($naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => '12ab'])['json']['dados']['campo'] ?? '') === 'codigo');
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFamFormatado, 'codigo' => $codigo1, 'lembrar' => true]);
$tFam = (string) ($r['json']['dados']['token'] ?? '');
$sessaoFam = sql("SELECT cpf_responsavel, lembrar, EXTRACT(EPOCH FROM (expira_em - NOW()))::int AS segundos FROM tb_sessao_familia")[0] ?? [];
verificar('código certo: token, nome e só a escola Pro; sessão de 30 dias com "lembrar"', $r['status'] === 200 && $tFam !== ''
    && ($r['json']['dados']['nome'] ?? '') === 'Maria Família'
    && ($r['json']['dados']['escolas'] ?? null) === [['id_escola' => $escolaFamPro, 'nome_escola' => 'Escola Família Pro', 'municipio' => 'Campinas']]
    && ($sessaoFam['cpf_responsavel'] ?? '') === $cpfFam && ($sessaoFam['segundos'] ?? 0) > 29 * 86400
    && (int) valor("SELECT count(*) FROM tb_codigo_familia WHERE usado_em IS NOT NULL") === 1, [$r['texto'], $sessaoFam]);
verificar('o código só vale uma vez', $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigo1])['status'] === 401);

// Tentativas: 5 erradas esgotam o código (e o limite de login espera).
$liberarPedidos();
$emailsMaria = count(emailsPara('maria@familia.test'));
$naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
$codigo2 = $codigoFamilia('maria@familia.test', $emailsMaria);
$errado = $codigo2 === '999999' ? '999998' : '999999';
$statusErrados = [];
foreach (range(1, 5) as $n) {
    $statusErrados[] = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $errado])['status'];
}
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigo2]);
verificar('5 códigos errados: 401 cada um; depois, até o certo espera pelo limite de login (429)', $statusErrados === [401, 401, 401, 401, 401]
    && $r['status'] === 429 && ($r['json']['dados']['espera_segundos'] ?? 0) > 0, [$statusErrados, $r['texto']]);
verificar('os erros de código da família contam numa rede própria: não bloqueiam o login da equipe na mesma rede',
    (int) valor("SELECT count(*) FROM tb_tentativa_login WHERE chave_rede = ?", [hash_hmac('sha256', $redeFamilia, $jwtSecret)]) === 0
    && (int) valor("SELECT count(*) FROM tb_tentativa_login WHERE chave_rede = ?", [hash_hmac('sha256', 'familia|' . $redeFamilia, $jwtSecret)]) === 5);
sql("DELETE FROM tb_tentativa_login");
verificar('código com 5 tentativas erradas: nem o certo entra', $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigo2])['status'] === 401);

// Validade: 10 minutos.
$liberarPedidos();
$emailsMaria = count(emailsPara('maria@familia.test'));
$naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
$codigo3 = $codigoFamilia('maria@familia.test', $emailsMaria);
$validade = (int) valor("SELECT EXTRACT(EPOCH FROM (expira_em - criado_em))::int FROM tb_codigo_familia ORDER BY id_codigo DESC LIMIT 1");
sql("UPDATE tb_codigo_familia SET expira_em = NOW() - INTERVAL '1 second' WHERE usado_em IS NULL");
verificar('o código vale 10 minutos; vencido, não entra', $validade === 600
    && $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigo3])['status'] === 401, $validade);

// Pedir outro vence o anterior.
$liberarPedidos();
$emailsMaria = count(emailsPara('maria@familia.test'));
$naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
$codigoA = $codigoFamilia('maria@familia.test', $emailsMaria);
$liberarPedidos();
$naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
$codigoB = $codigoFamilia('maria@familia.test', $emailsMaria + 1);
$rA = $codigoA !== $codigoB ? $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigoA])['status'] : 401;
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigoB]);
$tFam2 = (string) ($r['json']['dados']['token'] ?? '');
verificar('o código novo vence o anterior; sem "lembrar", sessão de 1 dia', $rA === 401 && $r['status'] === 200 && $tFam2 !== ''
    && (int) valor("SELECT EXTRACT(EPOCH FROM (expira_em - NOW()))::int FROM tb_sessao_familia WHERE lembrar = false ORDER BY criado_em DESC LIMIT 1") <= 86400, $r['texto']);

// Os dados: só os próprios filhos, nas escolas liberadas.
$r = $naFamilia('familia/perfil.php', [], $tFam);
verificar('perfil: o nome e só a escola Pro (o cadastro da escola do Básico fica de fora)', $r['status'] === 200
    && ($r['json']['dados']['nome'] ?? '') === 'Maria Família' && array_column($r['json']['dados']['escolas'] ?? [], 'id_escola') === [$escolaFamPro], $r['texto']);
$r = $naFamilia('familia/filhos.php', [], $tFam);
$filhosFam = $r['json']['dados']['filhos'] ?? [];
verificar('filhos: só os alunos ativos vinculados a ela na escola Pro (nem o do Básico, nem o transferido, nem o de outra família)', $r['status'] === 200
    && array_column($filhosFam, 'id_aluno') === [$filhoPro, $filhoPro2]
    && ($filhosFam[0] ?? []) === ['id_aluno' => $filhoPro, 'nome_aluno' => 'LUIZA FAMÍLIA', 'turma' => '5A', 'periodo' => 'Matutino',
        'escola' => 'Escola Família Pro', 'id_escola' => $escolaFamPro, 'parentesco' => 'mãe'], $r['texto']);
$r = $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro], $tFam);
$registrosFam = $r['json']['dados']['registros'] ?? [];
$porTipo = array_column($registrosFam, null, 'tipo');
verificar('registros: entrada, entrada atrasada e saída antecipada dos últimos 30 dias, sem os cancelados', $r['status'] === 200
    && ($r['json']['dados']['resumo'] ?? []) === ['presenca' => 1, 'entrada_atrasada' => 1, 'saida_antecipada' => 1]
    && count($registrosFam) === 3 && ($r['json']['dados']['total_registros'] ?? 0) === 3
    && ($porTipo['entrada_atrasada']['id'] ?? 0) === $atrasoVisivel && ($porTipo['entrada_atrasada']['data'] ?? '') === $dFam1
    && ($porTipo['entrada_atrasada']['hora'] ?? '') === '07:40' && ($porTipo['entrada_atrasada']['motivo'] ?? '') === 'Ônibus atrasou'
    && ($porTipo['saida_antecipada']['retirado_por'] ?? '') === 'Maria (mãe)' && ($porTipo['saida_antecipada']['justificado'] ?? null) === true
    && ($porTipo['presenca']['metodo'] ?? '') === 'facial' && str_ends_with((string) ($porTipo['presenca']['momento'] ?? ''), 'Z'), $r['texto']);
verificar('registros: nada interno da escola (observação, quem registrou)', !str_contains($r['texto'], 'Nota interna')
    && !str_contains($r['texto'], 'gestao@familiapro.test') && !str_contains($r['texto'], 'Gest'));
$r = $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro, 'tipo' => 'entrada_atrasada', 'periodo' => ['inicio' => $diaLocal(-90)]], $tFam);
verificar('registros: período e tipo escolhidos (inclui a entrada atrasada de 60 dias atrás)', $r['status'] === 200
    && array_column($r['json']['dados']['registros'] ?? [], 'id') === [$atrasoVisivel, $atrasoAntigo]
    && ($r['json']['dados']['periodo'] ?? []) === ['inicio' => $diaLocal(-90), 'fim' => $hoje], $r['texto']);
$r = $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro, 'por_pagina' => 1, 'pagina' => 2], $tFam);
verificar('registros: paginados', ($r['json']['dados']['total_paginas'] ?? 0) === 3 && count($r['json']['dados']['registros'] ?? []) === 1
    && ($r['json']['dados']['registros'][0]['tipo'] ?? '') === ($registrosFam[1]['tipo'] ?? '-'), $r['texto']);
$naoEncontrados = array_map(fn($idAluno) => $naFamilia('familia/registros.php', ['id_aluno' => $idAluno], $tFam)['status'],
    [$filhoBasico, $alunoDeOutro, $exAlunoFam, 999999]);
verificar('registros: filho na escola do Básico, filho de outra família, transferido e inexistente: 404 igual', $naoEncontrados === [404, 404, 404, 404], $naoEncontrados);
verificar('registros: período maior que 366 dias e tipo inválido: 422', $naFamilia('familia/registros.php',
    ['id_aluno' => $filhoPro, 'periodo' => ['inicio' => '2020-01-01', 'fim' => $hoje]], $tFam)['status'] === 422
    && $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro, 'tipo' => 'falta'], $tFam)['status'] === 422);
$r = $naFamilia('familia/avisos.php', [], $tFam);
$avisosFam = $r['json']['dados']['avisos'] ?? [];
verificar('avisos: só os enviados a ela sobre os filhos na escola Pro, uma vez por mensagem com os canais', $r['status'] === 200
    && count($avisosFam) === 1 && ($avisosFam[0]['mensagem'] ?? '') === 'Luiza chegou atrasada hoje.'
    && ($avisosFam[0]['canais'] ?? []) === ['email', 'whatsapp'] && ($avisosFam[0]['id_aluno'] ?? 0) === $filhoPro
    && ($avisosFam[0]['assunto'] ?? '') === 'Aviso da escola' && ($r['json']['dados']['total_registros'] ?? 0) === 1, $r['texto']);
verificar('avisos de um filho de outra família: lista vazia', ($naFamilia('familia/avisos.php', ['id_aluno' => $alunoDeOutro], $tFam)['json']['dados']['avisos'] ?? null) === []);

// O vínculo e a escola são conferidos a cada requisição.
sql("DELETE FROM tb_aluno_responsavel WHERE id_aluno = ? AND id_responsavel = ?", [$filhoPro2, $respFamPro]);
verificar('vínculo removido pela escola: o filho some na hora, com o mesmo token', $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro2], $tFam)['status'] === 404
    && array_column($naFamilia('familia/filhos.php', [], $tFam)['json']['dados']['filhos'] ?? [], 'id_aluno') === [$filhoPro]);
sql("INSERT INTO tb_aluno_responsavel (id_aluno, id_responsavel, parentesco) VALUES (?, ?, 'mãe')", [$filhoPro2, $respFamPro]);
sql("UPDATE tb_assinatura SET situacao = 'cancelada', pago_ate = ? WHERE id_escola = ?", [$diaLocal(-1), $escolaFamPro]);
$r = $naFamilia('familia/filhos.php', [], $tFam);
verificar('escola deixa de ser Pro: 403 familia_indisponivel na próxima requisição', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'familia_indisponivel', $r['texto']);
sql("UPDATE tb_assinatura SET situacao = 'cortesia', pago_ate = NULL WHERE id_escola = ?", [$escolaFamPro]);
$r = $semCobrancaFamilia('familia/perfil.php', [], $tFam);
verificar('cobrança desligada sem FAMILIA_ATIVA: o token válido também recebe 403 familia_indisponivel', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'familia_indisponivel', $r['texto']);

// Tokens: o da equipe não vale aqui, e o da família não vale na equipe.
$tokenEquipeFam = $tokenNovo($idCoordFamPro);
verificar('token da equipe da escola nos endpoints da família: 401', $naFamilia('familia/perfil.php', [], $tokenEquipeFam)['status'] === 401
    && $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro], $tokenEquipeFam)['status'] === 401
    && $naFamilia('conta/perfil.php', [], $tokenEquipeFam)['status'] === 200);
verificar('token da família nos endpoints da equipe: 401 (com e sem a cobrança)', $naFamilia('conta/perfil.php', [], $tFam)['status'] === 401
    && post('user/historicoAluno.php', ['id_aluno' => $filhoPro], $tFam)['status'] === 401);
$sidFam = (string) valor("SELECT id_sessao FROM tb_sessao_familia WHERE lembrar = true LIMIT 1");
$forjado = jwtHs256(['iss' => 'biofrequencia-api', 'escopo' => 'familia', 'iat' => time(), 'exp' => time() + 3600, 'sub' => $sidFam, 'sid' => $sidFam], $jwtSecret);
verificar('token da família assinado com a chave da equipe: 401 (chaves separadas)', $naFamilia('familia/perfil.php', [], $forjado)['status'] === 401
    && post('conta/perfil.php', [], $forjado)['status'] === 401);
verificar('sem token: 401', $naFamilia('familia/filhos.php')['status'] === 401);

// Sessão revogada.
$r = $naFamilia('familia/sair.php', [], $tFam2);
verificar('sair: encerra a sessão e o token deixa de valer na hora', $r['status'] === 200
    && $naFamilia('familia/perfil.php', [], $tFam2)['status'] === 401
    && (int) valor("SELECT count(*) FROM tb_sessao_familia WHERE encerrada_em IS NOT NULL") === 1, $r['texto']);
sql("UPDATE tb_sessao_familia SET encerrada_em = NOW() WHERE id_sessao = ?", [$sidFam]);
$r = $naFamilia('familia/perfil.php', [], $tFam);
verificar('sessão encerrada no banco: 401 "Sessão encerrada"', $r['status'] === 401
    && ($r['json']['mensagem'] ?? '') === 'Sessão encerrada. Entre de novo.', $r['texto']);

// Mesmo CPF em duas escolas Pro com e-mails diferentes (ex.: a escola B cadastrou
// o e-mail errado): cada e-mail recebe o próprio código e abre só os cadastros dele.
$escolaFamPro2 = (int) valor("INSERT INTO tb_escola (nome_escola, municipio) VALUES ('Escola Família Pro 2', 'Santos') RETURNING id_escola");
sql("INSERT INTO tb_assinatura (id_escola, plano, situacao) VALUES (?, 'pro', 'cortesia')", [$escolaFamPro2]);
$salaFamPro2 = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('2C', 'Matutino', ?) RETURNING id_sala", [$escolaFamPro2]);
$filhoEscola2 = $alunoFam('TOMÁS OUTRA ESCOLA', $salaFamPro2);
$respFamPro2 = $respFam('Maria Família', $cpfFam, 'outro.contato@familia.test', $escolaFamPro2, [$filhoEscola2]);
$liberarPedidos();
sql("DELETE FROM tb_codigo_familia");
$emailsMaria = count(emailsPara('maria@familia.test'));
$naFamilia('familia/solicitarCodigo.php', ['cpf' => $cpfFam]);
$codigoMaria = $codigoFamilia('maria@familia.test', $emailsMaria);
$codigoOutroContato = $codigoFamilia('outro.contato@familia.test', 0);
verificar('mesmo CPF em duas escolas Pro com e-mails diferentes: um código diferente para cada e-mail',
    preg_match('/^\d{6}$/', $codigoMaria) === 1 && preg_match('/^\d{6}$/', $codigoOutroContato) === 1 && $codigoMaria !== $codigoOutroContato
    && (int) valor("SELECT count(DISTINCT chave_email) FROM tb_codigo_familia WHERE usado_em IS NULL AND expira_em > NOW()") === 2,
    [$codigoMaria, $codigoOutroContato]);
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigoOutroContato]);
$tOutroContato = (string) ($r['json']['dados']['token'] ?? '');
$filhosOutroContato = $naFamilia('familia/filhos.php', [], $tOutroContato)['json']['dados']['filhos'] ?? null;
verificar('o código do e-mail da escola B abre só a escola B: nada dos filhos da escola A', $r['status'] === 200
    && array_column($r['json']['dados']['escolas'] ?? [], 'id_escola') === [$escolaFamPro2]
    && is_array($filhosOutroContato) && array_column($filhosOutroContato, 'id_aluno') === [$filhoEscola2]
    && $naFamilia('familia/registros.php', ['id_aluno' => $filhoPro], $tOutroContato)['status'] === 404
    && ($naFamilia('familia/avisos.php', [], $tOutroContato)['json']['dados']['avisos'] ?? null) === [], [$r['texto'], $filhosOutroContato]);
$r = $naFamilia('familia/entrar.php', ['cpf' => $cpfFam, 'codigo' => $codigoMaria]);
$tMaria = (string) ($r['json']['dados']['token'] ?? '');
verificar('o código do e-mail da escola A abre só a escola A', $r['status'] === 200
    && array_column($r['json']['dados']['escolas'] ?? [], 'id_escola') === [$escolaFamPro]
    && array_column($naFamilia('familia/filhos.php', [], $tMaria)['json']['dados']['filhos'] ?? [], 'id_aluno') === [$filhoPro, $filhoPro2]
    && $naFamilia('familia/registros.php', ['id_aluno' => $filhoEscola2], $tMaria)['status'] === 404, $r['texto']);

// A escola B corrige o e-mail: a sessão aberta pelo e-mail antigo cai na hora.
$encerradasAntes = (int) valor("SELECT count(*) FROM tb_sessao_familia WHERE encerrada_em IS NOT NULL");
sql("UPDATE tb_responsavel SET email_responsavel = 'maria@familia.test' WHERE id_responsavel = ?", [$respFamPro2]);
$r = $naFamilia('familia/filhos.php', [], $tOutroContato);
verificar('e-mail corrigido pela escola: a sessão daquele e-mail recebe 401 e fica encerrada', $r['status'] === 401
    && ($r['json']['mensagem'] ?? '') === 'Sessão encerrada. Entre de novo.'
    && $naFamilia('familia/perfil.php', [], $tOutroContato)['status'] === 401
    && (int) valor("SELECT count(*) FROM tb_sessao_familia WHERE encerrada_em IS NOT NULL") === $encerradasAntes + 1, $r['texto']);
verificar('com o e-mail certo nas duas escolas, a sessão dele passa a ver os filhos das duas',
    array_column($naFamilia('familia/filhos.php', [], $tMaria)['json']['dados']['filhos'] ?? [], 'id_aluno') === [$filhoPro, $filhoPro2, $filhoEscola2]);
sql("UPDATE tb_responsavel SET cpf_responsavel = ? WHERE id_responsavel IN (?, ?)", [gerarCpf(905), $respFamPro, $respFamPro2]);
verificar('CPF trocado pela escola: a sessão cai (401)', $naFamilia('familia/perfil.php', [], $tMaria)['status'] === 401);
sql("UPDATE tb_responsavel SET cpf_responsavel = ? WHERE id_responsavel IN (?, ?)", [$cpfFam, $respFamPro, $respFamPro2]);

// Limite por rede: 20 pedidos por hora.
$liberarPedidos();
$statusRede = [];
foreach (range(1, 21) as $n) {
    $statusRede[] = $naFamilia('familia/solicitarCodigo.php', ['cpf' => gerarCpf(1000 + $n)], null, '198.51.100.77')['status'];
}
verificar('20 pedidos por hora da mesma rede; o 21º espera (429)', array_slice($statusRede, 0, 20) === array_fill(0, 20, 200)
    && $statusRede[20] === 429 && $naFamilia('familia/solicitarCodigo.php', ['cpf' => gerarCpf(1100)], null, '198.51.100.78')['status'] === 200, $statusRede);
$liberarPedidos();
$paralelosRede = paralelo(array_map(fn($n) => ['familia/solicitarCodigo.php', ['cpf' => gerarCpf(1200 + $n)], null], range(1, 30)));
$statusParalelos = array_count_values(array_column($paralelosRede, 'status'));
verificar('30 pedidos ao mesmo tempo da mesma rede, cada um com outro CPF: só 20 passam (a rede também trava)',
    ($statusParalelos[200] ?? 0) === 20 && ($statusParalelos[429] ?? 0) === 10
    && (int) valor("SELECT count(*) FROM tb_pedido_codigo_familia") === 20, $statusParalelos);
// ------------------------------------------------------------ assistente com IA (migração 022)
secao('Assistente com IA: privacidade, plano Pro e limite do dia');
// As duas APIs têm IA_ATIVA=1, o Workers AI falso, IA_LIMITE_DIARIO=6 e IA_LIMITE_DIARIO_TOTAL=8.
$logIa = getenv('IA_LOG') ?: sys_get_temp_dir() . '/ia.log';
$pedidosIa = fn() => is_file($logIa) ? array_values(array_filter(array_map(fn($l) => json_decode($l, true), file($logIa, FILE_IGNORE_NEW_LINES)))) : [];
$usoIa = fn(int $idEscola) => (int) valor("SELECT COALESCE(SUM(perguntas), 0) FROM tb_uso_assistente_ia WHERE id_escola = ?", [$idEscola]);
$contextoDoPedido = function (array $pedido): array {
    $mensagens = (array) ($pedido['corpo']['messages'] ?? []);
    $texto = (string) ($mensagens === [] ? '' : (end($mensagens)['content'] ?? ''));
    return preg_match('/DADOS DA ESCOLA \(JSON\):\n(.*)\n\nPERGUNTA DA COORDENAÇÃO:\n(.*)$/su', $texto, $m)
        ? ['contexto' => json_decode($m[1], true), 'pergunta' => $m[2]] : ['contexto' => null, 'pergunta' => null];
};
$alunoIa = sql("SELECT a.id_aluno, a.nome_aluno, a.id_sala FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
    WHERE s.id_escola = 1 AND a.situacao_aluno = 'ativo' AND s.situacao_sala = 'ativa' ORDER BY a.id_aluno LIMIT 1")[0] ?? [];
sql("INSERT INTO tb_atraso (id_aluno, id_coordenacao, dta_atraso) VALUES (?, ?, ?)", [$alunoIa['id_aluno'] ?? 0, $idCoord1, localParaUtcTeste("$d1 07:40")]);
$nomesEscola1 = array_column(sql("SELECT a.nome_aluno FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE s.id_escola = 1 AND a.situacao_aluno = 'ativo'"), 'nome_aluno');

$r = post('ia/situacao.php', [], $tPlano1);
verificar('situação (cobrança desligada, IA ligada): disponível, 6 perguntas hoje e sugestões', $r['status'] === 200
    && ($r['json']['dados']['disponivel'] ?? null) === true && $r['json']['dados']['motivo'] === null && $r['json']['dados']['mensagem'] === null
    && ($r['json']['dados']['perguntas_restantes_hoje'] ?? 0) === 6 && ($r['json']['dados']['limite_diario'] ?? 0) === 6
    && count($r['json']['dados']['sugestoes'] ?? []) >= 3, $r['texto']);
$pedidosAntes = count($pedidosIa());
$recusas = [
    'pergunta vazia' => [['pergunta' => '  '], 422, 'pergunta'],
    'pergunta longa' => [['pergunta' => str_repeat('a', 501)], 422, 'pergunta'],
    'período invertido' => [['pergunta' => 'Como estão os atrasos?', 'periodo' => ['inicio' => $hoje, 'fim' => $d5]], 422, 'periodo'],
    'turma inválida' => [['pergunta' => 'Como estão os atrasos?', 'id_turma' => 'x'], 422, 'id_turma'],
];
foreach ($recusas as $caso => [$corpo, $status, $campo]) {
    $r = post('ia/perguntar.php', $corpo, $tPlano1);
    verificar("perguntar: $caso -> $status no campo $campo", $r['status'] === $status && ($r['json']['dados']['campo'] ?? '') === $campo, $r['texto']);
}
$r = post('ia/perguntar.php', ['pergunta' => 'Como está a turma?', 'id_turma' => $sala2], $tPlano1);
verificar('perguntar: turma de outra escola -> 404', $r['status'] === 404, $r['texto']);
verificar('perguntas recusadas não gastam o limite nem chamam a IA', $usoIa(1) === 0 && count($pedidosIa()) === $pedidosAntes);

$nomeIa = (string) ($alunoIa['nome_aluno'] ?? '');
$r = post('ia/perguntar.php', ['pergunta' => "Como está $nomeIa? CPF 123.456.789-09, mãe no (11) 98888-7777 e mae@familia.test"], $tPlano1);
$pedidoIa = $pedidosIa()[$pedidosAntes] ?? [];
$enviado = $contextoDoPedido($pedidoIa);
$corpoIa = json_encode($pedidoIa['corpo'] ?? null, JSON_UNESCAPED_UNICODE);
verificar('perguntar: 200 com a resposta, o período padrão (30 dias) e o aviso; restam 5', $r['status'] === 200
    && str_contains((string) ($r['json']['dados']['resposta'] ?? ''), 'precisa de atenção')
    && ($r['json']['dados']['periodo'] ?? null) === ['inicio' => (new DateTimeImmutable($hoje))->modify('-29 days')->format('Y-m-d'), 'fim' => $hoje]
    && ($r['json']['dados']['perguntas_restantes_hoje'] ?? 0) === 5 && str_contains((string) ($r['json']['dados']['aviso'] ?? ''), 'IA')
    && $usoIa(1) === 1, $r['texto']);
verificar('perguntar: a resposta volta com o nome do aluno (o modelo só viu "Aluno N")',
    !preg_match('/Aluno \d+/', (string) ($r['json']['dados']['resposta'] ?? ''))
    && array_filter($nomesEscola1, fn($nome) => str_contains((string) ($r['json']['dados']['resposta'] ?? ''), $nome)) !== [], $r['texto']);
verificar('Workers AI: token, conta e modelo padrão; system + user com o contexto em JSON',
    ($pedidoIa['auth'] ?? '') === getenv('CLOUDFLARE_AI_TOKEN') && ($pedidoIa['conta'] ?? '') === getenv('CLOUDFLARE_ACCOUNT_ID')
    && ($pedidoIa['modelo'] ?? '') === '@cf/meta/llama-3.3-70b-instruct-fp8-fast'
    && ($pedidoIa['corpo']['messages'][0]['role'] ?? '') === 'system' && is_array($enviado['contexto']), $pedidoIa);
$todosOsNomes = array_filter(array_column(sql("SELECT nome_aluno FROM tb_aluno"), 'nome_aluno'), fn($n) => mb_strlen($n) >= 4);
$dadosDeResponsaveis = array_filter(array_merge(...array_map('array_values',
    sql("SELECT nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel FROM tb_responsavel"))), fn($v) => is_string($v) && mb_strlen($v) >= 4);
$vazou = array_values(array_filter(array_merge($todosOsNomes, $dadosDeResponsaveis), fn($v) => str_contains($corpoIa, $v)));
verificar('privacidade: nenhum nome de aluno, nem dado de responsável, de nenhuma escola no que foi à IA', $vazou === [], $vazou);
verificar('privacidade: a pergunta foi com o pseudônimo e sem CPF, telefone e e-mail',
    preg_match('/^Como está Aluno \d+\?/u', (string) $enviado['pergunta']) === 1 && !str_contains($corpoIa, '123.456.789')
    && !str_contains($corpoIa, '98888') && !str_contains($corpoIa, 'familia.test'), $enviado['pergunta']);
$ativosEscola1 = (int) valor("SELECT count(*) FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala WHERE s.id_escola = 1 AND a.situacao_aluno = 'ativo'");
$turmasEscola2 = array_diff(array_column(sql("SELECT nome_sala FROM tb_sala WHERE id_escola = ?", [$escola2]), 'nome_sala'),
    array_column(sql("SELECT nome_sala FROM tb_sala WHERE id_escola = 1"), 'nome_sala'));
verificar('contexto: só a escola de quem pergunta (alunos ativos dela, nenhuma turma da vizinha)',
    ($enviado['contexto']['escola']['alunos_ativos'] ?? -1) === $ativosEscola1 && ($enviado['contexto']['escola']['entradas_atrasadas'] ?? 0) >= 1
    && array_intersect(array_column($enviado['contexto']['turmas'] ?? [], 'turma'), $turmasEscola2) === []
    && array_intersect(array_column($enviado['contexto']['alunos'] ?? [], 'turma'), $turmasEscola2) === [], $enviado['contexto']);
verificar('banco: o uso guarda só contagens e horários (nada da pergunta nem da resposta)',
    array_column(sql("SELECT column_name FROM information_schema.columns WHERE table_name = 'tb_uso_assistente_ia' ORDER BY column_name"), 'column_name')
        === ['caracteres_perguntas', 'dia', 'id_escola', 'perguntas', 'ultima_pergunta_em']);

$nomeSalaIa = (string) valor("SELECT nome_sala FROM tb_sala WHERE id_sala = ?", [$alunoIa['id_sala'] ?? 0]);
$r = post('ia/perguntar.php', ['pergunta' => 'Como está esta turma?', 'id_turma' => (int) ($alunoIa['id_sala'] ?? 0),
    'periodo' => ['inicio' => $d5, 'fim' => $hoje]], $tPlano1);
$enviado = $contextoDoPedido(array_slice($pedidosIa(), -1)[0] ?? []);
verificar('perguntar por turma e período: só a turma no contexto', $r['status'] === 200 && ($r['json']['dados']['turma'] ?? '') === $nomeSalaIa
    && ($r['json']['dados']['periodo'] ?? null) === ['inicio' => $d5, 'fim' => $hoje] && ($enviado['contexto']['turma_filtrada'] ?? '') === $nomeSalaIa
    && array_unique(array_column($enviado['contexto']['turmas'] ?? [], 'turma')) === [$nomeSalaIa]
    && array_diff(array_column($enviado['contexto']['alunos'] ?? [], 'turma'), [$nomeSalaIa]) === [], [$r['texto'], $enviado['contexto']]);

$usoAntes = $usoIa(1);
$r = post('ia/perguntar.php', ['pergunta' => 'Teste #falha-do-provedor#'], $tPlano1);
verificar('IA fora do ar: 503 ia_indisponivel (provedor) e a pergunta volta para o limite', $r['status'] === 503
    && ($r['json']['dados']['codigo'] ?? '') === 'ia_indisponivel' && ($r['json']['dados']['motivo'] ?? '') === 'provedor' && $usoIa(1) === $usoAntes, $r['texto']);
$r = post('ia/perguntar.php', ['pergunta' => 'Teste #limite-do-provedor#'], $tPlano1);
verificar('cota gratuita da Cloudflare esgotada: 503 ia_indisponivel (limite_do_provedor), sem gastar o limite', $r['status'] === 503
    && ($r['json']['dados']['motivo'] ?? '') === 'limite_do_provedor' && str_contains((string) ($r['json']['mensagem'] ?? ''), 'amanhã') && $usoIa(1) === $usoAntes, $r['texto']);

// Conversa guardada (migração 027): por conta e escola, cifrada, 30 dias.
$escolaIa = (int) valor("SELECT id_escola FROM tb_coordenacao WHERE id_coordenacao = ?", [$idCoord1]);
$conversaDoBanco = fn(int $idConta) => sql("SELECT * FROM tb_conversa_assistente_ia WHERE id_coordenacao = ? ORDER BY id_conversa", [$idConta]);
$r = post('ia/situacao.php', [], $tPlano1);
verificar('situação: a conversa é guardada por 30 dias', ($r['json']['dados']['conversa_guardada'] ?? null) === true
    && ($r['json']['dados']['dias_da_conversa'] ?? 0) === 30, $r['texto']);
$r = post('ia/conversa.php', [], $tPlano1);
$itensIa = $r['json']['dados']['itens'] ?? [];
verificar('conversa: as 2 perguntas respondidas, da mais antiga para a mais nova (as que falharam ficam de fora)', $r['status'] === 200
    && ($r['json']['dados']['guardada'] ?? null) === true && count($itensIa) === 2 && count($conversaDoBanco($idCoord1)) === 2
    && str_contains((string) ($itensIa[0]['pergunta'] ?? ''), $nomeIa) && str_contains((string) ($itensIa[0]['resposta'] ?? ''), 'precisa de atenção')
    && ($itensIa[1]['pergunta'] ?? '') === 'Como está esta turma?' && ($itensIa[1]['turma'] ?? '') === $nomeSalaIa
    && ($itensIa[1]['periodo'] ?? null) === ['inicio' => $d5, 'fim' => $hoje], $r['texto']);
$linhasIa = $conversaDoBanco($idCoord1);
verificar('banco: pergunta e resposta cifradas (gcm1:), nenhum nome de aluno em claro, vencem em 30 dias',
    str_starts_with((string) $linhasIa[0]['pergunta_cifrada'], 'gcm1:') && str_starts_with((string) $linhasIa[0]['resposta_cifrada'], 'gcm1:')
    && array_filter($nomesEscola1, fn($nome) => str_contains(json_encode($linhasIa, JSON_UNESCAPED_UNICODE), $nome)) === []
    && (int) $linhasIa[0]['id_escola'] === $escolaIa
    && (int) valor("SELECT EXTRACT(DAY FROM expira_em - criado_em) FROM tb_conversa_assistente_ia WHERE id_conversa = ?", [$linhasIa[0]['id_conversa']]) === 30);
verificar('a conversa guardada não volta para a IA (cada pedido leva só system + a pergunta)',
    count((array) ((array_slice($pedidosIa(), -1)[0] ?? [])['corpo']['messages'] ?? [])) === 2);
$idGestaoIa = (int) valor("INSERT INTO tb_coordenacao (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel, situacao, email_verificado_em)
    VALUES ('Gestão IA', 'gestao-ia@escola.test', ?, ?, 'gestor', 'ativo', NOW()) RETURNING id_coordenacao", [password_hash('Senha@123', PASSWORD_BCRYPT), $escolaIa]);
$tGestaoIa = $tokenNovo($idGestaoIa);
$r = post('ia/conversa.php', [], $tGestaoIa);
$r2 = post('ia/limparConversa.php', [], $tGestaoIa);
verificar('outra conta da mesma escola (mesmo a gestão) não vê nem apaga a conversa de ninguém',
    $r['status'] === 200 && ($r['json']['dados']['itens'] ?? null) === [] && ($r2['json']['dados']['apagadas'] ?? -1) === 0
    && count($conversaDoBanco($idCoord1)) === 2, [$r['texto'], $r2['texto']]);
sql("UPDATE tb_conversa_assistente_ia SET expira_em = NOW() - INTERVAL '1 second' WHERE id_conversa = ?", [$linhasIa[0]['id_conversa']]);
$r = post('ia/conversa.php', [], $tPlano1);
verificar('passados 30 dias, a pergunta sai da conversa e é apagada do banco', count($r['json']['dados']['itens'] ?? []) === 1
    && count($conversaDoBanco($idCoord1)) === 1, $r['texto']);
$r = post('ia/limparConversa.php', [], $tPlano1);
verificar('limpar a conversa: DELETE de verdade, a tela volta vazia e o limite do dia não muda', $r['status'] === 200
    && ($r['json']['dados']['apagadas'] ?? 0) === 1 && $conversaDoBanco($idCoord1) === []
    && (post('ia/conversa.php', [], $tPlano1)['json']['dados']['itens'] ?? null) === [] && $usoIa(1) === $usoAntes, $r['texto']);

// Plano: com a cobrança ligada, só o Pro.
$escola4 = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES ('Escola Básica') RETURNING id_escola");
sql("INSERT INTO tb_assinatura (id_escola, plano, situacao, pago_ate) VALUES (?, 'basico', 'ativa', ?)", [$escola4, $diaLocal(30)]);
$contaBasica = fn(string $email, string $papel) => (int) valor("INSERT INTO tb_coordenacao
    (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel, situacao, email_verificado_em)
    VALUES (?, ?, ?, ?, ?, 'ativo', NOW()) RETURNING id_coordenacao", ["Conta $email", $email, password_hash('Senha@123', PASSWORD_BCRYPT), $escola4, $papel]);
$tBasica = $tokenNovo($contaBasica('gestao@basica.test', 'gestor'));
$tBasicaComum = $tokenNovo($contaBasica('coord@basica.test', 'coordenador'));
$r = $noCobranca('ia/situacao.php', [], $tBasica);
verificar('Básico (cobrança ligada): situação indisponível por recurso_do_plano_pro, com o caminho do Pro para a gestão', $r['status'] === 200
    && ($r['json']['dados']['disponivel'] ?? null) === false && ($r['json']['dados']['motivo'] ?? '') === 'recurso_do_plano_pro'
    && str_contains((string) ($r['json']['dados']['mensagem'] ?? ''), 'Escola › Plano'), $r['texto']);
$pedidosAntes = count($pedidosIa());
$r = $noCobranca('ia/perguntar.php', ['pergunta' => 'Quais turmas atrasam mais?'], $tBasicaComum);
verificar('Básico: perguntar é 403 recurso_do_plano_pro (assistente_ia), "fale com a gestão", e nada vai à IA', $r['status'] === 403
    && ($r['json']['dados']['codigo'] ?? '') === 'recurso_do_plano_pro' && ($r['json']['dados']['recurso'] ?? '') === 'assistente_ia'
    && str_contains((string) ($r['json']['mensagem'] ?? ''), 'Fale com a gestão') && count($pedidosIa()) === $pedidosAntes && $usoIa($escola4) === 0, $r['texto']);
verificar('Básico: o perfil diz assistente_ia false; o Pro, true',
    ($noCobranca('conta/perfil.php', [], $tBasica)['json']['dados']['plano']['assistente_ia'] ?? null) === false
    && ($noCobranca('conta/perfil.php', [], $tPlano1)['json']['dados']['plano']['assistente_ia'] ?? null) === true);
$r = post('ia/perguntar.php', ['pergunta' => 'Quais turmas atrasam mais?'], $tBasica);
$enviado = $contextoDoPedido(array_slice($pedidosIa(), -1)[0] ?? []);
verificar('cobrança desligada: a escola do Básico pergunta; o contexto é só dela (sem alunos, turmas nem avisos)', $r['status'] === 200
    && ($enviado['contexto']['escola']['alunos_ativos'] ?? -1) === 0 && ($enviado['contexto']['alunos'] ?? null) === []
    && ($enviado['contexto']['turmas'] ?? null) === [] && ($enviado['contexto']['alertas_atuais']['lista'] ?? null) === []
    && ($enviado['contexto']['avisos_as_familias'] ?? null) === ['pendentes' => 0, 'com_erro' => 0], [$r['texto'], $enviado['contexto']]);
$r = $noCobranca('ia/perguntar.php', ['pergunta' => 'Resuma a situação da escola.'], $tPlano1);
verificar('Pro (cobrança ligada): pergunta normalmente', $r['status'] === 200 && ($r['json']['dados']['perguntas_restantes_hoje'] ?? -1) === 6 - $usoIa(1), $r['texto']);

// Limite do dia (6): por escola, nas duas APIs.
for ($i = 0; $i < 10 && $usoIa(1) < 6; $i++) {
    post('ia/perguntar.php', ['pergunta' => "Pergunta $i para chegar ao limite."], $tPlano1);
}
$pedidosAntes = count($pedidosIa());
$r = $noCobranca('ia/perguntar.php', ['pergunta' => 'Mais uma?'], $tPlanoComum1);
verificar('limite do dia: a 7ª pergunta da escola é 429 limite_diario_ia (limite 6) e nada vai à IA', $usoIa(1) === 6 && $r['status'] === 429
    && ($r['json']['dados']['codigo'] ?? '') === 'limite_diario_ia' && ($r['json']['dados']['limite'] ?? 0) === 6
    && ($r['json']['dados']['perguntas_restantes_hoje'] ?? -1) === 0 && count($pedidosIa()) === $pedidosAntes, $r['texto']);
$r = post('ia/situacao.php', [], $tPlano1);
verificar('limite do dia: situação indisponível (limite_diario), 0 restantes; outra escola continua', ($r['json']['dados']['motivo'] ?? '') === 'limite_diario'
    && ($r['json']['dados']['perguntas_restantes_hoje'] ?? -1) === 0 && ($noCobranca('ia/situacao.php', [], $tAnual)['json']['dados']['disponivel'] ?? null) === true, $r['texto']);

// Limite total (8), somando as escolas: 6 da escola 1 + 1 da Básica + esta.
$totalIa = fn() => (int) valor("SELECT COALESCE(SUM(perguntas), 0) FROM tb_uso_assistente_ia");
$r = post('ia/perguntar.php', ['pergunta' => 'Quais turmas atrasam mais?'], $tAnual);
verificar('limite total: a 8ª pergunta do dia (outra escola) passa', $r['status'] === 200 && $totalIa() === 8, [$r['texto'], $totalIa()]);
$pedidosAntes = count($pedidosIa());
$r = post('ia/perguntar.php', ['pergunta' => 'Quais turmas atrasam mais?'], $tBasica);
verificar('limite total: a 9ª é 503 ia_indisponivel (limite_do_provedor) mesmo com a escola abaixo do limite dela, e nada vai à IA',
    $r['status'] === 503 && ($r['json']['dados']['codigo'] ?? '') === 'ia_indisponivel' && ($r['json']['dados']['motivo'] ?? '') === 'limite_do_provedor'
    && $usoIa($escola4) === 1 && $totalIa() === 8 && count($pedidosIa()) === $pedidosAntes, $r['texto']);

// ------------------------------------------------------------ registros sem internet (migração 024)
secao('Registros feitos sem internet no desktop (id_local)');
// Escolas novas, para os registros daqui não mudarem as contas das seções
// anteriores. Turma da manhã: 07:00 às 12:20, 10 minutos de tolerância.
$escolaSemInternet = function (string $nome, string $email) use ($tokenNovo, $novoAluno): array {
    $idEscola = (int) valor("INSERT INTO tb_escola (nome_escola) VALUES (?) RETURNING id_escola", [$nome]);
    $idConta = (int) valor("INSERT INTO tb_coordenacao (nome_coordenacao, email_coordenacao, senha_coordenacao, id_escola, papel, situacao, email_verificado_em)
        VALUES (?, ?, ?, ?, 'gestor', 'ativo', NOW()) RETURNING id_coordenacao", ["Gestão $nome", $email, password_hash('Senha@123', PASSWORD_BCRYPT), $idEscola]);
    $idSala = (int) valor("INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola) VALUES ('9A', 'Matutino', ?) RETURNING id_sala", [$idEscola]);
    return [$idEscola, $idConta, $tokenNovo($idConta), $idSala];
};
[$escolaOff, $idContaOff, $tOff, $salaOff] = $escolaSemInternet('Escola Sem Internet', 'gestao@offline.test');
[$escolaOff2, , $tOff2, $salaOff2] = $escolaSemInternet('Escola Vizinha Sem Internet', 'gestao@offline2.test');
$alunoOff = fn(string $token, int $sala, string $nome) => (int) ($novoAluno($token, $sala, $nome)['json']['dados']['id_aluno'] ?? 0);
$olga = $alunoOff($tOff, $salaOff, 'Olga Offline');
$paulo = $alunoOff($tOff, $salaOff, 'Paulo Offline');
$rita = $alunoOff($tOff, $salaOff, 'Rita Offline');
$sergio = $alunoOff($tOff, $salaOff, 'Sergio Offline');
$ulisses = $alunoOff($tOff, $salaOff, 'Ulisses Offline');
$vera = $alunoOff($tOff, $salaOff, 'Vera Offline');
$tania = $alunoOff($tOff2, $salaOff2, 'Tania Vizinha');
post('escola/salvarConfiguracao.php', ['aviso_cada_registro' => true], $tOff);
$addResp($tOff, $olga, gerarCpf(201), '(11) 95555-0201', 'Feminino');
$addResp($tOff, $paulo, gerarCpf(202), '(11) 95555-0202', 'Feminino');
$addResp($tOff, $rita, gerarCpf(203), '(11) 95555-0203', 'Feminino');
$addResp($tOff, $ulisses, gerarCpf(204), '(11) 95555-0204', 'Masculino');
verificar('preparo: duas escolas, alunos e responsáveis', min($olga, $paulo, $rita, $sergio, $tania, $ulisses, $vera) > 0
    && (int) valor("SELECT count(*) FROM tb_aluno_responsavel WHERE id_aluno IN (?, ?, ?, ?)", [$olga, $paulo, $rita, $ulisses]) === 4);

$uuid = fn() => vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex(random_bytes(16)), 4));
$desk = ['X-BioFrequencia-Cliente: desktop'];
// guardado_em: o registro ficou na fila do desktop (sem conexão) e é enviado
// agora; sem ele, é o envio direto, com internet.
$fila = ['guardado_em' => (new DateTimeImmutable('now', new DateTimeZone('UTC')))->modify('-2 hours')->format('Y-m-d H:i:s')];
$textoAtraso = 'Aviso enviado com atraso: o registro ficou guardado no computador da escola até a conexão voltar.';
$limiteOff = (new DateTimeImmutable('today', $fuso))->modify('-6 days')->format('Y-m-d');
$diasOff = array_values(array_filter($diasLetivos, fn($d) => $d >= $limiteOff));
verificar('há dois dias de aula nos últimos 6 dias para os testes', count($diasOff) >= 2, $diasLetivos);
[$dOff1, $dOff2] = $diasOff + [null, null];
$avisosRegistro = fn(int $aluno, string $tipo) => (int) valor("SELECT count(*) FROM tb_notificacao WHERE id_aluno = ? AND tipo_aviso = ?", [$aluno, "registro_$tipo"]);
$mapeamentos = fn(string $idLocal) => sql("SELECT id_escola, tipo, id_registro, id_coordenacao, momento_original FROM tb_registro_offline WHERE id_local = ?::uuid ORDER BY id_escola", [$idLocal]);
$atrasoOff = fn(string $token, int $aluno, string $quando, ?string $idLocal, array $extra = [], array $cabecalhos = []) => post('user/marcarAtraso.php',
    ['id_aluno' => $aluno, 'dta_atraso' => $quando] + ($idLocal === null ? [] : ['id_local' => $idLocal]) + $extra, $token, $cabecalhos);

// Entrada atrasada: primeiro envio, reenvio e envios simultâneos.
$idLocalOlga = $uuid();
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, ['motivo_atraso' => 'Chuva'] + $fila, $desk);
$idAtrasoOlga = (int) ($r['json']['dados']['id_atraso'] ?? 0);
verificar('primeiro envio com id_local: 200 com o registro, ja_registrado e ja_existia falsos', $r['status'] === 200 && $idAtrasoOlga > 0
    && ($r['json']['dados']['ja_registrado'] ?? null) === false && ($r['json']['dados']['ja_existia'] ?? null) === false
    && ($r['json']['dados']['id_local'] ?? '') === $idLocalOlga && ($r['json']['dados']['avisos']['registro']['enviados'] ?? 0) === 1, $r['texto']);
verificar('o horário gravado é o original, não o do envio', valor("SELECT dta_atraso FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoOlga]) === localParaUtcTeste("$dOff1 07:40"));
$mapa = $mapeamentos($idLocalOlga);
verificar('mapeamento: escola, tipo, registro, conta e momento original', count($mapa) === 1 && (int) $mapa[0]['id_escola'] === $escolaOff
    && $mapa[0]['tipo'] === 'atraso' && (int) $mapa[0]['id_registro'] === $idAtrasoOlga && (int) $mapa[0]['id_coordenacao'] === $idContaOff
    && $mapa[0]['momento_original'] === localParaUtcTeste("$dOff1 07:40"), $mapa);
$enviosOlga = enviosWhatsapp('5511955550201');
verificar('aviso à família: o horário original e o texto do atraso (guardado sem conexão)', count($enviosOlga) === 1
    && str_contains((string) $enviosOlga[0]['texto'], dataBr($dOff1) . ' às 07:40')
    && str_contains((string) $enviosOlga[0]['texto'], $textoAtraso), $enviosOlga);
verificar('mapeamento: avisos dados por feitos', valor("SELECT pos_processado_em IS NOT NULL FROM tb_registro_offline WHERE id_local = ?::uuid", [$idLocalOlga]) === true);
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, ['motivo_atraso' => 'Chuva'] + $fila, $desk);
verificar('reenvio com o mesmo id_local: 200, o mesmo registro, ja_registrado e sem avisos', $r['status'] === 200
    && ($r['json']['dados']['id_atraso'] ?? 0) === $idAtrasoOlga && ($r['json']['dados']['dta_atraso'] ?? '') === localParaUtcTeste("$dOff1 07:40")
    && ($r['json']['dados']['ja_registrado'] ?? null) === true && array_key_exists('avisos', $r['json']['dados'] ?? []) && $r['json']['dados']['avisos'] === null, $r['texto']);
verificar('reenvio: uma entrada só, um mapeamento e nenhum aviso a mais', (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$olga]) === 1
    && count($mapeamentos($idLocalOlga)) === 1 && count(enviosWhatsapp('5511955550201')) === 1 && $avisosRegistro($olga, 'atraso') === 1);

$idLocalPaulo = $uuid();
$corrida = paralelo(array_fill(0, 4, ['user/marcarAtraso.php', ['id_aluno' => $paulo, 'dta_atraso' => "$dOff1 07:50", 'id_local' => $idLocalPaulo], $tOff]));
// Quem chega enquanto o primeiro ainda avisa a família recebe 503
// registro_em_processamento (o desktop reenvia depois); os outros, o mesmo registro.
$aceitosCorrida = array_filter($corrida, fn($resposta) => $resposta['status'] === 200);
$emProcessamento = array_filter($corrida, fn($resposta) => $resposta['status'] === 503
    && ($resposta['json']['dados']['codigo'] ?? '') === 'registro_em_processamento');
$idsCorrida = array_unique(array_map(fn($resposta) => $resposta['json']['dados']['id_atraso'] ?? 0, $aceitosCorrida));
$novosCorrida = count(array_filter($corrida, fn($resposta) => ($resposta['json']['dados']['ja_registrado'] ?? null) === false));
verificar('4 envios simultâneos do mesmo id_local: um só gravou; os outros recebem o mesmo registro ou 503 em processamento',
    count($aceitosCorrida) + count($emProcessamento) === 4 && count($idsCorrida) === 1 && reset($idsCorrida) > 0 && $novosCorrida === 1,
    array_column($corrida, 'texto'));
verificar('envios simultâneos: uma linha, um mapeamento e um aviso', (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$paulo]) === 1
    && count($mapeamentos($idLocalPaulo)) === 1 && count(enviosWhatsapp('5511955550202')) === 1 && $avisosRegistro($paulo, 'atraso') === 1);

// Outro id_local: no mesmo dia é a entrada que já existe (200, não 409); noutro dia, um registro novo.
$idLocalOlga2 = $uuid();
$r = $atrasoOff($tOff, $olga, "$dOff1 08:10", $idLocalOlga2, [], $desk);
verificar('outro id_local no mesmo dia: 200 com ja_existia e a entrada que já existia, sem avisos', $r['status'] === 200
    && ($r['json']['dados']['ja_existia'] ?? null) === true && ($r['json']['dados']['ja_registrado'] ?? null) === false
    && ($r['json']['dados']['id_atraso'] ?? 0) === $idAtrasoOlga && array_key_exists('avisos', $r['json']['dados'] ?? []) && $r['json']['dados']['avisos'] === null
    && count(enviosWhatsapp('5511955550201')) === 1, $r['texto']);
verificar('ja_existia: o id_local fica ligado à entrada que já existia', (int) ($mapeamentos($idLocalOlga2)[0]['id_registro'] ?? 0) === $idAtrasoOlga);
$r = $atrasoOff($tOff, $olga, "$dOff2 07:40", $uuid(), [], $desk);
verificar('outro id_local noutro dia: um registro novo', $r['status'] === 200 && ($r['json']['dados']['id_atraso'] ?? 0) > $idAtrasoOlga
    && ($r['json']['dados']['ja_registrado'] ?? null) === false && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$olga]) === 2, $r['texto']);

// O mesmo id_local em outra escola é outro registro.
$r = $atrasoOff($tOff2, $tania, "$dOff1 07:40", $idLocalOlga, [], $desk);
verificar('o mesmo id_local em outra escola: registro próprio, independente', $r['status'] === 200
    && ($r['json']['dados']['ja_registrado'] ?? null) === false && ($r['json']['dados']['id_atraso'] ?? 0) !== $idAtrasoOlga
    && count($mapeamentos($idLocalOlga)) === 2, [$r['texto'], $mapeamentos($idLocalOlga)]);
$r = $atrasoOff($tOff2, $olga, "$dOff2 08:00", $uuid(), [], $desk);
verificar('id_local não abre o aluno de outra escola: 404', $r['status'] === 404, $r['texto']);

// O aluno saiu da escola depois do registro: o reenvio ainda recebe o próprio registro.
sql("UPDATE tb_aluno SET situacao_aluno = 'transferido' WHERE id_aluno = ?", [$olga]);
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, [], $desk);
verificar('reenvio depois que o aluno saiu: 200 com o registro original (não 409)', $r['status'] === 200
    && ($r['json']['dados']['id_atraso'] ?? 0) === $idAtrasoOlga && ($r['json']['dados']['ja_registrado'] ?? null) === true, $r['texto']);
$r = $atrasoOff($tOff, $olga, "$dOff2 09:00", $uuid(), [], $desk);
verificar('registro novo de aluno que saiu: continua 409', $r['status'] === 409, $r['texto']);
sql("UPDATE tb_aluno SET situacao_aluno = 'ativo' WHERE id_aluno = ?", [$olga]);
$r = post('user/marcarSaida.php', ['id_aluno' => $olga, 'dta_saida' => "$dOff1 10:00", 'id_local' => $idLocalOlga], $tOff, $desk);
verificar('id_local de uma entrada usado numa saída: 409 id_local_em_uso, nada gravado', $r['status'] === 409
    && ($r['json']['dados']['codigo'] ?? '') === 'id_local_em_uso' && (int) valor("SELECT count(*) FROM tb_saida_antecipada WHERE id_aluno = ?", [$olga]) === 0, $r['texto']);
$r = $atrasoOff($tOff, $paulo, "$dOff1 07:40", $idLocalOlga, [], $desk);
verificar('id_local de outro aluno: 409 id_local_em_uso', $r['status'] === 409 && ($r['json']['dados']['codigo'] ?? '') === 'id_local_em_uso', $r['texto']);

// Validação do id_local e do momento.
$diaVencido = (new DateTimeImmutable('today', $fuso))->modify('-8 days')->format('Y-m-d');
$r = $atrasoOff($tOff, $sergio, "$diaVencido 08:00", $uuid(), $fila, $desk);
verificar('registro guardado de 8 dias atrás: 422 fora_da_janela_offline, pedindo a planilha', $r['status'] === 422
    && ($r['json']['dados']['codigo'] ?? '') === 'fora_da_janela_offline' && str_contains($r['json']['mensagem'] ?? '', 'planilha'), $r['texto']);
$r = post('user/marcarAtraso.php', ['id_aluno' => $sergio, 'id_local' => $uuid()] + $fila, $tOff, $desk);
verificar('registro guardado sem a data e a hora: 422 momento_obrigatorio', $r['status'] === 422 && ($r['json']['dados']['codigo'] ?? '') === 'momento_obrigatorio', $r['texto']);
$r = $atrasoOff($tOff, $sergio, "$dOff1 07:40", $uuid(), $fila);
verificar('guardado_em fora do desktop: 422 no campo guardado_em', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'guardado_em', $r['texto']);
$r = $atrasoOff($tOff, $sergio, "$dOff1 07:40", null, $fila, $desk);
verificar('guardado_em sem id_local: 422 no campo guardado_em', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'guardado_em', $r['texto']);
$r = $atrasoOff($tOff, $sergio, "$dOff1 07:40", $uuid(), ['guardado_em' => 'ontem'], $desk);
verificar('guardado_em inválido: 422 no campo guardado_em', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'guardado_em', $r['texto']);
$r = $atrasoOff($tOff, $sergio, '2099-01-05 08:00', $uuid(), [], $desk);
verificar('id_local com data no futuro: 422', $r['status'] === 422, $r['texto']);
$r = $atrasoOff($tOff, $sergio, "$dOff1 07:40", 'nao-e-uuid', [], $desk);
verificar('id_local inválido: 422 no campo id_local', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'id_local', $r['texto']);
verificar('recusados: nada gravado', (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$sergio]) === 0);

// Envio direto do desktop (com internet): id_local sem guardado_em segue as
// regras de sempre - sem a janela de 7 dias e sem o texto do atraso no aviso.
$diaAntigo = $diasLetivos[5];
$r = $atrasoOff($tOff, $sergio, "$diaAntigo 08:00", $uuid(), [], $desk);
verificar("envio direto com id_local de um dia antigo ($diaAntigo): 200, sem a janela offline", $r['status'] === 200
    && ($r['json']['dados']['ja_registrado'] ?? null) === false, $r['texto']);
$r = $atrasoOff($tOff, $ulisses, "$dOff2 07:40", $uuid(), [], $desk);
$enviosUlisses = enviosWhatsapp('5511955550204');
verificar('envio direto com horário lançado depois: o aviso não diz que a escola estava sem conexão', $r['status'] === 200 && count($enviosUlisses) === 1
    && str_contains((string) $enviosUlisses[0]['texto'], '07:40') && !str_contains((string) $enviosUlisses[0]['texto'], 'com atraso'), [$r['texto'], $enviosUlisses]);

// Sem id_local, nada muda (site e desktop).
$r = $atrasoOff($tOff, $sergio, "$dOff1 07:50", null, [], $desk);
verificar('desktop sem id_local: 200 como antes, sem os campos novos', $r['status'] === 200 && ($r['json']['dados']['id_atraso'] ?? 0) > 0
    && !array_key_exists('ja_registrado', $r['json']['dados'] ?? []) && !array_key_exists('id_local', $r['json']['dados'] ?? []), $r['texto']);
$r = $atrasoOff($tOff, $sergio, "$dOff1 08:00", null);
verificar('site sem id_local: a segunda entrada do dia continua 409', $r['status'] === 409, $r['texto']);

// Saída antecipada.
$idLocalSaida = $uuid();
$corpoSaida = ['id_aluno' => $paulo, 'dta_saida' => "$dOff1 10:00", 'retirado_por' => 'Avó', 'id_local' => $idLocalSaida];
$r = post('user/marcarSaida.php', $corpoSaida, $tOff, $desk);
$idSaidaPaulo = (int) ($r['json']['dados']['id_saida'] ?? 0);
verificar('saída com id_local: 200 com o horário original', $r['status'] === 200 && $idSaidaPaulo > 0
    && ($r['json']['dados']['ja_registrado'] ?? null) === false
    && valor("SELECT dta_saida FROM tb_saida_antecipada WHERE id_saida = ?", [$idSaidaPaulo]) === localParaUtcTeste("$dOff1 10:00"), $r['texto']);
$r = post('user/marcarSaida.php', $corpoSaida, $tOff, $desk);
verificar('reenvio da saída: o mesmo registro, uma linha e um aviso', $r['status'] === 200 && ($r['json']['dados']['id_saida'] ?? 0) === $idSaidaPaulo
    && ($r['json']['dados']['ja_registrado'] ?? null) === true && (int) valor("SELECT count(*) FROM tb_saida_antecipada WHERE id_aluno = ?", [$paulo]) === 1
    && $avisosRegistro($paulo, 'saida') === 1 && ($mapeamentos($idLocalSaida)[0]['tipo'] ?? '') === 'saida', $r['texto']);
$r = post('user/marcarSaida.php', ['id_aluno' => $paulo, 'dta_saida' => "$dOff1 11:00", 'id_local' => $uuid()], $tOff, $desk);
verificar('outra saída com outro id_local no mesmo dia: 200 ja_existia', $r['status'] === 200
    && ($r['json']['dados']['ja_existia'] ?? null) === true && ($r['json']['dados']['id_saida'] ?? 0) === $idSaidaPaulo, $r['texto']);

// Presença com o horário original: dia letivo, entrada atrasada e reenvio.
$idLocalPresenca = $uuid();
$corpoPresenca = ['id_aluno' => $rita, 'metodo' => 'manual', 'id_local' => $idLocalPresenca, 'momento' => "$dOff1 07:45"] + $fila;
$r = post('presenca/registrar.php', $corpoPresenca, $tOff, $desk);
$idPresencaRita = (int) ($r['json']['dados']['presenca']['id_presenca'] ?? 0);
$idAtrasoRita = (int) ($r['json']['dados']['entrada']['id_atraso'] ?? 0);
verificar('presença de outro dia com id_local: 201 com o horário original e a entrada atrasada', $r['status'] === 201 && $idPresencaRita > 0
    && ($r['json']['dados']['presenca']['registrada_em'] ?? '') === localParaUtcTeste("$dOff1 07:45")
    && ($r['json']['dados']['entrada']['situacao'] ?? '') === 'atrasada' && $idAtrasoRita > 0 && ($r['json']['dados']['ja_registrado'] ?? null) === false, $r['texto']);
verificar('presença: dia letivo do momento e a entrada atrasada no horário original', valor("SELECT dia_letivo FROM tb_presenca WHERE id_presenca = ?", [$idPresencaRita]) === $dOff1
    && valor("SELECT dta_atraso || '|' || origem FROM tb_atraso WHERE id_atraso = ?", [$idAtrasoRita]) === localParaUtcTeste("$dOff1 07:45") . '|presenca');
$enviosRita = enviosWhatsapp('5511955550203');
verificar('presença: um aviso da entrada atrasada, com o horário original e o texto do atraso', count($enviosRita) === 1
    && str_contains((string) $enviosRita[0]['texto'], '07:45') && str_contains((string) $enviosRita[0]['texto'], $textoAtraso), $enviosRita);
$r = post('presenca/registrar.php', $corpoPresenca, $tOff, $desk);
verificar('reenvio da presença: 200, a mesma presença, sem conferir a entrada de novo', $r['status'] === 200
    && ($r['json']['dados']['presenca']['id_presenca'] ?? 0) === $idPresencaRita && ($r['json']['dados']['ja_registrado'] ?? null) === true
    && array_key_exists('entrada', $r['json']['dados'] ?? []) && $r['json']['dados']['entrada'] === null, $r['texto']);
verificar('reenvio da presença: uma presença, uma entrada e um aviso', (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ?", [$rita]) === 1
    && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$rita]) === 1 && count(enviosWhatsapp('5511955550203')) === 1);
$r = post('presenca/registrar.php', ['id_aluno' => $rita, 'metodo' => 'manual', 'id_local' => $uuid(), 'momento' => "$dOff1 09:00"] + $fila, $tOff, $desk);
verificar('outra presença no mesmo dia com outro id_local: 200 ja_existia com a presença que existia', $r['status'] === 200
    && ($r['json']['dados']['ja_existia'] ?? null) === true && ($r['json']['dados']['presenca']['id_presenca'] ?? 0) === $idPresencaRita, $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual', 'momento' => "$dOff2 07:30"], $tOff, $desk);
verificar('presença com momento sem id_local: 422 (o site não registra presença de outro dia)', $r['status'] === 422
    && ($r['json']['dados']['campo'] ?? '') === 'momento', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual', 'id_local' => $uuid(), 'momento' => "$diaVencido 07:30"] + $fila, $tOff, $desk);
verificar('presença guardada de 8 dias atrás: 422 fora_da_janela_offline', $r['status'] === 422 && ($r['json']['dados']['codigo'] ?? '') === 'fora_da_janela_offline', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual', 'id_local' => $uuid(), 'momento' => "$dOff2 07:30"], $tOff, $desk);
verificar('presença com momento e id_local, mas sem guardado_em (envio direto): 422 no campo momento', $r['status'] === 422
    && ($r['json']['dados']['campo'] ?? '') === 'momento', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual', 'id_local' => $uuid(), 'momento' => "$dOff2 07:30"] + $fila, $tOff);
verificar('presença guardada fora do desktop (site ou app com um UUID qualquer): 422 no campo guardado_em', $r['status'] === 422
    && ($r['json']['dados']['campo'] ?? '') === 'guardado_em', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'digital', 'id_local' => $uuid(), 'momento' => "$dOff2 07:30"] + $fila, $tOff, $desk);
verificar('presença guardada com metodo digital: 422 no campo metodo', $r['status'] === 422 && ($r['json']['dados']['campo'] ?? '') === 'metodo', $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual', 'id_local' => $uuid(), 'momento' => "$sabado 08:00"] + $fila, $tOff, $desk);
verificar('presença guardada num sábado: 422 sem aula, nada gravado', $r['status'] === 422 && str_contains($r['json']['mensagem'] ?? '', 'sábado')
    && (int) valor("SELECT count(*) FROM tb_presenca WHERE id_aluno = ? AND dia_letivo = ?", [$sergio, $sabado]) === 0, $r['texto']);
$idLocalVera = $uuid();
$r = post('presenca/registrar.php', ['id_aluno' => $vera, 'metodo' => 'manual', 'id_local' => $idLocalVera], $tOff, $desk);
verificar('presença direta com id_local (com internet): hoje, no horário do servidor, com o mapeamento', $r['status'] === 201
    && ($r['json']['dados']['ja_registrado'] ?? null) === false && valor("SELECT dia_letivo FROM tb_presenca WHERE id_aluno = ?", [$vera]) === $hoje
    && abs(strtotime((string) ($r['json']['dados']['presenca']['registrada_em'] ?? '') . ' UTC') - time()) < 120
    && valor("SELECT pos_processado_em IS NOT NULL FROM tb_registro_offline WHERE id_local = ?::uuid", [$idLocalVera]) === true, $r['texto']);
$r = post('presenca/registrar.php', ['id_aluno' => $sergio, 'metodo' => 'manual'], $tOff);
verificar('presença sem id_local: como antes (hoje, sem os campos novos)', in_array($r['status'], [200, 201], true)
    && !array_key_exists('ja_registrado', $r['json']['dados'] ?? []) && valor("SELECT dia_letivo FROM tb_presenca WHERE id_aluno = ?", [$sergio]) === $hoje, $r['texto']);

// A primeira requisição morreu depois de gravar e antes dos avisos: o reenvio os refaz.
// O mesmo id_local de Olga também existe na escola vizinha: só a linha desta escola muda.
$posPendente = fn(string $idLocal, string $iniciado) => sql(
    "UPDATE tb_registro_offline SET pos_processado_em = NULL, pos_iniciado_em = NOW() - ?::interval WHERE id_escola = ? AND id_local = ?::uuid",
    [$iniciado, $escolaOff, $idLocal]);
$avisosOlgaAntes = count(enviosWhatsapp('5511955550201'));
$posPendente($idLocalOlga, '0 minutes');
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, ['motivo_atraso' => 'Chuva'] + $fila, $desk);
verificar('reenvio com os avisos ainda em andamento (menos de 2 min): 503 registro_em_processamento, sem aviso', $r['status'] === 503
    && ($r['json']['dados']['codigo'] ?? '') === 'registro_em_processamento' && count(enviosWhatsapp('5511955550201')) === $avisosOlgaAntes, $r['texto']);
$posPendente($idLocalOlga, '5 minutes');
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, ['motivo_atraso' => 'Chuva'] + $fila, $desk);
$enviosOlga = enviosWhatsapp('5511955550201');
verificar('reenvio depois que a primeira requisição morreu: ja_registrado, o aviso sai (com o motivo) e fica dado por feito', $r['status'] === 200
    && ($r['json']['dados']['ja_registrado'] ?? null) === true && ($r['json']['dados']['avisos']['registro']['enviados'] ?? 0) === 1
    && count($enviosOlga) === $avisosOlgaAntes + 1 && str_contains((string) end($enviosOlga)['texto'], 'Chuva')
    && valor("SELECT pos_processado_em IS NOT NULL FROM tb_registro_offline WHERE id_escola = ? AND id_local = ?::uuid", [$escolaOff, $idLocalOlga]) === true,
    [$r['texto'], $avisosOlgaAntes, count($enviosOlga)]);
$r = $atrasoOff($tOff, $olga, "$dOff1 07:40", $idLocalOlga, ['motivo_atraso' => 'Chuva'] + $fila, $desk);
verificar('reenvio seguinte: sem avisos de novo', $r['status'] === 200 && $r['json']['dados']['avisos'] === null && count(enviosWhatsapp('5511955550201')) === $avisosOlgaAntes + 1, $r['texto']);
$posPendente($idLocalPresenca, '5 minutes');
$r = post('presenca/registrar.php', $corpoPresenca, $tOff, $desk);
verificar('presença: o reenvio refaz a conferência da entrada e avisa da entrada atrasada que a primeira requisição gravou', $r['status'] === 200
    && ($r['json']['dados']['ja_registrado'] ?? null) === true && ($r['json']['dados']['entrada']['id_atraso'] ?? 0) === $idAtrasoRita
    && count(enviosWhatsapp('5511955550203')) === 2 && (int) valor("SELECT count(*) FROM tb_atraso WHERE id_aluno = ?", [$rita]) === 1, $r['texto']);

// O desktop guarda a fila por escola: o login e o perfil trazem id_escola.
$r = post('user/selectCoord.php', ['email' => 'gestao@offline.test', 'senha' => 'Senha@123']);
verificar('login traz id_escola', $r['status'] === 200 && ($r['json']['dados']['id_escola'] ?? 0) === $escolaOff, $r['texto']);
$r = post('conta/perfil.php', [], $tOff, $desk);
verificar('perfil traz id_escola', $r['status'] === 200 && ($r['json']['dados']['id_escola'] ?? 0) === $escolaOff, $r['texto']);

// A migração roda de novo sem erro e sem mexer no que já está gravado.
$antesMigracao = (int) valor("SELECT count(*) FROM tb_registro_offline");
try {
    $pdo->exec((string) file_get_contents($raizDoCodigo . '/database/migrations/024_registros_offline.sql'));
    $erroMigracao = null;
} catch (PDOException $erro) {
    $erroMigracao = $erro->getMessage();
}
verificar('migração 024 roda de novo sem erro e sem apagar os mapeamentos', $erroMigracao === null
    && (int) valor("SELECT count(*) FROM tb_registro_offline") === $antesMigracao && $antesMigracao > 0, $erroMigracao);

// ------------------------------------------------------------ resultado
$passaram = $total - count($falhas);
echo "\nResultado: $passaram/$total verificações passaram.\n";
if (!empty($falhas)) {
    echo "\nFALHARAM:\n";
    foreach ($falhas as $falha) {
        echo "  - $falha\n";
    }
    exit(1);
}
exit(0);
