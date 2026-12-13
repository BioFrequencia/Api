<?php
header('Content-Type: application/json; charset=utf-8');
require_once __DIR__ . '/../helpers/cors.php';
require_once __DIR__ . '/../database/conexao.php';
require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../Authentication/familia.php';

/**
 * App BioFrequência Família: os filhos. Só os alunos ativos vinculados a
 * um cadastro da sessão (o CPF e o e-mail do login), na mesma escola do cadastro, e só das
 * escolas liberadas para o app - conferido a cada requisição.
 *
 * [{ id_aluno, nome_aluno, turma, periodo, escola, id_escola, parentesco }]
 * Sem foto: o app não recebe nada da biometria.
 */
$sessao = autenticarFamilia();
$cadastros = exigirCadastrosDaFamilia($conexao, $sessao);

try {
    $filhos = array_map(fn(array $aluno) => [
        "id_aluno"   => $aluno['id_aluno'],
        "nome_aluno" => $aluno['nome_aluno'],
        "turma"      => $aluno['turma'],
        "periodo"    => $aluno['periodo'],
        "escola"     => $aluno['escola'],
        "id_escola"  => $aluno['id_escola'],
        "parentesco" => $aluno['parentesco'],
    ], alunosDaFamilia($conexao, $cadastros));
    enviarSucesso("Filhos carregados com sucesso.", ["filhos" => $filhos]);
} catch (PDOException $erro) {
    enviarErro("Erro no servidor ao carregar os filhos.", 500, $erro);
}
