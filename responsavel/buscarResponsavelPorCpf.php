<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/validacaoResponsavel.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

/**
 * Busca um responsável já cadastrado pelo CPF - usado antes de
 * vincularResponsavel.php, para o caso de irmãos (o mesmo responsável já
 * cadastrado para um aluno sendo vinculado a outro), sem precisar
 * cadastrar os dados dele de novo.
 *
 * Só encontra o cadastro da escola de quem chamou, vinculado a algum
 * aluno dela (migração 018: a mesma pessoa pode ter outro cadastro em
 * outra escola, que nunca aparece aqui).
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];
$cpf = $dados["cpf_responsavel"] ?? null;

if (!cpfValido($cpf)) {
    enviarErro("Informe um CPF válido.", 422);
}

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);

try {
    $stmt = $conexao->prepare("
        SELECT DISTINCT r.id_responsavel, r.nome_responsavel, r.cpf_responsavel, r.telefone_responsavel,
               r.email_responsavel, r.genero_responsavel, r.canal_preferido
        FROM tb_responsavel r
        JOIN tb_aluno_responsavel ar ON ar.id_responsavel = r.id_responsavel
        JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
        JOIN tb_sala  s ON s.id_sala  = a.id_sala
        WHERE r.cpf_responsavel = ? AND r.id_escola = ? AND s.id_escola = r.id_escola
    ");
    $stmt->bindValue(1, somenteDigitos($cpf));
    $stmt->bindValue(2, $idEscola);
    $stmt->execute();
    $responsavel = $stmt->fetch(PDO::FETCH_ASSOC);

    if (!$responsavel) {
        enviarErro("Nenhum responsável cadastrado com esse CPF nesta escola.", 404);
    }

    // Os alunos desta escola que ele já acompanha (irmãos), para a tela
    // mostrar antes de vincular.
    $alunos = $conexao->prepare("
        SELECT a.id_aluno, a.nome_aluno, s.nome_sala, ar.parentesco
        FROM tb_aluno_responsavel ar
        JOIN tb_aluno a ON a.id_aluno = ar.id_aluno
        JOIN tb_sala s ON s.id_sala = a.id_sala
        WHERE ar.id_responsavel = ? AND s.id_escola = ?
        ORDER BY a.nome_aluno
    ");
    $alunos->execute([$responsavel['id_responsavel'], $idEscola]);
    $responsavel['alunos'] = $alunos->fetchAll(PDO::FETCH_ASSOC);

    enviarSucesso("Responsável encontrado.", $responsavel);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao buscar o responsável.", 500, $erro);
}
