<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/assistenteIa.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Assistente BioFrequência: uma pergunta sobre os dados da escola de quem
 * está logado (qualquer conta da equipe). Plano Pro (com a cobrança
 * ligada); com a cobrança desligada, basta IA_ATIVA. Ver docs/IA.md.
 *
 *   { pergunta, periodo?: {inicio, fim}, id_turma? }
 *     -> { resposta, periodo: {inicio, fim}, periodo_anterior: {inicio, fim},
 *          id_turma, turma, perguntas_restantes_hoje, aviso, id_conversa }
 *
 * Erros (em dados.codigo): 422 com "campo" (pergunta, periodo, id_turma);
 * 404 turma de outra escola; 403 "recurso_do_plano_pro" (recurso
 * "assistente_ia"); 429 "limite_diario_ia"; 503 "ia_indisponivel" com
 * motivo "ia_desligada", "provedor" ou "limite_do_provedor" (a cota do
 * provedor ou IA_LIMITE_DIARIO_TOTAL, somando todas as escolas).
 *
 * O modelo recebe só números da escola, com os alunos como "Aluno N"
 * (helpers/assistenteIa.php). A pergunta e a resposta ficam na conversa de
 * quem perguntou, cifradas, por 30 dias (ia/conversa.php); id_conversa é
 * null quando não foram guardadas (sem BIOMETRIA_CHAVE ou falha no banco).
 */
$idCoordenacao = autenticar();
$conta = contaDaCoordenacao($conexao, $idCoordenacao);
$idEscola = $conta['id_escola'];
$gestao = $conta['papel'] === 'gestor';

$dados = json_decode(file_get_contents("php://input"), true);
$dados = is_array($dados) ? $dados : [];

[$pergunta, $erro] = lerPergunta($dados['pergunta'] ?? null);
if ($erro !== null) {
    enviarErro($erro, 422, null, ['campo' => 'pergunta']);
}
[$periodo, $erro] = lerPeriodoDaPergunta($dados['periodo'] ?? null, hojeNaEscola());
if ($erro !== null) {
    enviarErro($erro, 422, null, ['campo' => 'periodo']);
}
$idTurma = $dados['id_turma'] ?? null;
if ($idTurma !== null && $idTurma !== '' && filter_var($idTurma, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
    enviarErro('Turma inválida.', 422, null, ['campo' => 'id_turma']);
}
$idTurma = $idTurma === null || $idTurma === '' ? null : (int) $idTurma;

try {
    $situacao = situacaoDoAssistenteNoBanco($conexao, $idEscola);
    $turma = null;
    if ($idTurma !== null) {
        $stmt = $conexao->prepare("SELECT id_sala, nome_sala FROM tb_sala WHERE id_sala = ? AND id_escola = ?");
        $stmt->execute([$idTurma, $idEscola]);
        $turma = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao preparar o assistente.", 500, $erro);
}

if ($situacao['motivo'] === 'ia_desligada') {
    enviarErro(mensagemDoAssistente('ia_desligada', $gestao), 503, null, ['codigo' => 'ia_indisponivel', 'motivo' => 'ia_desligada']);
}
if ($situacao['motivo'] === 'recurso_do_plano_pro') {
    enviarErro(mensagemDoAssistente('recurso_do_plano_pro', $gestao), 403, null,
        ['codigo' => 'recurso_do_plano_pro', 'recurso' => 'assistente_ia', 'pode_gerenciar' => $gestao]);
}
if ($idTurma !== null && $turma === null) {
    enviarErro('Turma não encontrada.', 404);
}

$limite = limiteDiarioDaIa();
$caracteres = mb_strlen($pergunta);
// O dia da reserva vale também para a devolução (a pergunta pode passar da meia-noite).
$diaDaReserva = hojeNaEscola();
try {
    [$usadas, $recusa] = reservarPergunta($conexao, $idEscola, $diaDaReserva, $limite, limiteTotalDaIa(), $caracteres);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao preparar o assistente.", 500, $erro);
}
if ($recusa === 'limite_diario') {
    enviarErro(mensagemDoAssistente('limite_diario', $gestao), 429, null,
        ['codigo' => 'limite_diario_ia', 'limite' => $limite, 'perguntas_restantes_hoje' => 0]);
}
if ($recusa === 'limite_total') {
    enviarErro(mensagemDoAssistente('limite_do_provedor', $gestao), 503, null,
        ['codigo' => 'ia_indisponivel', 'motivo' => 'limite_do_provedor']);
}

// Sem resposta, a pergunta volta para o limite do dia.
$devolver = function () use ($conexao, $idEscola, $diaDaReserva, $caracteres): void {
    try {
        devolverPergunta($conexao, $idEscola, $diaDaReserva, $caracteres);
    } catch (PDOException $erro) {
        error_log('[BioFrequenciaApi] Assistente IA: pergunta não devolvida ao limite: ' . $erro->getMessage());
    }
};
try {
    $dadosDaEscola = dadosDaEscolaParaIa($conexao, $idEscola, $periodo, $turma, $pergunta);
} catch (PDOException $erro) {
    $devolver();
    enviarErro("Erro no servidor ao reunir os dados da escola.", 500, $erro);
}
[$contexto, $pseudonimos] = contextoParaIa($dadosDaEscola);
$perguntaSemDados = perguntaSemDadosPessoais($pergunta, $dadosDaEscola['nomes'], $pseudonimos);

[$texto, $falha] = perguntarAoModelo(mensagensParaIa($contexto, $perguntaSemDados));
if ($texto === null) {
    $devolver();
    enviarErro($falha === 'limite_do_provedor'
            ? mensagemDoAssistente('limite_do_provedor', $gestao)
            : 'O assistente não conseguiu responder agora. Tente de novo em alguns minutos.',
        503, null, ['codigo' => 'ia_indisponivel', 'motivo' => $falha]);
}

$nomePorPseudonimo = [];
foreach ($pseudonimos as $id => $pseudonimo) {
    $nomePorPseudonimo[$pseudonimo] = $dadosDaEscola['nomes'][$id];
}

$resposta = respostaComNomes($texto, $nomePorPseudonimo);
$idConversa = null;
$chaveDaConversa = chaveDaConversaIa(chaveBiometria());
if ($chaveDaConversa !== null) {
    try {
        $idConversa = guardarNaConversaIa($conexao, $chaveDaConversa, $idEscola, $idCoordenacao, $pergunta, $resposta, $periodo,
            $turma === null ? null : (int) $turma['id_sala']);
    } catch (PDOException $erro) {
        error_log('[BioFrequenciaApi] Assistente IA: conversa não guardada: ' . $erro->getMessage());
    }
}

enviarSucesso("Resposta do assistente.", [
    'resposta' => $resposta,
    'periodo' => $periodo,
    'periodo_anterior' => $dadosDaEscola['anterior'],
    'id_turma' => $turma === null ? null : (int) $turma['id_sala'],
    'turma' => $turma['nome_sala'] ?? null,
    'perguntas_restantes_hoje' => max(0, $limite - $usadas),
    'aviso' => 'Resposta gerada por IA a partir dos registros da escola. Confira os números antes de decidir.',
    'id_conversa' => $idConversa,
]);
