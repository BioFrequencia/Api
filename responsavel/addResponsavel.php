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
 * Cadastra um responsável e já vincula ao aluno informado (tb_responsavel
 * + tb_aluno_responsavel). tb_responsavel.id_aluno é preenchido com o
 * mesmo aluno do vínculo inicial - mantido por compatibilidade com o
 * schema existente, mas tb_aluno_responsavel é que decide de fato quem
 * está vinculado a quem (um responsável pode ser vinculado a mais de um
 * aluno depois, via vincularResponsavel.php - útil para irmãos).
 *
 * Cada escola tem o próprio cadastro do responsável (migração 018): CPF,
 * telefone e e-mail são únicos dentro da escola, não no banco inteiro. O
 * pai com um filho em cada escola é cadastrado nas duas, com os mesmos
 * dados; uma escola nunca vê nem altera o cadastro da outra. O gênero é
 * opcional (NULL); quando vem, o banco tem CHECK ('Masculino','Feminino',
 * 'Indefinido'). WhatsApp exige celular; e-mail exige e-mail.
 *
 * CPF já cadastrado NESTA escola:
 *  - vinculado a algum aluno: 409 com o id, para o site oferecer o
 *    vínculo (vincularResponsavel.php);
 *  - sem vínculo nenhum (todos os vínculos foram removidos): o cadastro
 *    é reaproveitado com os dados novos.
 * CPF de outra escola não conta: esta escola ganha o próprio cadastro.
 */
$idCoordenacao = autenticar();

$dados = json_decode(file_get_contents("php://input"), true) ?? [];

$idAluno = $dados["id_aluno"] ?? null;
$nome = $dados["nome_responsavel"] ?? null;
$cpf = $dados["cpf_responsavel"] ?? null;
$telefone = $dados["telefone_responsavel"] ?? null;
$email = $dados["email_responsavel"] ?? null;
[$genero, $erroGenero] = lerGeneroResponsavel($dados["genero_responsavel"] ?? null);
$canal = $dados["canal_preferido"] ?? 'whatsapp';
[$parentesco, $erroParentesco] = lerParentesco($dados["parentesco"] ?? null);

if (!inteiroValido($idAluno)) {
    enviarErro("Informe um aluno válido.", 422);
}
if (!campoPreenchido($nome) || mb_strlen(trim($nome)) > 150) {
    enviarErro("Informe o nome do responsável (até 150 caracteres).", 422);
}
if (!cpfValido($cpf)) {
    enviarErro(mensagemCpfInvalido(is_string($cpf) ? $cpf : null), 422);
}
if (!telefoneValido($telefone)) {
    enviarErro("Informe um telefone válido (10 ou 11 dígitos, com DDD).", 422);
}
if (campoPreenchido($email) && (!emailValido($email) || mb_strlen(trim($email)) > 150)) {
    enviarErro("Informe um email válido (ou deixe em branco).", 422);
}
if ($erroGenero !== null) {
    enviarErro($erroGenero, 422);
}
if (!in_array($canal, CANAIS_RESPONSAVEL, true)) {
    enviarErro("Canal inválido: use whatsapp, email ou ambos.", 422);
}
if ($erroParentesco !== null) {
    enviarErro($erroParentesco, 422);
}
$erroCanal = erroDoCanalResponsavel($canal, $telefone, $email);
if ($erroCanal !== null) {
    enviarErro($erroCanal, 422);
}

$nome = trim($nome);
$cpfDigitos = somenteDigitos($cpf);
$telefoneDigitos = somenteDigitos($telefone);
$email = campoPreenchido($email) ? mb_strtolower(trim($email)) : null;

$idEscola = escolaDaCoordenacao($conexao, $idCoordenacao);
exigirAlunoDaEscola($conexao, $idAluno, $idEscola);

try {
    $busca = $conexao->prepare("
        SELECT r.id_responsavel,
               EXISTS (SELECT 1 FROM tb_aluno_responsavel ar WHERE ar.id_responsavel = r.id_responsavel) AS vinculado
        FROM tb_responsavel r WHERE r.cpf_responsavel = ? AND r.id_escola = ?
    ");
    $busca->execute([$cpfDigitos, $idEscola]);
    $existente = $busca->fetch(PDO::FETCH_ASSOC);

    if ($existente && in_array($existente['vinculado'], [true, 't', 'true', 1, '1'], true)) {
        enviarErro(
            "Já existe um responsável com este CPF nesta escola. Use \"Buscar\" pelo CPF para vinculá-lo a este aluno.",
            409, null, ["id_responsavel" => (int) $existente['id_responsavel']]
        );
    }

    $conexao->beginTransaction();

    if ($existente) {
        $idResponsavel = (int) $existente['id_responsavel'];
        $grava = $conexao->prepare("
            UPDATE tb_responsavel
            SET id_aluno = ?, nome_responsavel = ?, telefone_responsavel = ?, email_responsavel = ?, genero_responsavel = ?,
                canal_preferido = ?
            WHERE id_responsavel = ? AND id_escola = ?
        ");
        $grava->execute([$idAluno, $nome, $telefoneDigitos, $email, $genero, $canal, $idResponsavel, $idEscola]);
    } else {
        $grava = $conexao->prepare("
            INSERT INTO tb_responsavel (id_aluno, nome_responsavel, cpf_responsavel, telefone_responsavel, email_responsavel, genero_responsavel, canal_preferido, id_escola)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?)
            RETURNING id_responsavel
        ");
        $grava->bindValue(1, $idAluno);
        $grava->bindValue(2, $nome);
        $grava->bindValue(3, $cpfDigitos);
        $grava->bindValue(4, $telefoneDigitos);
        $grava->bindValue(5, $email, $email === null ? PDO::PARAM_NULL : PDO::PARAM_STR);
        $grava->bindValue(6, $genero);
        $grava->bindValue(7, $canal);
        $grava->bindValue(8, $idEscola, PDO::PARAM_INT);
        $grava->execute();
        $idResponsavel = (int) $grava->fetchColumn();
    }

    $vinculo = $conexao->prepare("INSERT INTO tb_aluno_responsavel (id_aluno, id_responsavel, parentesco) VALUES (?, ?, ?)");
    $vinculo->execute([$idAluno, $idResponsavel, $parentesco]);

    $conexao->commit();

    enviarSucesso("Responsável cadastrado com sucesso.", ["id_responsavel" => $idResponsavel]);
} catch (PDOException $erro) {
    if ($conexao->inTransaction()) {
        $conexao->rollBack();
    }
    $sqlState = $erro->errorInfo[0] ?? $erro->getCode();
    if ($sqlState === '23505') {
        enviarErro(mensagemDuplicidadeResponsavel($erro->getMessage()), 409, $erro);
    }
    enviarErro("Erro no servidor ao cadastrar o responsável.", 500, $erro);
}
