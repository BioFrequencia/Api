<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/logAcessoDado.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * O CPF inteiro de um responsável da escola - as listas mostram só
 * "***.***.278-**". Só a gestão vê, e cada consulta fica registrada em
 * tb_log_acesso_dado (quem, quando, de qual cadastro).
 *
 *   { id_responsavel }  ->  { cpf_responsavel }
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idResponsavel = $dados['id_responsavel'] ?? null;
if (!inteiroValido($idResponsavel)) {
    enviarErro("Informe um responsável válido.", 422);
}
$idResponsavel = (int) $idResponsavel;

try {
    if (!responsavelVisivelNaEscola($conexao, $idResponsavel, $idEscola)) {
        enviarErro("Responsável não encontrado.", 404);
    }
    $stmt = $conexao->prepare("SELECT cpf_responsavel FROM tb_responsavel WHERE id_responsavel = ? AND id_escola = ?");
    $stmt->execute([$idResponsavel, $idEscola]);
    $cpf = $stmt->fetchColumn();
    if ($cpf === false || $cpf === null || $cpf === '') {
        enviarErro("Responsável não encontrado.", 404);
    }

    registrarAcessoDado($conexao, $idEscola, (int) $idCoordenacao, 'cpf', 'tb_responsavel', $idResponsavel, 'Consulta do CPF na tela de responsáveis');
    enviarSucesso("CPF do responsável.", ["cpf_responsavel" => $cpf]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao consultar o CPF.", 500, $erro);
}
