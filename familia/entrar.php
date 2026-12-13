<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/familia.php';
require_once __DIR__ . '/../helpers/tentativas.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família, passo 2 do login (sem login): troca o CPF e o
 * código do e-mail por um token do app.
 *
 *   { cpf, codigo: "123456", lembrar?: bool }
 *
 * O código vale 10 minutos, aceita 5 tentativas e é usado uma vez. Cada
 * e-mail recebeu um código próprio: a sessão fica presa ao CPF e ao e-mail
 * do código digitado, e vale só para os cadastros com esse e-mail. A
 * recusa é sempre a mesma (MENSAGEM_CODIGO_FAMILIA_INVALIDO): não diz se o
 * CPF existe nem se o código venceu. Erros seguidos também esperam pelo
 * limite de tentativas de login (helpers/tentativas.php), com chaves só da
 * família: não bloqueiam o login da equipe da escola na mesma rede. 429.
 *
 * "lembrar": true pede uma sessão de 30 dias; sem ele, 1 dia. Cada login é
 * uma sessão (tb_sessao_familia), encerrada por familia/sair.php.
 * 403 "familia_indisponivel" quando o código está certo, mas nenhuma escola
 * dos filhos está liberada para o app agora.
 */
$dados = json_decode(file_get_contents("php://input"), true);
$dados = is_array($dados) ? $dados : [];
$cpf = cpfDaFamilia($dados['cpf'] ?? null);
$codigo = $dados['codigo'] ?? null;
$lembrar = ($dados['lembrar'] ?? false) === true;

if ($cpf === null) {
    enviarErro("Informe um CPF válido.", 422, null, ['campo' => 'cpf']);
}
if (!codigoFamiliaValido($codigo)) {
    enviarErro("Informe o código de 6 números que enviamos por e-mail.", 422, null, ['campo' => 'codigo']);
}

$segredo = segredoDaFamilia();
$chaveCpf = chaveDoCpfDaFamilia($cpf, $segredo);
// O limite de login conta por "e-mail" e por rede: aqui, o CPF e o IP com
// um prefixo próprio, para os erros da família (pais no Wi-Fi da escola)
// não bloquearem o login da equipe na mesma rede.
$chaveDoLogin = 'familia:' . $cpf;
$ip = 'familia|' . ipDoCliente();

try {
    $espera = esperaDoLogin($conexao, $chaveDoLogin, $ip);
    if ($espera !== null) {
        header('Retry-After: ' . $espera);
        enviarErro(mensagemDeEsperaDoLogin($espera), 429, null, ['espera_segundos' => $espera]);
    }

    $conexao->beginTransaction();
    // Os códigos do último pedido (pedir outro vence os anteriores), um por e-mail.
    $stmt = $conexao->prepare("
        SELECT id_codigo, chave_email, codigo_hash, tentativas, expira_em <= NOW() AS vencido
        FROM tb_codigo_familia
        WHERE chave_cpf = ? AND usado_em IS NULL AND expira_em > NOW() - INTERVAL '1 day'
        ORDER BY id_codigo
        FOR UPDATE
    ");
    $stmt->execute([$chaveCpf]);
    [$resultado, $usado] = resultadoDoCodigoFamilia($stmt->fetchAll(PDO::FETCH_ASSOC), $codigo, $chaveCpf, $segredo);

    if ($resultado !== 'valido') {
        if ($resultado === 'errado') {
            $conexao->prepare("UPDATE tb_codigo_familia SET tentativas = tentativas + 1 WHERE chave_cpf = ? AND usado_em IS NULL AND expira_em > NOW()")
                ->execute([$chaveCpf]);
        }
        $conexao->commit();
        registrarFalhaDeLogin($conexao, $chaveDoLogin, $ip);
        enviarErro(MENSAGEM_CODIGO_FAMILIA_INVALIDO, 401);
    }
    $conexao->prepare("UPDATE tb_codigo_familia SET usado_em = NOW() WHERE id_codigo = ?")->execute([$usado['id_codigo']]);
    $conexao->commit();
    limparFalhasDoEmail($conexao, $chaveDoLogin);

    $sessao = ['cpf' => $cpf, 'chave_email' => (string) $usado['chave_email']];
    $cadastros = exigirCadastrosDaFamilia($conexao, $sessao);
    $duracao = $lembrar ? DURACAO_SESSAO_FAMILIA_LEMBRAR : DURACAO_SESSAO_FAMILIA;
    $conexao->exec("DELETE FROM tb_sessao_familia WHERE expira_em < NOW() - INTERVAL '30 days'");
    $idSessao = criarSessaoFamilia($conexao, $cpf, $sessao['chave_email'], $lembrar, $duracao, $_SERVER['HTTP_USER_AGENT'] ?? null);

    enviarSucesso("Login realizado com sucesso.", [
        "token"     => criarTokenFamilia($idSessao, $duracao),
        "expira_em" => time() + $duracao,
        "nome"      => $cadastros[0]['nome_responsavel'],
        "escolas"   => escolasParaFamilia($cadastros),
    ]);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao entrar.", 500, $erro);
}
