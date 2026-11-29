<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * A gestão tira UM aluno da escola fora do fim do ano (transferência,
 * abandono) ou traz de volta quem saiu por engano.
 *
 *   { id_aluno, situacao: "transferido" | "concluiu" | "abandonou" | "ativo" }
 *
 * Quem sai some das listas e do app, com o histórico guardado: a matrícula
 * fecha hoje com a saída como resultado e a biometria é apagada (quem
 * volta cadastra o rosto de novo). Quem volta ganha uma matrícula nova na
 * turma dele - se ela foi encerrada, a gestão reabre a turma ou muda o
 * aluno de turma antes (409).
 */
$idCoordenacao = autenticar();
$conta = exigirGestor($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados['id_aluno'] ?? null;
$situacao = $dados['situacao'] ?? null;
if (!inteiroValido($idAluno)) {
    enviarErro("Aluno inválido.", 400);
}
if (!in_array($situacao, SITUACOES_ALUNO, true)) {
    enviarErro("Situação inválida: use transferido, concluiu, abandonou ou ativo.", 422);
}
$idAluno = (int) $idAluno;
exigirAlunoDaEscola($conexao, $idAluno, $conta['id_escola']);

try {
    $conexao->beginTransaction();
    $stmt = $conexao->prepare("
        SELECT a.situacao_aluno, a.id_sala, s.nome_sala, s.situacao_sala
        FROM tb_aluno a JOIN tb_sala s ON s.id_sala = a.id_sala
        WHERE a.id_aluno = ? FOR UPDATE OF a
    ");
    $stmt->execute([$idAluno]);
    $atual = $stmt->fetch(PDO::FETCH_ASSOC);
    if ($atual['situacao_aluno'] === $situacao) {
        $conexao->rollBack();
        enviarErro("O aluno já está nessa situação.", 409);
    }
    if ($situacao === 'ativo' && $atual['situacao_sala'] !== 'ativa') {
        $conexao->rollBack();
        enviarErro("A turma {$atual['nome_sala']} foi encerrada: reabra a turma em Escola › Turmas e horários antes de trazer o aluno de volta.", 409);
    }
    $conexao->prepare("
        UPDATE tb_aluno
        SET situacao_aluno = ?, saiu_em = CASE WHEN ? = 'ativo' THEN NULL ELSE NOW() END
        WHERE id_aluno = ?
    ")->execute([$situacao, $situacao, $idAluno]);

    $biometrias = 0;
    if ($situacao === 'ativo') {
        // Voltou: uma matrícula nova (a de antes ficou fechada, como histórico).
        fecharMatricula($conexao, $idAluno, null);
        abrirMatricula($conexao, $idAluno, (int) $atual['id_sala'],
            anoLetivoVigente(anoLetivoEncerrado($conexao, $conta['id_escola']), agoraNaEscola()), (int) $idCoordenacao);
    } else {
        // Saiu, ou mudou o motivo da saída (ex.: concluiu -> transferido).
        if (fecharMatricula($conexao, $idAluno, $situacao) === null) {
            $conexao->prepare("
                UPDATE tb_matricula SET resultado = ?
                WHERE id_matricula = (SELECT id_matricula FROM tb_matricula WHERE id_aluno = ? ORDER BY inicio DESC, id_matricula DESC LIMIT 1)
            ")->execute([$situacao, $idAluno]);
        }
        $biometrias = apagarBiometriaDe($conexao, [$idAluno]);
    }
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao mudar a situação do aluno.", 500, $erro);
}
$mensagem = match ($situacao) {
    'ativo' => "Aluno de volta à turma. Se ele usava a biometria, cadastre o rosto de novo.",
    'abandonou' => "Aluno retirado da escola (deixou a escola). O histórico continua guardado.",
    default => "Aluno retirado da escola. O histórico continua guardado.",
};
enviarSucesso($mensagem, ["situacao" => $situacao, "biometrias_apagadas" => $biometrias]);
