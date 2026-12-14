<?php
/**
 * Registro de acesso a dados pessoais (migração 025): quem da escola viu
 * um dado que as telas mostram mascarado. Quem chama grava o registro
 * ANTES de devolver o dado; se a gravação falhar, o dado não sai.
 */
function registrarAcessoDado(PDO $conexao, int $idEscola, int $idCoordenacao, string $tipoDado,
                             string $tabela, int $idRegistro, ?string $finalidade = null): void {
    $conexao->prepare("
        INSERT INTO tb_log_acesso_dado (id_escola, id_coordenacao, tipo_dado, tabela, id_registro, finalidade)
        VALUES (?, ?, ?, ?, ?, ?)
    ")->execute([$idEscola, $idCoordenacao, $tipoDado, $tabela, $idRegistro, $finalidade]);
}
