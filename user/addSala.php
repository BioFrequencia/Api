<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/calendario.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Cadastro de turma pela coordenação, sempre na escola de quem está
 * logado. Antes não existia: as turmas só entravam direto no banco, e uma
 * coordenação nova (que agora ganha uma escola própria e vazia) não teria
 * como começar.
 *
 *   { nome_sala, periodo_sala: Matutino | Vespertino | Noturno | Integral,
 *     horario_inicio: "HH:MM", horario_fim: "HH:MM" }
 *
 * Período e horário são obrigatórios (problemaNoHorarioDaTurma): é o
 * horário que decide se uma entrada é atrasada ou uma saída é antecipada,
 * e a turma sem ele aceitava registro a qualquer hora.
 */
$idCoordenacao = autenticar();
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$nome = $dados["nome_sala"] ?? null;
$periodo = $dados["periodo_sala"] ?? null;
$inicio = $dados["horario_inicio"] ?? null;
$fim = $dados["horario_fim"] ?? null;

if (!campoPreenchido($nome) || mb_strlen(trim($nome)) > 50) {
    enviarErro("Informe o nome da turma (até 50 caracteres).", 422);
}
$problema = problemaNoHorarioDaTurma($periodo, $inicio, $fim);
if ($problema !== null) {
    enviarErro($problema, 422);
}

$nome = preg_replace('/\s+/u', ' ', trim($nome));

try {
    $existe = $conexao->prepare("SELECT situacao_sala FROM tb_sala WHERE id_escola = ? AND lower(nome_sala) = lower(?)");
    $existe->bindValue(1, $idEscola);
    $existe->bindValue(2, $nome);
    $existe->execute();
    $situacaoExistente = $existe->fetchColumn();
    if ($situacaoExistente === 'encerrada') {
        enviarErro("Já existe uma turma encerrada com esse nome: reabra-a em Escola › Turmas e horários.", 409);
    }
    if ($situacaoExistente !== false) {
        enviarErro("Já existe uma turma com esse nome.", 409);
    }

    $insere = $conexao->prepare("
        INSERT INTO tb_sala (nome_sala, periodo_sala, id_escola, horario_inicio, horario_fim) VALUES (?, ?, ?, ?, ?)
        RETURNING id_sala, nome_sala, periodo_sala
    ");
    $insere->execute([$nome, $periodo, $idEscola, $inicio, $fim]);

    enviarSucesso("Turma cadastrada.", $insere->fetch(PDO::FETCH_ASSOC) + ["horario" => horarioDaTurma($periodo, $inicio, $fim)], 201);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao cadastrar a turma.", 500, $erro);
}
