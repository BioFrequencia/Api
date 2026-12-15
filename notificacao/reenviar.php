<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/mensagemManual.php';
require_once __DIR__ . '/../helpers/lgpd.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * "Enviar" (aviso pendente) e "Tentar de novo" (aviso que deu erro):
 * { id_notificacao } -> { id_notificacao, status, erro, enviado_por, enviado_em }.
 *
 * A mensagem sai pelo número e pelo e-mail do BioFrequência, em qualquer
 * plano: é o envio manual do Básico (no Pro os avisos já saem sozinhos).
 * Fica registrado quem clicou e quando (envio_manual_por/envio_manual_em,
 * migração 026). Canal ainda não configurado no servidor: nada sai, a
 * mensagem continua pendente e a resposta diz isso.
 *
 * A linha é travada num UPDATE só (enviando_desde) antes de sair: dois
 * cliques ou duas pessoas ao mesmo tempo não mandam duas vezes. No e-mail
 * vai a mesma chave de idempotência do primeiro envio - se ele tinha saído
 * e só a resposta se perdeu, o provedor não repete.
 */
$idCoordenacao = autenticar();
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
$dados = json_decode(file_get_contents("php://input"), true) ?? [];
if (!inteiroValido($dados['id_notificacao'] ?? null)) {
    enviarErro("Informe a mensagem.", 422);
}
$idNotificacao = (int) $dados['id_notificacao'];

try {
    $trava = $conexao->prepare("
        UPDATE tb_notificacao n SET enviando_desde = NOW()
        FROM tb_aluno a, tb_sala s
        WHERE n.id_notificacao = ? AND n.status_notificacao IN (?, ?) AND n.mensagem IS DISTINCT FROM ?
          AND (n.enviando_desde IS NULL OR n.enviando_desde < NOW() - INTERVAL '2 minutes')
          AND a.id_aluno = n.id_aluno AND s.id_sala = a.id_sala AND s.id_escola = ?
        RETURNING n.id_notificacao, n.id_responsavel, n.id_aluno, n.canal, n.mensagem, n.assunto, a.nome_aluno
    ");
    $trava->execute([$idNotificacao, NOTIFICACAO_PENDENTE, NOTIFICACAO_ERRO, MARCA_DA_ANONIMIZACAO, $idEscola]);
    $linha = $trava->fetch(PDO::FETCH_ASSOC);
    if (!$linha) {
        $existe = $conexao->prepare("
            SELECT n.status_notificacao, n.mensagem FROM tb_notificacao n
            JOIN tb_aluno a ON a.id_aluno = n.id_aluno
            JOIN tb_sala s ON s.id_sala = a.id_sala
            WHERE n.id_notificacao = ? AND s.id_escola = ?
        ");
        $existe->execute([$idNotificacao, $idEscola]);
        $existente = $existe->fetch(PDO::FETCH_ASSOC);
        if ($existente === false) {
            enviarErro("Mensagem não encontrada nesta escola.", 404);
        }
        // O aluno foi anonimizado: o texto foi apagado e o aviso não sai mais.
        if ($existente['mensagem'] === MARCA_DA_ANONIMIZACAO) {
            enviarErro("Esta mensagem foi apagada na anonimização do aluno e não pode ser enviada.", 409);
        }
        $status = $existente['status_notificacao'];
        enviarErro($status === NOTIFICACAO_ENVIADA
            ? "Esta mensagem já foi enviada."
            : "Esta mensagem já está sendo enviada. Atualize a lista em instantes.", 409);
    }
    $busca = $conexao->prepare("
        SELECT id_responsavel, nome_responsavel, telefone_responsavel, email_responsavel FROM tb_responsavel WHERE id_responsavel = ? AND id_escola = ?
    ");
    $busca->execute([$linha['id_responsavel'], $idEscola]);
    $responsavel = $busca->fetch(PDO::FETCH_ASSOC) ?: [];
    // O nome e o contato da escola do aluno: remetente, rodapé e "responder para".
    $escolaDoAluno = escolaDoAlunoParaAviso($conexao, (int) $linha['id_aluno']);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao enviar.", 500, $erro);
}

// Mensagens de antes da migração 011 não tinham assunto (o e-mail precisa de um).
$assunto = trim((string) ($linha['assunto'] ?? ''));
if ($assunto === '') {
    $assunto = assuntoDoAviso((string) ($escolaDoAluno['nome'] ?? 'escola'), (string) $linha['nome_aluno']);
}
$texto = textoDaMensagemGravada((string) $linha['mensagem']);
[$resultado, $conteudo, $motivo, $remetente] = entregarMensagem(
    (string) $linha['canal'], $responsavel, $assunto, $texto, 'biofrequencia-notificacao-' . $idNotificacao, $escolaDoAluno, true
);
$statusBanco = statusPorResultadoEnvio($resultado);
$erroEnvio = $resultado === ENVIO_FALHOU ? $motivo : null;
$saiu = $resultado !== ENVIO_SEM_PROVEDOR;
try {
    // Canal indisponível: só solta a trava (nada saiu, ninguém "enviou").
    $grava = $conexao->prepare($saiu ? "
        UPDATE tb_notificacao
        SET status_notificacao = ?, mensagem = ?, data_envio_notificacao = ?, erro_envio = ?, remetente_envio = ?,
            envio_manual_por = ?, envio_manual_em = NOW(), enviando_desde = NULL
        WHERE id_notificacao = ?
        RETURNING envio_manual_em
    " : "UPDATE tb_notificacao SET enviando_desde = NULL WHERE id_notificacao = ? RETURNING envio_manual_em");
    $grava->execute($saiu
        ? [$statusBanco, $conteudo, $resultado === ENVIO_OK ? agoraUtc()->format('Y-m-d H:i:s') : null, $erroEnvio, $remetente, $idCoordenacao, $idNotificacao]
        : [$idNotificacao]);
    $enviadoEm = $grava->fetchColumn() ?: null;
    $nome = $conexao->prepare("SELECT nome_coordenacao FROM tb_coordenacao WHERE id_coordenacao = ?");
    $nome->execute([$idCoordenacao]);
    $enviadoPor = $nome->fetchColumn() ?: null;
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao gravar o resultado do envio.", 500, $erro);
}

$canal = (string) $linha['canal'] === 'whatsapp' ? 'WhatsApp' : 'e-mail';
$status = $saiu ? statusNotificacaoParaApi($statusBanco) : 'pendente';
$mensagem = match (true) {
    !$saiu => "O envio por $canal ainda não está disponível no BioFrequência. A mensagem continua pendente.",
    $status === 'enviada' => "Mensagem enviada por $canal.",
    default => "O envio falhou. Confira o contato do responsável ou tente mais tarde.",
};
enviarSucesso($mensagem, [
    'id_notificacao' => $idNotificacao,
    'status' => $status,
    'erro' => $erroEnvio,
    'enviado_por' => $saiu ? $enviadoPor : null,
    'enviado_em' => $saiu ? $enviadoEm : null,
]);
