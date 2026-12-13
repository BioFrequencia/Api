<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/registroEvento.php';
require_once __DIR__ . '/../helpers/avisos.php';
require_once __DIR__ . '/../helpers/registroOffline.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Saída antecipada: o aluno saiu antes do fim da aula (migração 008).
 * Mesmas regras da entrada atrasada (user/marcarAtraso.php): só num dia
 * de aula, dentro do horário da turma, uma por aluno por dia.
 *
 *   { id_aluno, dta_saida?: "AAAA-MM-DD HH:MM" (padrão: agora),
 *     motivo_saida?, observacao_saida?, justificado_saida?, retirado_por?, id_local?, guardado_em? }
 *
 * retirado_por: quem buscou o aluno (a escola só libera menor com um
 * adulto autorizado). id_local e guardado_em: como na entrada atrasada.
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];

if (!isset($dados["id_aluno"]) || !inteiroValido($dados["id_aluno"])) {
    enviarErro("Informe um aluno válido.", 422);
}

$idAluno     = (int) $dados["id_aluno"];
$motivo      = $dados["motivo_saida"] ?? null;
$observacao  = $dados["observacao_saida"] ?? null;
$justificado = !empty($dados["justificado_saida"]);
$retiradoPor = $dados["retirado_por"] ?? null;

if ($motivo !== null && (!is_string($motivo) || mb_strlen(trim($motivo)) > 150)) {
    enviarErro("O motivo deve ter no máximo 150 caracteres.", 422);
}
if ($observacao !== null && !is_string($observacao)) {
    enviarErro("Observação inválida.", 422);
}
if ($retiradoPor !== null && (!is_string($retiradoPor) || mb_strlen(trim($retiradoPor)) > 150)) {
    enviarErro("O nome de quem buscou o aluno deve ter no máximo 150 caracteres.", 422);
}
$retiradoPor = is_string($retiradoPor) && trim($retiradoPor) !== '' ? trim($retiradoPor) : null;
$idLocal = lerIdLocal($dados);
$guardadoEm = lerGuardadoEm($dados, $idLocal);
$momentoUtc = lerMomentoDoEvento($dados["dta_saida"] ?? null);

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
if ($idLocal !== null) {
    // Antes das outras conferências: o reenvio recebe o próprio registro
    // mesmo que o aluno tenha saído da escola ou passado a janela.
    $repetido = registroOfflineExistente($conexao, $idEscola, $idLocal);
    if ($repetido !== null) {
        enviarEventoOfflineRepetido($conexao, $repetido, 'saida', $idAluno, $idLocal, $idEscola, $guardadoEm);
    }
}
if ($guardadoEm !== null) {
    $momentoUtc = exigirMomentoOffline($momentoUtc);
}
$momentoUtc = $momentoUtc ?? agoraUtc()->format('Y-m-d H:i:s');
exigirAlunoAtivoDaEscola($conexao, $idAluno, $idEscola);
$contexto = exigirHorarioDoRegistro($conexao, 'saida', $idAluno, $idEscola, $momentoUtc);

$repetido = null;
try {
    $conexao->beginTransaction();
    $repetido = $idLocal !== null ? travarRegistroOffline($conexao, $idEscola, $idLocal) : null;
    if ($repetido === null) {
        $saida = registrarEventoFrequencia(
            $conexao, 'saida', $idAluno, (int) $idCoordenacao, $momentoUtc, $motivo, $observacao, $justificado,
            ['retirado_por' => $retiradoPor]
        );
        if ($idLocal !== null) {
            gravarRegistroOffline($conexao, $idEscola, $idLocal, 'saida', $saida['id'], (int) $idCoordenacao, $momentoUtc, !$saida['ja_existia']);
        }
    }
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao registrar a saída antecipada.", 500, $erro);
}
if ($repetido !== null) {
    enviarEventoOfflineRepetido($conexao, $repetido, 'saida', $idAluno, $idLocal, $idEscola, $guardadoEm);
}

if ($saida['ja_existia']) {
    $dataLocal = dataBr(dataNaEscola($saida['data']));
    $mensagem = "Este aluno já tem saída antecipada registrada em $dataLocal. Nada foi lançado em duplicidade.";
    if ($idLocal === null) {
        enviarErro($mensagem, 409);
    }
    enviarSucesso($mensagem, [
        "id_saida"      => $saida["id"],
        "dta_saida"     => $saida["data"],
        "avisos"        => null,
        "id_local"      => $idLocal,
        "ja_registrado" => false,
        "ja_existia"    => true,
    ]);
}

$avisos = avisosDepoisDoRegistro(
    $conexao, $idEscola, $idAluno, $contexto['turma']['nome_aluno'], 'saida', $saida['data'],
    is_string($motivo) ? $motivo : null, $retiradoPor, avisoOfflineAtrasado($guardadoEm)
);
if ($idLocal !== null) {
    concluirPosProcessamento($conexao, $idEscola, $idLocal);
}

$resposta = [
    "id_saida"  => $saida["id"],
    "dta_saida" => $saida["data"],
    "avisos"    => $avisos,
];
if ($idLocal !== null) {
    $resposta += ["id_local" => $idLocal, "ja_registrado" => false, "ja_existia" => false];
}
enviarSucesso("Saída antecipada registrada.", $resposta);
