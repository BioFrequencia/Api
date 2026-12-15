<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/tentativas.php';
require_once __DIR__ . '/../helpers/documentosLegais.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Aceite dos documentos legais pela conta (checkbox não marcado no site).
 * Cada aceite fica gravado para sempre: documento, versão, SHA-256 do
 * texto mostrado, data em UTC, IP e navegador.
 *
 *   { aceites: [{ documento, versao, hash_sha256 }, ...] }
 *     -> { aceitos, aceites_pendentes }
 *
 * 409: a versão aceita não é mais a atual (o site recarrega o texto).
 */
$idCoordenacao = (int) autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$lista = $dados['aceites'] ?? null;
if (!is_array($lista) || $lista === [] || !array_is_list($lista) || count($lista) > count(DOCUMENTOS_LEGAIS)) {
    enviarErro("Marque a caixa de aceite dos documentos.", 422);
}
$aceites = [];
foreach ($lista as $item) {
    [$aceite, $erro, $status] = lerAceite($item, (string) $conta['papel']);
    if ($aceite === null) {
        enviarErro($erro, $status);
    }
    $aceites[$aceite['documento']] = $aceite;
}

try {
    $conexao->beginTransaction();
    foreach ($aceites as $aceite) {
        registrarAceite($conexao, $idCoordenacao, (int) $conta['id_escola'], $aceite, ipDoCliente(), $_SERVER['HTTP_USER_AGENT'] ?? null);
    }
    $conexao->commit();
    enviarSucesso("Aceite registrado.", [
        'aceitos' => array_keys($aceites),
        'aceites_pendentes' => pendenciasDeAceite($conexao, $idCoordenacao, (string) $conta['papel']),
    ]);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao registrar o aceite.", 500, $erro);
}
