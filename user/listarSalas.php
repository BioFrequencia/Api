<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/calendario.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Turmas da escola, com o horário de cada uma: o gravado na turma
 * (horario_inicio/horario_fim, null quando não tem) e o que vale de fato
 * ("horario"), que usa o padrão do período quando a turma não tem um.
 * "horario_definido" false marca a turma antiga sem período nem horário
 * (o "Indefinido", que aceita registro das 07:00 às 23:00): a tela pede à
 * gestão que defina.
 *
 * Só as turmas ATIVAS (migração 016): as encerradas ficam fora das listas
 * do dia a dia. { incluir_encerradas: true } traz todas, com
 * situacao_sala ('ativa' | 'encerrada') e encerrada_em.
 */

$idCoordenacao = autenticar();
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
$dados = json_decode(file_get_contents("php://input"), true);
$incluirEncerradas = is_array($dados) && ($dados['incluir_encerradas'] ?? false) === true;

try {
    // Restrito à escola de quem está logado: antes, qualquer conta via
    // as turmas de todas as escolas da mesma instalação.
    $select = $conexao->prepare("
        SELECT s.id_sala, s.nome_sala, s.periodo_sala, s.situacao_sala,
               to_char(s.encerrada_em, 'YYYY-MM-DD HH24:MI:SS') AS encerrada_em,
               to_char(s.horario_inicio, 'HH24:MI') AS horario_inicio, to_char(s.horario_fim, 'HH24:MI') AS horario_fim,
               (SELECT COUNT(*) FROM tb_aluno a WHERE a.id_sala = s.id_sala AND a.situacao_aluno = 'ativo') AS total_alunos
        FROM tb_sala s WHERE s.id_escola = ? AND (?::boolean OR s.situacao_sala = 'ativa')
        ORDER BY s.nome_sala ASC
    ");
    $select->execute([$idEscola, $incluirEncerradas ? 'true' : 'false']);
    $salas = array_map(function ($sala) {
        $sala['total_alunos'] = (int) $sala['total_alunos'];
        $sala['horario'] = horarioDaTurma($sala['periodo_sala'], $sala['horario_inicio'], $sala['horario_fim']);
        $sala['horario_definido'] = horarioDefinido($sala['periodo_sala'], $sala['horario_inicio'], $sala['horario_fim']);
        return $sala;
    }, $select->fetchAll(PDO::FETCH_ASSOC));

    enviarSucesso("Salas carregadas com sucesso.", $salas);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar as salas.", 500, $erro);
}
