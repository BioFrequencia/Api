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
 * Entrada atrasada: o aluno chegou depois do início da aula mais a
 * tolerância da escola.
 *
 *   { id_aluno, dta_atraso?: "AAAA-MM-DD HH:MM" (padrão: agora),
 *     motivo_atraso?, observacao_atraso?, justificado_atraso?, id_local?, guardado_em? }
 *
 * 422 fora de dia de aula ou do horário da turma, ou dentro da
 * tolerância (helpers/calendario.php); 409 numa segunda entrada atrasada
 * no mesmo dia. Depois de gravar, os avisos aos responsáveis
 * (helpers/avisos.php) - a resposta diz o que saiu.
 *
 * id_local (UUID do software desktop, helpers/registroOffline.php): o
 * reenvio devolve o mesmo registro com ja_registrado, e a segunda entrada
 * do dia vira 200 com ja_existia (sem avisos nos dois casos). Com
 * guardado_em (registro guardado sem conexão), dta_atraso é obrigatório e
 * vale por até 7 dias.
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];

if (!isset($dados["id_aluno"]) || !inteiroValido($dados["id_aluno"])) {
    enviarErro("Informe um aluno válido.", 422);
}

$idAluno     = (int) $dados["id_aluno"];
$motivo      = $dados["motivo_atraso"] ?? null;
$observacao  = $dados["observacao_atraso"] ?? null;
$justificado = !empty($dados["justificado_atraso"]);

if ($motivo !== null && (!is_string($motivo) || mb_strlen(trim($motivo)) > 150)) {
    enviarErro("O motivo deve ter no máximo 150 caracteres.", 422);
}
if ($observacao !== null && !is_string($observacao)) {
    enviarErro("Observação inválida.", 422);
}
$idLocal = lerIdLocal($dados);
$guardadoEm = lerGuardadoEm($dados, $idLocal);
$momentoUtc = lerMomentoDoEvento($dados["dta_atraso"] ?? null);

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
if ($idLocal !== null) {
    // Antes das outras conferências: o reenvio recebe o próprio registro
    // mesmo que o aluno tenha saído da escola ou passado a janela.
    $repetido = registroOfflineExistente($conexao, $idEscola, $idLocal);
    if ($repetido !== null) {
        enviarEventoOfflineRepetido($conexao, $repetido, 'atraso', $idAluno, $idLocal, $idEscola, $guardadoEm);
    }
}
if ($guardadoEm !== null) {
    $momentoUtc = exigirMomentoOffline($momentoUtc);
}
$momentoUtc = $momentoUtc ?? agoraUtc()->format('Y-m-d H:i:s');
exigirAlunoAtivoDaEscola($conexao, $idAluno, $idEscola);
$contexto = exigirHorarioDoRegistro($conexao, 'atraso', $idAluno, $idEscola, $momentoUtc);

$repetido = null;
try {
    $conexao->beginTransaction();
    $repetido = $idLocal !== null ? travarRegistroOffline($conexao, $idEscola, $idLocal) : null;
    if ($repetido === null) {
        $atraso = registrarEventoFrequencia(
            $conexao, 'atraso', $idAluno, (int) $idCoordenacao, $momentoUtc, $motivo, $observacao, $justificado, ['origem' => 'manual']
        );
        if ($idLocal !== null) {
            gravarRegistroOffline($conexao, $idEscola, $idLocal, 'atraso', $atraso['id'], (int) $idCoordenacao, $momentoUtc, !$atraso['ja_existia']);
        }
    }
    $conexao->commit();
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao registrar a entrada atrasada.", 500, $erro);
}
if ($repetido !== null) {
    enviarEventoOfflineRepetido($conexao, $repetido, 'atraso', $idAluno, $idLocal, $idEscola, $guardadoEm);
}

if ($atraso['ja_existia']) {
    $dataLocal = dataBr(dataNaEscola($atraso['data']));
    $mensagem = "Este aluno já tem entrada atrasada registrada em $dataLocal. Nada foi lançado em duplicidade.";
    if ($idLocal === null) {
        enviarErro($mensagem, 409);
    }
    enviarSucesso($mensagem, [
        "id_atraso"     => $atraso["id"],
        "dta_atraso"    => $atraso["data"],
        "avisos"        => null,
        "id_local"      => $idLocal,
        "ja_registrado" => false,
        "ja_existia"    => true,
    ]);
}

$avisos = avisosDepoisDoRegistro(
    $conexao, $idEscola, $idAluno, $contexto['turma']['nome_aluno'], 'atraso', $atraso['data'], is_string($motivo) ? $motivo : null,
    null, avisoOfflineAtrasado($guardadoEm)
);
if ($idLocal !== null) {
    concluirPosProcessamento($conexao, $idEscola, $idLocal);
}

$resposta = [
    "id_atraso"  => $atraso["id"],
    "dta_atraso" => $atraso["data"],
    "avisos"     => $avisos,
];
if ($idLocal !== null) {
    $resposta += ["id_local" => $idLocal, "ja_registrado" => false, "ja_existia" => false];
}
enviarSucesso("Entrada atrasada registrada.", $resposta);
