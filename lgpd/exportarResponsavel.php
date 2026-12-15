<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Tudo o que o sistema guarda de um responsável nesta escola (com o CPF
 * inteiro: é o próprio titular quem recebe). Só a gestão; cada exportação
 * fica registrada em tb_log_acesso_dado.
 *
 *   { id_responsavel, formato?: json|csv, id_pedido? }
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idResponsavel = $dados['id_responsavel'] ?? null;
if (!inteiroValido($idResponsavel)) {
    enviarErro("Informe um responsável válido.", 422);
}
[$opcoes, $erro] = lerOpcoesDaExportacao($dados);
if ($opcoes === null) {
    enviarErro($erro, 422);
}

try {
    $exportacao = dadosDoResponsavel($conexao, (int) $idResponsavel, $idEscola);
    if ($exportacao['responsavel'] === []) {
        enviarErro("Responsável não encontrado.", 404);
    }
    registrarAcessoDado($conexao, $idEscola, $idCoordenacao, 'exportacao', 'tb_responsavel', (int) $idResponsavel, 'Exportação dos dados do responsável');
    concluirPedidoDoTitular($conexao, $opcoes['id_pedido'], $idEscola, $idCoordenacao, 'Dados exportados (' . strtoupper($opcoes['formato']) . ').');
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao exportar os dados do responsável.", 500, $erro);
}
entregarExportacao($exportacao, $opcoes['formato'], 'responsavel-' . (int) $idResponsavel);
