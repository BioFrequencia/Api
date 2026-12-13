<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/presenca.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/registroOffline.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Registro de presença sem a identificação facial do servidor:
 *   - "manual": a coordenação escolhe o aluno na lista (o reconhecimento
 *     falhou, o aluno não tem biometria, etc.);
 *   - "digital": o SDK do leitor de digital identificou o aluno no
 *     aparelho (ver biometria/templatesDigitais.php).
 *
 *   { id_aluno, metodo, id_local?, momento?: "AAAA-MM-DD HH:MM", guardado_em? }
 *
 * Uma presença por aluno por dia: repetir devolve a já registrada.
 * Presença nova depois da tolerância da escola também registra a entrada
 * atrasada ("entrada" na resposta).
 *
 * id_local: presença do software desktop (helpers/registroOffline.php); o
 * reenvio devolve a mesma presença com ja_registrado, e a presença que já
 * existia no dia vem com ja_existia. Com internet, o horário é o do
 * servidor. A presença guardada no computador sem conexão leva também
 * guardado_em e o momento em que foi feita: o dia e o horário são os dele
 * (até 7 dias atrás, num dia de aula, sempre manual). Só o desktop envia
 * momento.
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados["id_aluno"] ?? null;
$metodo = $dados["metodo"] ?? 'manual';

if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
if (!in_array($metodo, ['manual', 'digital'], true)) {
    enviarErro("Método inválido: use manual ou digital (a facial é registrada pela identificação).", 422);
}

$idAluno = (int) $idAluno;
$idLocal = lerIdLocal($dados);
$guardadoEm = lerGuardadoEm($dados, $idLocal);
if ($guardadoEm === null && ($dados["momento"] ?? null) !== null) {
    enviarErro("O horário da presença só é aceito em registro guardado sem conexão no software desktop.", 422, null, ['campo' => 'momento']);
}
if ($guardadoEm !== null && $metodo !== 'manual') {
    enviarErro("Presença guardada sem conexão é sempre manual.", 422, null, ['campo' => 'metodo']);
}
$momentoUtc = lerMomentoDoEvento($dados["momento"] ?? null);
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);

/**
 * Reenvio de uma presença já recebida: a mesma presença, sem conferir a
 * entrada de novo - a não ser que a primeira requisição tenha morrido
 * antes disso.
 */
$enviarRepetida = function (array $mapa) use ($conexao, $idAluno, $idLocal, $idEscola, $idCoordenacao, $guardadoEm): void {
    $registro = registroDoIdLocal($conexao, $mapa, 'presenca', $idAluno);
    $entrada = null;
    if ($mapa['pos_pendente']) {
        if (!assumirPosProcessamento($conexao, $idEscola, $idLocal)) {
            enviarRegistroEmProcessamento();
        }
        $entrada = conferirEntradaDaPresenca(
            $conexao, $idAluno, (int) $idCoordenacao, $idEscola, $registro['registrada_em'], $registro['metodo'],
            avisoOfflineAtrasado($guardadoEm), true
        );
        concluirPosProcessamento($conexao, $idEscola, $idLocal);
    }
    enviarSucesso("Esta presença já tinha sido recebida.", [
        "aluno"         => dadosDoAluno($conexao, $idAluno),
        "presenca"      => ["nova" => false] + normalizarPresenca($registro),
        "entrada"       => $entrada,
        "id_local"      => $idLocal,
        "ja_registrado" => true,
        "ja_existia"    => false,
    ]);
};
if ($idLocal !== null) {
    // Antes das outras conferências, como em user/marcarAtraso.php.
    $repetida = registroOfflineExistente($conexao, $idEscola, $idLocal);
    if ($repetida !== null) {
        $enviarRepetida($repetida);
    }
}
if ($guardadoEm !== null) {
    $momentoUtc = exigirMomentoOffline($momentoUtc);
    exigirDiaLetivoDaPresenca($conexao, $idEscola, $momentoUtc);
}
exigirAlunoAtivoDaEscola($conexao, $idAluno, $idEscola);

try {
    if ($idLocal === null) {
        $presenca = registrarPresenca($conexao, $idAluno, $idCoordenacao, $metodo);
    } else {
        $conexao->beginTransaction();
        $repetida = travarRegistroOffline($conexao, $idEscola, $idLocal);
        if ($repetida === null) {
            $presenca = registrarPresenca($conexao, $idAluno, $idCoordenacao, $metodo, null, $momentoUtc);
            gravarRegistroOffline(
                $conexao, $idEscola, $idLocal, 'presenca', $presenca['id_presenca'], (int) $idCoordenacao,
                $momentoUtc ?? $presenca['registrada_em'], $presenca['nova']
            );
        }
        $conexao->commit();
        if ($repetida !== null) {
            $enviarRepetida($repetida);
        }
    }
    // Presença nova depois da tolerância vira entrada atrasada (helpers/presenca.php).
    $entrada = $presenca['nova']
        ? conferirEntradaDaPresenca(
            $conexao, $idAluno, (int) $idCoordenacao, $idEscola, $presenca['registrada_em'], $metodo, avisoOfflineAtrasado($guardadoEm)
        )
        : null;
    if ($idLocal !== null && $presenca['nova']) {
        concluirPosProcessamento($conexao, $idEscola, $idLocal);
    }
    $resposta = ["aluno" => dadosDoAluno($conexao, $idAluno), "presenca" => $presenca, "entrada" => $entrada];
    if ($idLocal !== null) {
        $resposta += ["id_local" => $idLocal, "ja_registrado" => false, "ja_existia" => !$presenca['nova']];
    }
    enviarSucesso(
        $presenca['nova'] ? mensagemDaPresenca($entrada)
            : ($idLocal === null ? "A presença deste aluno já estava registrada hoje." : "A presença deste aluno já estava registrada neste dia."),
        $resposta,
        $presenca['nova'] ? 201 : 200
    );
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao registrar a presença.", 500, $erro);
}
