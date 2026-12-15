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
 * Consentimento do responsável para o uso da biometria do aluno (LGPD:
 * dado biométrico de criança ou adolescente só com consentimento
 * específico de um dos pais ou responsável - arts. 11 e 14).
 *
 *   { id_aluno, nome_responsavel | id_responsavel, metodo?, versao_termo?, evidencia? }
 *       registra (ou atualiza) o consentimento
 *   { id_aluno, revogar: true, evidencia? }
 *       revoga e APAGA a biometria do aluno
 *
 * id_responsavel: um responsável vinculado ao aluno (o nome vem do
 * cadastro dele). metodo: termo_assinado | presencial | digital | outro.
 * evidencia: onde está a prova (ex.: "termo arquivado na secretaria").
 *
 * A coordenação registra depois de colher o termo; a API guarda quem
 * autorizou, quem registrou e quando. Cada concessão e cada revogação
 * vira um evento que não muda mais (biometria/historicoConsentimento.php).
 * O aluno sem consentimento continua com o registro manual de presença.
 */
$idCoordenacao = (int) autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$idAluno = $dados["id_aluno"] ?? null;
$nomeResponsavel = $dados["nome_responsavel"] ?? null;
$idResponsavel = $dados["id_responsavel"] ?? null;
$revogar = ($dados["revogar"] ?? false) === true;

if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
$idAluno = (int) $idAluno;
if ($idResponsavel !== null && !inteiroValido($idResponsavel)) {
    enviarErro("Informe um responsável válido.", 422);
}
if (!$revogar && $idResponsavel === null && (!campoPreenchido($nomeResponsavel) || mb_strlen(trim($nomeResponsavel)) > 150)) {
    enviarErro("Informe o nome do responsável que autorizou o uso da biometria.", 422);
}
[$detalhes, $erroDetalhes] = lerDetalhesDoConsentimento($dados);
if ($detalhes === null) {
    enviarErro($erroDetalhes, 422);
}

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    if ($idResponsavel !== null) {
        $busca = $conexao->prepare("
            SELECT r.nome_responsavel FROM tb_responsavel r
            JOIN tb_aluno_responsavel ar ON ar.id_responsavel = r.id_responsavel
            WHERE r.id_responsavel = ? AND ar.id_aluno = ? AND r.id_escola = ?
        ");
        $busca->execute([(int) $idResponsavel, $idAluno, $idEscola]);
        $nomeDoCadastro = $busca->fetchColumn();
        if ($nomeDoCadastro === false || trim((string) $nomeDoCadastro) === '') {
            enviarErro("Este responsável não está vinculado ao aluno.", 422);
        }
        $nomeResponsavel = (string) $nomeDoCadastro;
        $idResponsavel = (int) $idResponsavel;
    }

    $conexao->beginTransaction();
    if ($revogar) {
        $atual = $conexao->prepare("SELECT nome_responsavel FROM tb_consentimento_biometria WHERE id_aluno = ?");
        $atual->execute([$idAluno]);
        $nomeAtual = $atual->fetchColumn();
        foreach (['tb_biometria_facial', 'tb_biometria_digital', 'tb_consentimento_biometria'] as $tabela) {
            $conexao->prepare("DELETE FROM $tabela WHERE id_aluno = ?")->execute([$idAluno]);
        }
        registrarEventoDeConsentimento($conexao, $idAluno, $idEscola, 'revogado',
            $idResponsavel !== null ? $nomeResponsavel : ($nomeAtual !== false ? $nomeAtual : null),
            $idResponsavel, $detalhes, 'escola', $idCoordenacao);
        $conexao->commit();
        enviarSucesso("Consentimento revogado e biometria do aluno apagada.");
    }

    $grava = $conexao->prepare("
        INSERT INTO tb_consentimento_biometria (id_aluno, nome_responsavel, id_coordenacao)
        VALUES (?, ?, ?)
        ON CONFLICT (id_aluno) DO UPDATE SET
            nome_responsavel = EXCLUDED.nome_responsavel,
            id_coordenacao = EXCLUDED.id_coordenacao,
            registrado_em = NOW()
        RETURNING registrado_em
    ");
    $grava->execute([$idAluno, trim($nomeResponsavel), $idCoordenacao]);
    $registradoEm = $grava->fetchColumn();
    registrarEventoDeConsentimento($conexao, $idAluno, $idEscola, 'concedido', trim($nomeResponsavel), $idResponsavel,
        $detalhes, 'escola', $idCoordenacao);
    $conexao->commit();

    enviarSucesso("Consentimento registrado.", ["registrado_em" => $registradoEm]);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao registrar o consentimento.", 500, $erro);
}
