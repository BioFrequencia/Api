<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/familia.php';

/**
 * App BioFrequência Família, passo 1 do login (sem login): manda um código
 * de 6 números ao e-mail que a escola cadastrou para o responsável.
 *
 *   { cpf }
 *
 * A resposta é sempre a mesma, exista o CPF ou não (MENSAGEM_CODIGO_FAMILIA),
 * e sai antes de qualquer consulta que dependa do cadastro: nem o texto nem
 * o tempo revelam quem está cadastrado. O código só sai se algum cadastro
 * com esse CPF, numa escola liberada para o app e com aluno ativo
 * vinculado, tiver e-mail. Cada e-mail diferente recebe um código próprio,
 * e o login fica preso ao e-mail do código usado (helpers/familia.php).
 * Pedir outro vence os anteriores.
 *
 * Limites (contam todo pedido, com ou sem cadastro): 1 por minuto e 5 por
 * hora por CPF, 20 por hora por rede. 429 com a espera em segundos.
 */
$dados = json_decode(file_get_contents("php://input"), true);
$cpf = cpfDaFamilia(is_array($dados) ? ($dados['cpf'] ?? null) : null);
if ($cpf === null) {
    enviarErro("Informe um CPF válido.", 422, null, ['campo' => 'cpf']);
}
if (!emailConfigurado()) {
    enviarErro("O envio de e-mails não está configurado neste servidor. Tente de novo mais tarde.", 503);
}

$segredo = segredoDaFamilia();
$chaveCpf = chaveDoCpfDaFamilia($cpf, $segredo);
$chaveRede = chaveDaRedeDaFamilia(ipDoVisitante($_SERVER, confiarNoProxy()), $segredo);

try {
    $conexao->beginTransaction();
    // Pedidos ao mesmo tempo não furam os limites: um trava a rede, outro o
    // CPF, sempre nessa ordem (sem deadlock).
    $trava = $conexao->prepare("SELECT pg_advisory_xact_lock(hashtext(?))");
    $trava->execute(['familia-rede:' . $chaveRede]);
    $trava->execute(['familia:' . $chaveCpf]);
    $stmt = $conexao->prepare("
        SELECT chave_cpf = ? AS do_cpf, chave_rede = ? AS da_rede, EXTRACT(EPOCH FROM (NOW() - criado_em))::int AS idade
        FROM tb_pedido_codigo_familia
        WHERE (chave_cpf = ? OR chave_rede = ?) AND criado_em > NOW() - INTERVAL '1 hour'
    ");
    $stmt->execute([$chaveCpf, $chaveRede, $chaveCpf, $chaveRede]);
    $doCpf = [];
    $daRede = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $linha) {
        if (valorBooleano($linha['do_cpf'])) $doCpf[] = (int) $linha['idade'];
        if (valorBooleano($linha['da_rede'])) $daRede[] = (int) $linha['idade'];
    }
    $espera = esperaParaNovoCodigo($doCpf, $daRede);
    if ($espera !== null) {
        $conexao->rollBack();
        header('Retry-After: ' . $espera);
        enviarErro(mensagemDeEsperaDoCodigo($espera), 429, null, ['espera_segundos' => $espera]);
    }
    $conexao->prepare("INSERT INTO tb_pedido_codigo_familia (chave_cpf, chave_rede) VALUES (?, ?)")->execute([$chaveCpf, $chaveRede]);
    // O que saiu das janelas não serve para mais nada: as tabelas ficam pequenas.
    $conexao->exec("DELETE FROM tb_pedido_codigo_familia WHERE criado_em < NOW() - INTERVAL '1 day'");
    $conexao->exec("DELETE FROM tb_codigo_familia WHERE expira_em < NOW() - INTERVAL '1 day'");
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao pedir o código.", 500, $erro);
}

enviarSucessoEContinuar(MENSAGEM_CODIGO_FAMILIA);

// Daqui em diante a resposta já saiu. O pedido acima, já gravado, segura
// outro do mesmo CPF por 1 minuto: esta parte não roda duas vezes juntas.
$destinos = [];
$codigos = [];
try {
    foreach (cadastrosDaFamilia($conexao, $cpf, null) as $cadastro) {
        if ($cadastro['email'] !== null && emailValido($cadastro['email'])) {
            $destinos[mb_strtolower($cadastro['email'])] ??= $cadastro['nome_responsavel'];
        }
    }
    if ($destinos !== []) {
        $conexao->beginTransaction();
        $conexao->prepare("UPDATE tb_codigo_familia SET expira_em = NOW() WHERE chave_cpf = ? AND usado_em IS NULL AND expira_em > NOW()")
            ->execute([$chaveCpf]);
        $codigos = codigosPorEmailDaFamilia(array_keys($destinos));
        $insere = $conexao->prepare("
            INSERT INTO tb_codigo_familia (chave_cpf, chave_email, codigo_hash, expira_em) VALUES (?, ?, ?, NOW() + make_interval(secs => ?))
        ");
        foreach ($codigos as $email => $codigo) {
            $chaveEmail = chaveDoEmailDaFamilia($email, $segredo);
            $insere->execute([$chaveCpf, $chaveEmail, hashDoCodigoFamilia($codigo, $chaveCpf, $chaveEmail, $segredo), VALIDADE_CODIGO_FAMILIA_SEGUNDOS]);
        }
        $conexao->commit();
    }
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    error_log('[BioFrequenciaApi] código do app da família não gerado: ' . $erro->getMessage());
    exit;
}

foreach ($codigos as $email => $codigo) {
    [$assunto, $texto, $html] = mensagemDoCodigoFamilia($destinos[$email], $codigo);
    if (enviarEmail($email, $assunto, $texto, $html) !== ENVIO_OK) {
        error_log('[BioFrequenciaApi] código do app da família não enviado (provedor recusou)');
    }
}
exit;
