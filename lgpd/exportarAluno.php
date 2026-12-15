<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Tudo o que o sistema guarda de um aluno, para entregar ao titular
 * (LGPD, art. 18, II e V). Só a gestão; cada exportação fica registrada
 * em tb_log_acesso_dado.
 *
 *   { id_aluno, formato?: json|csv, id_pedido? }
 *     json -> { exportado_em, dados }; csv -> o arquivo (secao,item,campo,valor)
 *
 * id_pedido: o pedido do titular (lgpd/pedidos.php) atendido com esta
 * exportação - fica concluído.
 */
$idCoordenacao = (int) autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);
$idEscola = (int) $conta['id_escola'];

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados['id_aluno'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
[$opcoes, $erro] = lerOpcoesDaExportacao($dados);
if ($opcoes === null) {
    enviarErro($erro, 422);
}
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    $exportacao = dadosDoAluno($conexao, (int) $idAluno);
    registrarAcessoDado($conexao, $idEscola, $idCoordenacao, 'exportacao', 'tb_aluno', (int) $idAluno, 'Exportação dos dados do aluno');
    concluirPedidoDoTitular($conexao, $opcoes['id_pedido'], $idEscola, $idCoordenacao, 'Dados exportados (' . strtoupper($opcoes['formato']) . ').');
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao exportar os dados do aluno.", 500, $erro);
}
entregarExportacao($exportacao, $opcoes['formato'], 'aluno-' . (int) $idAluno);
