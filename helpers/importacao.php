<?php
/**
 * Importação de turmas e alunos por planilha: tudo o que não depende do
 * arquivo nem do banco. Os nomes de coluna aceitos, a leitura de cada
 * célula (datas e horários do Excel, períodos, gêneros, canais) e a
 * conferência das linhas contra o que a escola já tem. Funções puras,
 * testadas em tests/helpers_test.php.
 *
 *   helpers/planilha.php        lê o arquivo (PhpSpreadsheet) e gera o modelo
 *   helpers/importacaoEscola.php busca o que a escola já tem e grava
 *   importacao/*.php            os endpoints (modelo, prévia, confirmação)
 *
 * A planilha tem duas abas, "Turmas" e "Alunos" (uma delas pode ficar
 * vazia). O aluno pode estar numa turma que já existe na escola ou numa
 * turma nova da aba Turmas do mesmo arquivo. Nada cruza escolas: tudo é
 * conferido e gravado na escola de quem importa.
 *
 * Os campos são os que o banco já tem (turma: nome, período e horário;
 * aluno: nome, turma, nascimento e gênero; responsável: nome, CPF,
 * telefone, e-mail, parentesco e canal). Turma nova precisa do nome, do
 * período e do início e fim da aula - a mesma regra do cadastro manual
 * (problemaNoHorarioDaTurma). Aluno precisa do nome e da turma; sem data de
 * nascimento ou gênero entra sem a data e com gênero "Indefinido" (dá para
 * completar depois importando de novo com os dados). Não há matrícula/RA
 * no banco: o aluno repetido é reconhecido pelo nome + data de nascimento
 * na escola ou, sem a data, pelo nome na mesma turma.
 *
 * Qualquer linha com erro bloqueia a importação inteira
 * (importacaoBloqueada): a coordenação corrige a planilha e envia de novo.
 */

require_once __DIR__ . '/validacao.php';
require_once __DIR__ . '/validacaoResponsavel.php';
require_once __DIR__ . '/calendario.php';

const IMPORTACAO_TAMANHO_MAXIMO = 2 * 1024 * 1024; // 2 MB
const IMPORTACAO_MAX_TURMAS = 200;
const IMPORTACAO_MAX_ALUNOS = 2000;
const IMPORTACAO_EXTENSOES = ['xlsx', 'xls', 'ods', 'csv'];

/** Os períodos que a importação aceita (os do banco, sem o "Indefinido"). */
const PERIODOS_IMPORTACAO = ['Matutino', 'Vespertino', 'Noturno', 'Integral'];

/**
 * Colunas de cada aba: chave interna => nomes aceitos no cabeçalho (já
 * normalizados: minúsculas, sem acento). O primeiro nome é o do modelo.
 */
const COLUNAS_TURMAS = [
    'turma' => ['turma', 'nome da turma', 'sala', 'nome da sala', 'turma/sala'],
    'periodo' => ['periodo', 'turno'],
    'inicio' => ['inicio da aula', 'inicio', 'horario de inicio', 'hora de inicio', 'entrada'],
    'fim' => ['fim da aula', 'fim', 'horario de fim', 'hora de fim', 'termino', 'saida'],
];
const COLUNAS_ALUNOS = [
    'nome' => ['nome completo', 'nome do aluno', 'aluno', 'nome', 'nome do estudante', 'estudante'],
    'turma' => ['turma', 'sala', 'turma/sala', 'nome da turma'],
    'nascimento' => ['data de nascimento', 'nascimento', 'data nascimento', 'data de nasc', 'dt nascimento', 'data nasc'],
    'genero' => ['genero', 'sexo'],
    'responsavel' => ['responsavel', 'nome do responsavel'],
    'cpf' => ['cpf do responsavel', 'cpf'],
    'telefone' => ['telefone do responsavel', 'telefone', 'celular', 'whatsapp', 'telefone (whatsapp)'],
    'email' => ['e-mail do responsavel', 'email do responsavel', 'e-mail', 'email'],
    'parentesco' => ['parentesco'],
    'canal' => ['avisar por', 'canal', 'canal de aviso', 'avisos por'],
];
const COLUNAS_OBRIGATORIAS = [
    'turmas' => ['turma'],
    'alunos' => ['nome', 'turma'],
];

/** "Período " => "periodo", "E-MAIL" => "e-mail": para comparar cabeçalhos e nomes. */
function normalizarTexto($valor): string {
    $texto = mb_strtolower(trim((string) $valor));
    $texto = strtr($texto, [
        'á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a',
        'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i',
        'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o',
        'ú' => 'u', 'ù' => 'u', 'û' => 'u', 'ü' => 'u',
        'ç' => 'c', 'ñ' => 'n', 'º' => 'o', 'ª' => 'a',
    ]);
    return preg_replace('/\s+/u', ' ', $texto);
}

/** Nome para achar repetidos: "  Ana  Lúcia " e "ana lucia" são o mesmo. */
function chaveDeNome($nome): string {
    return normalizarTexto($nome);
}

/** Nome de turma só com letras e números, sem º/ª ("4º A" = "4A" = "4 a"), para achar a mesma turma escrita de outro jeito. */
function chaveCompactaDeTurma(string $turma): string {
    return preg_replace('/[^a-z0-9]/', '', normalizarTexto(str_replace(['º', 'ª', '°'], '', $turma))) ?? '';
}

/** Texto da célula como a pessoa vê (número inteiro sem ".0"); vazio = "". */
function textoDaCelula($valor): string {
    if ($valor === null) return '';
    if (is_float($valor) && floor($valor) === $valor && abs($valor) < 1e15) {
        return (string) (int) $valor;
    }
    if ($valor instanceof DateTimeInterface) return $valor->format('Y-m-d');
    return trim(preg_replace('/\s+/u', ' ', (string) $valor));
}

/** true quando todas as células da linha estão em branco. */
function linhaEmBranco(array $valores): bool {
    foreach ($valores as $valor) {
        if (textoDaCelula($valor) !== '') return false;
    }
    return true;
}

/**
 * Liga cada coluna conhecida à posição dela no cabeçalho. Devolve
 * ['mapa' => [chave => índice], 'faltando' => [nomes do modelo],
 *  'ignoradas' => [cabeçalhos que não são de nenhuma coluna]].
 */
function mapearCabecalho(array $cabecalho, array $colunas, array $obrigatorias): array {
    $mapa = [];
    $ignoradas = [];
    foreach ($cabecalho as $indice => $titulo) {
        $nome = normalizarTexto($titulo);
        if ($nome === '') continue;
        $achou = null;
        foreach ($colunas as $chave => $aceitos) {
            if (!isset($mapa[$chave]) && in_array($nome, $aceitos, true)) {
                $achou = $chave;
                break;
            }
        }
        if ($achou === null) {
            $ignoradas[] = trim((string) $titulo);
            continue;
        }
        $mapa[$achou] = $indice;
    }
    $faltando = [];
    foreach ($obrigatorias as $chave) {
        if (!isset($mapa[$chave])) $faltando[] = ucfirst($colunas[$chave][0]);
    }
    return ['mapa' => $mapa, 'faltando' => $faltando, 'ignoradas' => $ignoradas];
}

/** Os valores de uma linha por chave ("turma" => "1º A"), pelo mapa do cabeçalho. */
function valoresDaLinha(array $linha, array $mapa): array {
    $valores = [];
    foreach ($mapa as $chave => $indice) {
        $valores[$chave] = $linha[$indice] ?? null;
    }
    return $valores;
}

/** "manhã", "MATUTINO" => "Matutino"; null quando não é um período aceito. */
function lerPeriodo($valor): ?string {
    $texto = normalizarTexto(textoDaCelula($valor));
    $sinonimos = [
        'matutino' => 'Matutino', 'manha' => 'Matutino', 'da manha' => 'Matutino',
        'vespertino' => 'Vespertino', 'tarde' => 'Vespertino', 'da tarde' => 'Vespertino',
        'noturno' => 'Noturno', 'noite' => 'Noturno', 'da noite' => 'Noturno',
        'integral' => 'Integral', 'periodo integral' => 'Integral',
    ];
    return $sinonimos[$texto] ?? null;
}

/** "F", "feminino" => "Feminino"; "M", "masc" => "Masculino"; null se não der. */
function lerGeneroAluno($valor): ?string {
    $texto = normalizarTexto(textoDaCelula($valor));
    if (in_array($texto, ['f', 'fem', 'feminino'], true)) return 'Feminino';
    if (in_array($texto, ['m', 'masc', 'masculino'], true)) return 'Masculino';
    return null;
}

/** Canal de aviso do responsável; em branco vale WhatsApp (como no cadastro). */
function lerCanal($valor): ?string {
    $texto = normalizarTexto(textoDaCelula($valor));
    if ($texto === '' || in_array($texto, ['whatsapp', 'whats', 'wpp', 'zap'], true)) return 'whatsapp';
    if (in_array($texto, ['e-mail', 'email'], true)) return 'email';
    if (in_array($texto, ['ambos', 'os dois', 'whatsapp e e-mail', 'whatsapp e email', 'e-mail e whatsapp', 'email e whatsapp'], true)) return 'ambos';
    return null;
}

/**
 * Horário da aula: "07:00", "7:30", "7h", "07h30" ou a fração do dia que
 * o Excel guarda (0,291666 = 07:00). Devolve [ "HH:MM" ou null, erro ou null ].
 */
function lerHora($valor): array {
    if ($valor === null || textoDaCelula($valor) === '') return [null, null];
    if ($valor instanceof DateTimeInterface) return [$valor->format('H:i'), null];
    if (is_int($valor) || is_float($valor)) {
        $fracao = fmod((float) $valor, 1.0);
        if ($fracao < 0) return [null, 'horário inválido'];
        $minutos = (int) round($fracao * 24 * 60) % (24 * 60);
        return [sprintf('%02d:%02d', intdiv($minutos, 60), $minutos % 60), null];
    }
    $texto = normalizarTexto($valor);
    if (preg_match('/^(\d{1,2})(?:[:h](\d{2}))?h?$/', $texto, $partes)) {
        $hora = (int) $partes[1];
        $minuto = isset($partes[2]) && $partes[2] !== '' ? (int) $partes[2] : 0;
        if ($hora <= 23 && $minuto <= 59) return [sprintf('%02d:%02d', $hora, $minuto), null];
    }
    return [null, 'horário inválido (use HH:MM, ex.: 07:00)'];
}

/**
 * Data de nascimento: o número que o Excel guarda nas datas (dias desde
 * 30/12/1899), "dd/mm/aaaa" (ou com "-" e "."), "aaaa-mm-dd" ou um
 * DateTime. Devolve [ "aaaa-mm-dd" ou null, erro ou null ].
 */
/**
 * Data de uma célula, como Y-m-d: data do Excel (objeto ou número de dias
 * desde 30/12/1899), dd/mm/aaaa (com / . ou -) ou aaaa-mm-dd. Com
 * $anoCurto, também dd/mm/aa (= 20aa). null quando não é uma data que
 * existe (31/02, por exemplo).
 */
function lerDataDaCelula($valor, bool $anoCurto = false): ?string {
    if ($valor === null || textoDaCelula($valor) === '') return null;
    if ($valor instanceof DateTimeInterface) return $valor->format('Y-m-d');
    if (is_int($valor) || is_float($valor) || (is_string($valor) && preg_match('/^\d{4,5}(\.\d+)?$/', trim($valor)))) {
        $dias = (int) floor((float) $valor);
        if ($dias < 1 || $dias >= 2958466) return null;
        return (new DateTimeImmutable('1899-12-30'))->modify("+{$dias} days")->format('Y-m-d');
    }
    $texto = trim((string) $valor);
    if (preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$#', $texto, $p)) {
        [$ano, $mes, $dia] = [(int) $p[3], (int) $p[2], (int) $p[1]];
    } elseif ($anoCurto && preg_match('#^(\d{1,2})[/.-](\d{1,2})[/.-](\d{2})$#', $texto, $p)) {
        [$ano, $mes, $dia] = [2000 + (int) $p[3], (int) $p[2], (int) $p[1]];
    } elseif (preg_match('#^(\d{4})-(\d{1,2})-(\d{1,2})$#', $texto, $p)) {
        [$ano, $mes, $dia] = [(int) $p[1], (int) $p[2], (int) $p[3]];
    } else {
        return null;
    }
    return checkdate($mes, $dia, $ano) ? sprintf('%04d-%02d-%02d', $ano, $mes, $dia) : null;
}

/** Data de nascimento em branco é aceita (o aluno entra sem ela): [null, null]. */
function lerDataDeNascimento($valor): array {
    if ($valor === null || textoDaCelula($valor) === '') return [null, null];
    $data = lerDataDaCelula($valor);
    if ($data === null || !dataNascimentoValida($data)) {
        return [null, 'data de nascimento inválida (use dd/mm/aaaa; não pode ser futura)'];
    }
    return [$data, null];
}

/**
 * Uma linha da aba Turmas, conferida sozinha. Devolve os valores já
 * arrumados e a lista de erros (vazia quando a linha serve). Período,
 * início e fim da aula são obrigatórios, como no cadastro manual: a turma
 * sem horário virava "Indefinido" (07:00 às 23:00) e aceitava entrada
 * atrasada e saída antecipada a qualquer hora. Nada é completado sozinho.
 */
function conferirLinhaDeTurma(array $valores): array {
    $erros = [];
    $nome = textoDaCelula($valores['turma'] ?? null);
    if ($nome === '') {
        $erros[] = 'falta o nome da turma';
    } elseif (mb_strlen($nome) > 50) {
        $erros[] = 'nome da turma com mais de 50 caracteres';
    }
    $textoPeriodo = textoDaCelula($valores['periodo'] ?? null);
    $periodo = lerPeriodo($textoPeriodo);
    if ($textoPeriodo === '') {
        $erros[] = 'falta o período (Matutino, Vespertino, Noturno ou Integral)';
    } elseif ($periodo === null) {
        $erros[] = "período \"{$textoPeriodo}\" desconhecido (use Matutino, Vespertino, Noturno ou Integral)";
    }
    [$inicio, $erroInicio] = lerHora($valores['inicio'] ?? null);
    [$fim, $erroFim] = lerHora($valores['fim'] ?? null);
    if ($erroInicio !== null) {
        $erros[] = 'início da aula: ' . $erroInicio;
    } elseif ($inicio === null) {
        $erros[] = 'falta o início da aula (ex.: 07:00)';
    }
    if ($erroFim !== null) {
        $erros[] = 'fim da aula: ' . $erroFim;
    } elseif ($fim === null) {
        $erros[] = 'falta o fim da aula (ex.: 12:20)';
    }
    if ($inicio !== null && $fim !== null && minutosDoDia($fim) <= minutosDoDia($inicio)) {
        $erros[] = 'o fim da aula precisa ser depois do início';
    }
    return ['nome' => $nome, 'periodo' => $periodo, 'inicio' => $inicio, 'fim' => $fim, 'erros' => $erros, 'avisos' => []];
}

/**
 * Uma linha da aba Alunos, conferida sozinha (sem saber o que a escola
 * já tem). Só o nome e a turma são obrigatórios: sem data de nascimento o
 * aluno entra sem ela, sem gênero entra como "Indefinido". O responsável é
 * opcional: se alguma coluna dele vier preenchida, nome, CPF e telefone
 * passam a ser obrigatórios, como no cadastro de responsável.
 */
function conferirLinhaDeAluno(array $valores): array {
    $erros = [];
    $avisos = [];
    // Nome de aluno em maiúsculas (migração 016): a prévia mostra como vai ficar.
    $nome = textoDaCelula($valores['nome'] ?? null);
    if ($nome !== '') $nome = nomeDeAlunoPadronizado($nome);
    if ($nome === '') {
        $erros[] = 'falta o nome do aluno';
    } elseif (mb_strlen($nome) > 150) {
        $erros[] = 'nome do aluno com mais de 150 caracteres';
    }
    $turma = textoDaCelula($valores['turma'] ?? null);
    if ($turma === '') $erros[] = 'falta a turma';
    [$nascimento, $erroData] = lerDataDeNascimento($valores['nascimento'] ?? null);
    if ($erroData !== null) $erros[] = $erroData;
    $textoGenero = textoDaCelula($valores['genero'] ?? null);
    $genero = lerGeneroAluno($textoGenero);
    if ($textoGenero === '') {
        $genero = 'Indefinido';
    } elseif ($genero === null) {
        $erros[] = "gênero \"{$textoGenero}\" desconhecido (use Feminino ou Masculino)";
    }
    $faltam = array_merge($nascimento === null && $erroData === null ? ['data de nascimento'] : [], $textoGenero === '' ? ['gênero'] : []);
    if ($faltam !== []) {
        $avisos[] = 'sem ' . implode(' e ', $faltam) . ': o aluno entra assim e pode ser completado depois (importe de novo com os dados)';
    }

    $responsavel = null;
    $camposDoResponsavel = ['responsavel', 'cpf', 'telefone', 'email', 'parentesco', 'canal'];
    $algumPreenchido = false;
    foreach ($camposDoResponsavel as $campo) {
        if (textoDaCelula($valores[$campo] ?? null) !== '') $algumPreenchido = true;
    }
    if ($algumPreenchido) {
        $nomeResponsavel = textoDaCelula($valores['responsavel'] ?? null);
        $cpf = somenteDigitos(textoDaCelula($valores['cpf'] ?? null));
        // CPF e telefone digitados como número perdem os zeros da frente no Excel.
        if ($cpf !== '' && strlen($cpf) < 11) $cpf = str_pad($cpf, 11, '0', STR_PAD_LEFT);
        $telefone = somenteDigitos(textoDaCelula($valores['telefone'] ?? null));
        $email = textoDaCelula($valores['email'] ?? null);
        $textoCanal = textoDaCelula($valores['canal'] ?? null);
        $canal = lerCanal($textoCanal);
        [$parentesco, $erroParentesco] = lerParentesco(textoDaCelula($valores['parentesco'] ?? null));
        if ($nomeResponsavel === '') {
            $erros[] = 'falta o nome do responsável';
        } elseif (mb_strlen($nomeResponsavel) > 150) {
            $erros[] = 'nome do responsável com mais de 150 caracteres';
        }
        if (!cpfValido($cpf)) $erros[] = 'CPF do responsável inválido';
        if (!telefoneValido($telefone)) $erros[] = 'telefone do responsável inválido (10 ou 11 dígitos, com DDD)';
        if ($email !== '' && (!emailValido($email) || mb_strlen($email) > 150)) $erros[] = 'e-mail do responsável inválido';
        if ($canal === null) {
            $erros[] = "\"avisar por\" desconhecido: \"{$textoCanal}\" (use WhatsApp, E-mail ou Ambos)";
        } elseif ($canal !== 'whatsapp' && $email === '') {
            $erros[] = 'para avisar por e-mail, informe o e-mail do responsável';
        }
        if ($erroParentesco !== null) $erros[] = mb_strtolower($erroParentesco);
        $responsavel = [
            'nome' => $nomeResponsavel,
            'cpf' => $cpf,
            'telefone' => $telefone,
            'email' => $email === '' ? null : mb_strtolower($email),
            'parentesco' => $parentesco,
            'canal' => $canal ?? 'whatsapp',
        ];
    }
    return [
        'nome' => $nome,
        'turma' => $turma,
        'nascimento' => $nascimento,
        'genero' => $genero,
        'responsavel' => $responsavel,
        'erros' => $erros,
        'avisos' => $avisos,
    ];
}

/**
 * A prévia completa: cada linha das duas abas conferida sozinha e contra
 * o que a escola já tem e as outras linhas do arquivo.
 *
 *   $abas: ['turmas' => [[numeroDaLinha, valoresPorChave], ...], 'alunos' => [...]]
 *   $escola: [
 *     'turmas'       => [chaveDeNome => ['id_sala' => int, 'nome_sala' => string, 'encerrada' => bool]],
 *     'alunos'       => [chaveDeNome . '|' . nascimento => true],
 *     'incompletos'  => [chaveDeNome . '|' . chaveCompactaDeTurma => id_aluno]  (sem data de nascimento)
 *     'por_turma'    => [chaveDeNome . '|' . chaveCompactaDeTurma => true]  (todos os alunos, para a linha sem data)
 *     'responsaveis' => [cpf => ['id_responsavel' => int, 'nome' => string, 'telefone' => string,
 *                                'email' => ?string, 'na_escola' => bool]],
 *     'telefones'    => [telefone => cpf],
 *     'emails'       => [email => cpf],
 *   ]
 *   Os responsáveis, telefones e e-mails são só os cadastros da escola
 *   (migração 018); 'na_escola' diz se o cadastro está vinculado a algum
 *   aluno (sem vínculo, é reaproveitado). O que existe em outra escola não
 *   entra aqui: a linha cadastra o responsável nesta escola.
 *
 * Cada linha sai com 'situacao': 'nova'/'novo' (vai ser cadastrada),
 * 'completar' (o aluno já existe na turma, sem data de nascimento - foi
 * cadastrado pela planilha de entradas e saídas: ganha a data, o gênero e
 * o responsável), 'existente' (já está na escola: fica de fora, não é
 * erro) ou 'erro'. A turma é achada também escrita de outro jeito ("1A" =
 * "1º A", chaveCompactaDeTurma).
 */
function montarPreviaDaImportacao(array $abas, array $escola): array {
    // Turmas da escola pela chave compacta (a primeira, se duas derem a mesma).
    $turmaDaEscolaPorCompacta = [];
    foreach ($escola['turmas'] as $chave => $turma) {
        $turmaDaEscolaPorCompacta[chaveCompactaDeTurma($turma['nome_sala'])] ??= $chave;
    }
    $chaveNaEscola = function (string $nome) use ($escola, $turmaDaEscolaPorCompacta): ?string {
        $chave = chaveDeNome($nome);
        if (isset($escola['turmas'][$chave])) return $chave;
        return $turmaDaEscolaPorCompacta[chaveCompactaDeTurma($nome)] ?? null;
    };

    $turmas = [];
    $turmasDoArquivo = []; // chave compacta => índice em $turmas
    foreach ($abas['turmas'] ?? [] as [$numero, $valores]) {
        $linha = conferirLinhaDeTurma($valores) + ['linha' => $numero];
        $compacta = chaveCompactaDeTurma($linha['nome']);
        if ($linha['nome'] !== '' && isset($turmasDoArquivo[$compacta])) {
            $linha['erros'][] = 'turma repetida na planilha (linha ' . $turmas[$turmasDoArquivo[$compacta]]['linha'] . ')';
        }
        $daEscola = $linha['nome'] !== '' ? $chaveNaEscola($linha['nome']) : null;
        if ($daEscola !== null && !isset($turmasDoArquivo[$compacta])) {
            // A turma que a escola já tem fica como está: o horário dela muda
            // em Escola > Turmas e horários, não pela planilha. Por isso a
            // linha dela não precisa do período nem do horário.
            $linha['erros'] = [];
            if ($escola['turmas'][$daEscola]['encerrada'] ?? false) {
                $linha['erros'][] = "a turma \"{$escola['turmas'][$daEscola]['nome_sala']}\" está encerrada: reabra-a em Escola › Turmas e horários antes de importar";
            }
        }
        if ($linha['erros'] !== []) {
            $linha['situacao'] = 'erro';
        } elseif ($daEscola !== null) {
            $linha['situacao'] = 'existente';
            $nomeNaEscola = $escola['turmas'][$daEscola]['nome_sala'];
            $linha['avisos'] = [$nomeNaEscola === $linha['nome']
                ? 'a escola já tem esta turma: ela fica como está'
                : "a escola já tem esta turma como \"{$nomeNaEscola}\": ela fica como está"];
        } else {
            $linha['situacao'] = 'nova';
        }
        if ($linha['nome'] !== '' && !isset($turmasDoArquivo[$compacta])) {
            $turmasDoArquivo[$compacta] = count($turmas);
        }
        $turmas[] = $linha;
    }

    $alunos = [];
    $alunosDoArquivo = [];       // chave nome|nascimento => linha
    $cpfsDoArquivo = [];         // cpf => ['linha' => n, 'nome' => ..., 'telefone' => ..., 'email' => ...]
    $telefonesDoArquivo = [];    // telefone => cpf
    $emailsDoArquivo = [];       // email => cpf
    $alunosCompletados = [];     // id_aluno => true (cada incompleto só uma vez)
    $nomeETurmaDoArquivo = [];   // nome|turma compacta => ['linha' => n, 'nascimento' => ?string]
    $escola['incompletos'] ??= [];
    $escola['por_turma'] ??= [];
    foreach ($abas['alunos'] ?? [] as [$numero, $valores]) {
        $linha = conferirLinhaDeAluno($valores) + ['linha' => $numero];
        if ($linha['turma'] !== '') {
            $daEscola = $chaveNaEscola($linha['turma']);
            $compactaDaLinha = chaveCompactaDeTurma($linha['turma']);
            if ($daEscola !== null) {
                $linha['turma'] = $escola['turmas'][$daEscola]['nome_sala'];
                if ($escola['turmas'][$daEscola]['encerrada'] ?? false) {
                    $linha['erros'][] = "a turma \"{$linha['turma']}\" está encerrada: reabra-a em Escola › Turmas e horários antes de importar";
                }
            } elseif (isset($turmasDoArquivo[$compactaDaLinha])) {
                $turmaDaAba = $turmas[$turmasDoArquivo[$compactaDaLinha]];
                $linha['turma'] = $turmaDaAba['nome'];
                if ($turmaDaAba['situacao'] === 'erro') {
                    $linha['erros'][] = "a turma \"{$turmaDaAba['nome']}\" tem erro na aba Turmas (linha {$turmaDaAba['linha']})";
                }
            } else {
                $linha['erros'][] = "a turma \"{$linha['turma']}\" não existe na escola nem na aba Turmas";
            }
        }
        $chaveAluno = chaveDeNome($linha['nome']) . '|' . $linha['nascimento'];
        $chaveNaTurma = chaveDeNome($linha['nome']) . '|' . chaveCompactaDeTurma($linha['turma']);
        $mesmoNomeNaTurma = $nomeETurmaDoArquivo[$chaveNaTurma] ?? null;
        if ($linha['nome'] !== '' && $linha['nascimento'] !== null && isset($alunosDoArquivo[$chaveAluno])) {
            $linha['erros'][] = 'aluno repetido na planilha (linha ' . $alunosDoArquivo[$chaveAluno] . ')';
        } elseif ($linha['nome'] !== '' && $linha['turma'] !== '' && $mesmoNomeNaTurma !== null
            && ($linha['nascimento'] === null || $mesmoNomeNaTurma['nascimento'] === null || $mesmoNomeNaTurma['nascimento'] === $linha['nascimento'])) {
            // Sem a data não dá para saber se são dois alunos: mesmo nome na mesma turma é repetido.
            $linha['erros'][] = 'aluno repetido na planilha (linha ' . $mesmoNomeNaTurma['linha'] . ')';
        }

        $responsavel = $linha['responsavel'];
        if ($responsavel !== null && $linha['erros'] === []) {
            $cpf = $responsavel['cpf'];
            $existente = $escola['responsaveis'][$cpf] ?? null;
            if (isset($cpfsDoArquivo[$cpf])) {
                // Irmãos: o mesmo responsável em mais de uma linha.
                $primeira = $cpfsDoArquivo[$cpf];
                $responsavel['situacao'] = 'mesmo';
                $linha['avisos'][] = "responsável da linha {$primeira['linha']}: só vincula a este aluno";
                if (chaveDeNome($primeira['nome']) !== chaveDeNome($responsavel['nome']) || $primeira['telefone'] !== $responsavel['telefone']) {
                    $linha['avisos'][] = 'o nome ou o telefone do responsável é diferente da primeira linha: vale o da primeira';
                }
            } elseif ($existente !== null && $existente['na_escola']) {
                $responsavel['situacao'] = 'vincular';
                $responsavel['id_responsavel'] = $existente['id_responsavel'];
                $linha['avisos'][] = "{$existente['nome']} já é responsável na escola: só vincula a este aluno";
            } else {
                $responsavel['situacao'] = $existente !== null ? 'reaproveitar' : 'novo';
                if ($existente !== null) $responsavel['id_responsavel'] = $existente['id_responsavel'];
                $donoTelefone = $escola['telefones'][$responsavel['telefone']] ?? $telefonesDoArquivo[$responsavel['telefone']] ?? null;
                if ($donoTelefone !== null && $donoTelefone !== $cpf) {
                    $linha['erros'][] = 'o telefone do responsável já é de outro responsável';
                }
                if ($responsavel['email'] !== null) {
                    $donoEmail = $escola['emails'][$responsavel['email']] ?? $emailsDoArquivo[$responsavel['email']] ?? null;
                    if ($donoEmail !== null && $donoEmail !== $cpf) {
                        $linha['erros'][] = 'o e-mail do responsável já é de outro responsável';
                    }
                }
            }
            $linha['responsavel'] = $responsavel;
        }

        $incompleto = $escola['incompletos'][$chaveNaTurma] ?? null;
        if ($linha['erros'] !== []) {
            $linha['situacao'] = 'erro';
        } elseif ($linha['nascimento'] !== null && isset($escola['alunos'][$chaveAluno])) {
            $linha['situacao'] = 'existente';
            $linha['avisos'] = ['a escola já tem um aluno com este nome e esta data de nascimento: o cadastro fica como está'];
        } elseif ($linha['nascimento'] === null && isset($escola['por_turma'][$chaveNaTurma])) {
            $linha['situacao'] = 'existente';
            $linha['avisos'] = [$incompleto !== null
                ? 'a escola já tem este aluno nesta turma, sem data de nascimento: para completar, preencha a data nesta linha'
                : 'a escola já tem um aluno com este nome nesta turma: o cadastro fica como está'];
        } elseif ($linha['nascimento'] !== null && $incompleto !== null && !isset($alunosCompletados[$incompleto])) {
            $linha['situacao'] = 'completar';
            $linha['id_aluno'] = $incompleto;
            $alunosCompletados[$incompleto] = true;
            $linha['avisos'] = ['o aluno já está cadastrado nesta turma sem data de nascimento: ganha a data e o gênero desta linha'];
            if ($responsavel !== null && !isset($cpfsDoArquivo[$responsavel['cpf']])) {
                $cpfsDoArquivo[$responsavel['cpf']] = ['linha' => $numero] + $responsavel;
                $telefonesDoArquivo[$responsavel['telefone']] = $responsavel['cpf'];
                if ($responsavel['email'] !== null) $emailsDoArquivo[$responsavel['email']] = $responsavel['cpf'];
            }
        } else {
            $linha['situacao'] = 'novo';
            // Só quem vai entrar "ocupa" o CPF, o telefone e o e-mail para as linhas de baixo.
            if ($responsavel !== null && !isset($cpfsDoArquivo[$responsavel['cpf']])) {
                $cpfsDoArquivo[$responsavel['cpf']] = ['linha' => $numero] + $responsavel;
                $telefonesDoArquivo[$responsavel['telefone']] = $responsavel['cpf'];
                if ($responsavel['email'] !== null) $emailsDoArquivo[$responsavel['email']] = $responsavel['cpf'];
            }
        }
        if ($linha['nome'] !== '' && $linha['nascimento'] !== null && !isset($alunosDoArquivo[$chaveAluno])) {
            $alunosDoArquivo[$chaveAluno] = $numero;
        }
        if ($linha['nome'] !== '' && $linha['turma'] !== '' && $mesmoNomeNaTurma === null) {
            $nomeETurmaDoArquivo[$chaveNaTurma] = ['linha' => $numero, 'nascimento' => $linha['nascimento']];
        }
        $alunos[] = $linha;
    }

    $conta = fn(array $linhas, string $situacao) => count(array_filter($linhas, fn($l) => $l['situacao'] === $situacao));
    $responsaveis = array_filter(array_column(array_filter($alunos, fn($l) => in_array($l['situacao'], ['novo', 'completar'], true)), 'responsavel'));
    return [
        'turmas' => $turmas,
        'alunos' => $alunos,
        'resumo' => [
            'turmas_novas' => $conta($turmas, 'nova'),
            'turmas_existentes' => $conta($turmas, 'existente'),
            'turmas_com_erro' => $conta($turmas, 'erro'),
            'alunos_novos' => $conta($alunos, 'novo'),
            'alunos_completados' => $conta($alunos, 'completar'),
            'alunos_existentes' => $conta($alunos, 'existente'),
            'alunos_com_erro' => $conta($alunos, 'erro'),
            'responsaveis_novos' => count(array_filter($responsaveis, fn($r) => in_array($r['situacao'], ['novo', 'reaproveitar'], true))),
            'responsaveis_vinculados' => count(array_filter($responsaveis, fn($r) => in_array($r['situacao'], ['vincular', 'mesmo'], true))),
        ],
    ];
}

/**
 * A frase do fim da importação, com plural e concordância:
 * "Importação concluída: 2 turmas, 3 alunos e 1 responsável cadastrados."
 * Só turmas: "1 turma cadastrada". Só alunos: "1 aluno cadastrado".
 */
function mensagemDaImportacao(int $turmas, int $alunos, int $responsaveis, int $completados = 0): string {
    $frases = [];
    $partes = [];
    if ($turmas > 0) $partes[] = $turmas . ($turmas === 1 ? ' turma' : ' turmas');
    if ($alunos > 0) $partes[] = $alunos . ($alunos === 1 ? ' aluno' : ' alunos');
    if ($responsaveis > 0) $partes[] = $responsaveis . ($responsaveis === 1 ? ' responsável' : ' responsáveis');
    if ($partes !== []) {
        $ultima = array_pop($partes);
        $lista = $partes === [] ? $ultima : implode(', ', $partes) . ' e ' . $ultima;
        $soTurmas = $alunos === 0 && $responsaveis === 0;
        $umaCoisaSo = $turmas + $alunos + $responsaveis === 1;
        $frases[] = "$lista cadastrad" . ($soTurmas ? 'a' : 'o') . ($umaCoisaSo ? '' : 's');
    }
    if ($completados > 0) {
        $frases[] = $completados . ($completados === 1 ? ' aluno completado' : ' alunos completados') . ' (data de nascimento e gênero)';
    }
    if ($frases === []) {
        return 'Importação concluída: nada novo foi cadastrado.';
    }
    return 'Importação concluída: ' . implode('; ', $frases) . '.';
}

/**
 * Quantas linhas (de todas as abas da prévia) têm erro. Com qualquer uma,
 * a importação inteira fica bloqueada: a prévia mostra os erros e a
 * confirmação recusa sem gravar nada - a coordenação corrige a planilha e
 * envia de novo. Função pura.
 */
function linhasComErroNaPrevia(array $previa): int {
    $erros = 0;
    foreach (['turmas', 'alunos', 'linhas'] as $aba) {
        foreach ($previa[$aba] ?? [] as $linha) {
            if (($linha['situacao'] ?? '') === 'erro') {
                $erros++;
            }
        }
    }
    return $erros;
}

/** A frase da recusa quando a planilha tem linha com erro; null quando pode importar. Função pura. */
function importacaoBloqueada(array $previa): ?string {
    $erros = linhasComErroNaPrevia($previa);
    if ($erros === 0) {
        return null;
    }
    return 'A planilha tem ' . $erros . ($erros === 1 ? ' linha com erro' : ' linhas com erro')
        . '. Corrija e envie de novo: nada foi importado.';
}
