<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão encerra uma turma que não vai mais ser usada, ou a reabre:
 *
 *   { id_sala, reabrir?: bool } -> { id_sala, situacao_sala }
 *
 * Encerrar exige a turma sem alunos ativos (409 com quantos são). A turma
 * encerrada some das listas do dia a dia (cadastro, filtros, ano letivo)
 * com todo o histórico guardado: alunos que saíram, matrículas e os
 * registros feitos nela. Nada é apagado.
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idSala = $dados['id_sala'] ?? null;
$reabrir = ($dados['reabrir'] ?? false) === true;
if (!inteiroValido($idSala)) {
    enviarErro("Turma inválida.", 400);
}

try {
    $conexao->beginTransaction();
    $stmt = $conexao->prepare("SELECT nome_sala, situacao_sala FROM tb_sala WHERE id_sala = ? AND id_escola = ? FOR UPDATE");
    $stmt->execute([(int) $idSala, $conta['id_escola']]);
    $turma = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$turma) {
        $conexao->rollBack();
        enviarErro("Turma não encontrada.", 404);
    }
    if ($reabrir) {
        if ($turma['situacao_sala'] === 'ativa') {
            $conexao->rollBack();
            enviarErro("A turma {$turma['nome_sala']} já está ativa.", 409);
        }
        $conexao->prepare("UPDATE tb_sala SET situacao_sala = 'ativa', encerrada_em = NULL, encerrada_por = NULL WHERE id_sala = ?")
            ->execute([(int) $idSala]);
    } else {
        if ($turma['situacao_sala'] === 'encerrada') {
            $conexao->rollBack();
            enviarErro("A turma {$turma['nome_sala']} já está encerrada.", 409);
        }
        $ativos = $conexao->prepare("SELECT COUNT(*) FROM tb_aluno WHERE id_sala = ? AND situacao_aluno = 'ativo'");
        $ativos->execute([(int) $idSala]);
        $quantos = (int) $ativos->fetchColumn();
        if ($quantos > 0) {
            $conexao->rollBack();
            enviarErro("A turma {$turma['nome_sala']} ainda tem " . ($quantos === 1 ? "1 aluno ativo" : "$quantos alunos ativos")
                . ": mude-os de turma ou retire-os da escola antes de encerrar.", 409, null, ['alunos_ativos' => $quantos]);
        }
        $conexao->prepare("UPDATE tb_sala SET situacao_sala = 'encerrada', encerrada_em = NOW(), encerrada_por = ? WHERE id_sala = ?")
            ->execute([(int) $idCoordenacao, (int) $idSala]);
    }
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao " . ($reabrir ? "reabrir" : "encerrar") . " a turma.", 500, $erro);
}
enviarSucesso($reabrir ? "Turma {$turma['nome_sala']} reaberta." : "Turma {$turma['nome_sala']} encerrada. O histórico dela continua guardado.", [
    'id_sala' => (int) $idSala,
    'situacao_sala' => $reabrir ? 'ativa' : 'encerrada',
]);
