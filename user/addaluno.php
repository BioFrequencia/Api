<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/escola.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../Authentication/Authentication.php';

// Só coordenadores autenticados podem cadastrar alunos.
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];

// nome_aluno (não "aluno") para ficar consistente com a coluna no banco,
// com o Model.Student do desktop e com o padrão usado no resto da API.
$nomeAluno    = $dados["nome_aluno"] ?? null;
$idSala       = $dados["id_sala"] ?? null;
$dtaNascAluno = $dados["dta_nasc_aluno"] ?? null;
$generoAluno  = $dados["genero_aluno"] ?? null;


if (!campoPreenchido($nomeAluno)) {
    enviarErro("Informe o nome do aluno.", 422);
}
if (!inteiroValido($idSala)) {
    enviarErro("Selecione uma sala/turma válida.", 422);
}
if (!dataNascimentoValida($dtaNascAluno)) {
    enviarErro("Informe uma data de nascimento válida (não pode ser futura nem implausível).", 422);
}
// Gênero opcional (minimização: o sistema não usa para nada). Vazio vira NULL;
// "Outro" (clientes antigos) vira "Indefinido", como no responsável.
if (!campoPreenchido($generoAluno)) {
    $generoAluno = null;
} else {
    $generoAluno = trim($generoAluno) === 'Outro' ? 'Indefinido' : trim($generoAluno);
    if (!in_array($generoAluno, ['Feminino', 'Masculino', 'Indefinido'], true)) {
        enviarErro("Informe um gênero válido (ou deixe em branco).", 422);
    }
}

// Nome de aluno sempre em maiúsculas (pedido da escola; migração 016).
$nomeAluno = nomeDeAlunoPadronizado($nomeAluno);
if (mb_strlen($nomeAluno) > 150) {
    enviarErro("O nome do aluno pode ter até 150 caracteres.", 422);
}

// A turma precisa existir, pertencer à escola de quem está cadastrando -
// sem isso, bastaria mandar o id de uma turma de outra escola para
// inserir um aluno no cadastro alheio - e estar ativa.
$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
exigirTurmaAtivaDaEscola($conexao, $idSala, $idEscola);

try {
    $conexao->beginTransaction();
    $insert = $conexao->prepare(
        "INSERT INTO tb_aluno(nome_aluno,id_sala,dta_nasc_aluno,genero_aluno)
         VALUES(?,?,?,?)
         RETURNING id_aluno"
    );
    $insert->bindValue(1, $nomeAluno);
    $insert->bindValue(2, $idSala);
    $insert->bindValue(3, $dtaNascAluno);
    $insert->bindValue(4, $generoAluno);
    $insert->execute();
    $idNovo = (int) $insert->fetchColumn();
    abrirMatricula($conexao, $idNovo, (int) $idSala, anoLetivoVigente(anoLetivoEncerrado($conexao, $idEscola), agoraNaEscola()), (int) $idCoordenacao);
    $conexao->commit();

    enviarSucesso("Aluno cadastrado com sucesso.", ["id_aluno" => $idNovo, "nome_aluno" => $nomeAluno]);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    enviarErro("Erro no servidor ao cadastrar o aluno.", 500, $erro);
}
