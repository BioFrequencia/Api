<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/consentimentoBiometria.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Cada consentimento da biometria concedido ou revogado para o aluno, do
 * mais antigo ao mais recente (a prova do que a família autorizou).
 *
 *   { id_aluno } -> { eventos: [{ acao: concedido|revogado, nome_responsavel,
 *                     id_responsavel, metodo, versao_termo, evidencia, origem,
 *                     criado_em, registrado_por }] }
 */
$idCoordenacao = (int) autenticar();
$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados['id_aluno'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    enviarSucesso("Histórico do consentimento.", ['eventos' => historicoDoConsentimento($conexao, (int) $idAluno, $idEscola)]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar o histórico do consentimento.", 500, $erro);
}
