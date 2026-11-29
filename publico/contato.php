<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/contatoComercial.php';

/**
 * Formulário de contato do site público, sem login (migração 017).
 *
 *   { nome, email, telefone?, escola?, cargo?, mensagem, consentimento: true, site: "" }
 *
 * "site" é o campo escondido contra robôs: preenchido, a resposta é a do
 * sucesso e nada é gravado. Regras e limites em helpers/contatoComercial.php.
 * 201 { id_contato }; 422 com o campo em dados.campo; 429 no limite.
 */
$dados = json_decode(file_get_contents("php://input"), true);
if (!is_array($dados)) {
    $dados = [];
}

if (contatoPareceRobo($dados)) {
    enviarSucesso(MENSAGEM_CONTATO_RECEBIDO, ['id_contato' => null], 201);
}

[$contato, $erro, $campo] = lerContatoComercial($dados);
if ($contato === null) {
    enviarErro($erro, 422, null, ['campo' => $campo]);
}

$ipHash = hashDoIpDoContato(ipDoVisitante($_SERVER, confiarNoProxy()), JWT_SECRET_KEY);

try {
    $conexao->beginTransaction();
    $conexao->prepare("SELECT pg_advisory_xact_lock(?, 0)")->execute([TRAVA_CONTATO_COMERCIAL]);
    $stmt = $conexao->prepare("
        SELECT COUNT(*) FILTER (WHERE ip_hash = ? AND criado_em > NOW() - INTERVAL '1 hour') AS da_rede,
               COUNT(*) AS no_dia
        FROM tb_contato_comercial
        WHERE criado_em > NOW() - INTERVAL '1 day'
    ");
    $stmt->execute([$ipHash]);
    $contagem = $stmt->fetch(PDO::FETCH_ASSOC);
    if (contatoPassouDoLimite((int) $contagem['da_rede'], (int) $contagem['no_dia'])) {
        $conexao->rollBack();
        enviarErro(MENSAGEM_CONTATO_LIMITE, 429);
    }

    $stmt = $conexao->prepare("
        INSERT INTO tb_contato_comercial (nome, email, telefone, escola, cargo, mensagem, ip_hash)
        VALUES (?, ?, ?, ?, ?, ?, ?)
        RETURNING id_contato
    ");
    $stmt->execute([$contato['nome'], $contato['email'], $contato['telefone'], $contato['escola'],
        $contato['cargo'], $contato['mensagem'], $ipHash]);
    $idContato = (int) $stmt->fetchColumn();
    $conexao->commit();
} catch (PDOException $erroBanco) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao enviar a mensagem. Tente de novo em instantes.", 500, $erroBanco);
}

// Depois do COMMIT: o aviso por e-mail nunca derruba o contato já gravado.
avisarEquipeDoContato($contato);

enviarSucesso(MENSAGEM_CONTATO_RECEBIDO, ['id_contato' => $idContato], 201);
