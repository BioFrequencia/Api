<?php
/**
 * Testes unitários puros (sem banco, sem rede) dos helpers da API.
 * Não usa nenhum framework de propósito - são poucos testes, um script
 * simples com asserts é suficiente e roda em qualquer PHP sem depender
 * de Composer dev-dependencies.
 *
 * Rodar: php tests/helpers_test.php
 */

require_once __DIR__ . '/../helpers/resposta.php';
require_once __DIR__ . '/../helpers/validacao.php';
require_once __DIR__ . '/../helpers/validacaoResponsavel.php';
require_once __DIR__ . '/../helpers/biometriaFacial.php';
require_once __DIR__ . '/../helpers/corsRegras.php';
require_once __DIR__ . '/../helpers/notificacao.php';
require_once __DIR__ . '/../helpers/escalonamento.php';
require_once __DIR__ . '/../helpers/dispositivo.php';
require_once __DIR__ . '/../helpers/registroEvento.php';
require_once __DIR__ . '/../helpers/criptografia.php';
require_once __DIR__ . '/../helpers/conta.php';
require_once __DIR__ . '/../helpers/calendario.php';
require_once __DIR__ . '/../helpers/configuracaoEscola.php';
require_once __DIR__ . '/../helpers/indicadores.php';
require_once __DIR__ . '/../helpers/catalogoEscolas.php';
require_once __DIR__ . '/../helpers/avisos.php';
require_once __DIR__ . '/../helpers/equipe.php';
require_once __DIR__ . '/../helpers/emailConta.php';
require_once __DIR__ . '/../helpers/senha.php';
require_once __DIR__ . '/../helpers/tentativas.php';
require_once __DIR__ . '/../helpers/importacao.php';
require_once __DIR__ . '/../helpers/importacaoOcorrencias.php';
require_once __DIR__ . '/../helpers/mensagemManual.php';
require_once __DIR__ . '/../helpers/cancelamento.php';
require_once __DIR__ . '/../helpers/contatoEscola.php';
require_once __DIR__ . '/../helpers/diagnosticoEnvio.php';
require_once __DIR__ . '/../helpers/whatsappWebhook.php';
require_once __DIR__ . '/../helpers/testeEnvio.php';
require_once __DIR__ . '/../helpers/resumoPeriodico.php';
require_once __DIR__ . '/../helpers/anoLetivo.php';
require_once __DIR__ . '/../helpers/migracoes.php';
require_once __DIR__ . '/../helpers/contatoComercial.php';
require_once __DIR__ . '/../helpers/plano.php';
require_once __DIR__ . '/../helpers/asaas.php';
require_once __DIR__ . '/../helpers/assinatura.php';
require_once __DIR__ . '/../helpers/acesso.php';
require_once __DIR__ . '/../helpers/familia.php';
require_once __DIR__ . '/../helpers/assistenteIa.php';
require_once __DIR__ . '/../helpers/registroOffline.php';
require_once __DIR__ . '/../helpers/documentosLegais.php';
require_once __DIR__ . '/../helpers/descadastroEmail.php';
require_once __DIR__ . '/../helpers/consentimentoBiometria.php';
require_once __DIR__ . '/../helpers/lgpd.php';

$totalTestes = 0;
$falhas = [];

function afirmar(string $descricao, bool $condicao): void {
    global $totalTestes, $falhas;
    $totalTestes++;
    if (!$condicao) {
        $falhas[] = $descricao;
    }
}

// ---------- campoPreenchido ----------
afirmar('campoPreenchido: string normal', campoPreenchido('João') === true);
afirmar('campoPreenchido: string vazia', campoPreenchido('') === false);
afirmar('campoPreenchido: só espaços', campoPreenchido('   ') === false);
afirmar('campoPreenchido: null', campoPreenchido(null) === false);
afirmar('campoPreenchido: número (não é string)', campoPreenchido(123) === false);

// ---------- emailValido ----------
afirmar('emailValido: email correto', emailValido('a@b.com') === true);
afirmar('emailValido: sem @', emailValido('a.com') === false);
afirmar('emailValido: vazio', emailValido('') === false);
afirmar('emailValido: null', emailValido(null) === false);
afirmar('emailValido: com espaço nas pontas', emailValido('  a@b.com  ') === true);

// ---------- senha forte (8+, maiúscula, minúscula, número e especial) ----------
afirmar('senhaForte: cumpre tudo', senhaForte('Senha@123') === true);
afirmar('senhaForte: acentos contam como letras', senhaForte('Ação#2026') === true);
afirmar('senhaForte: só minúsculas e números (a regra antiga aceitava)', senhaForte('senha123') === false);
afirmar('senhaForte: vazia', senhaForte('') === false);
afirmar('requisitos: curta lista tudo o que falta', requisitosSenhaPendentes('abc') === [
    'pelo menos 8 caracteres', 'uma letra maiúscula', 'um número', 'um caractere especial (ex.: ! @ # $ %)']);
afirmar('requisitos: espaço não conta como caractere especial', requisitosSenhaPendentes('Senha 1234') === ['um caractere especial (ex.: ! @ # $ %)']);
afirmar('requisitos: sem minúscula', requisitosSenhaPendentes('SENHA@123') === ['uma letra minúscula']);
afirmar('requisitos: mais de 128 caracteres', requisitosSenhaPendentes('Aa1!' . str_repeat('x', 125)) === ['no máximo 128 caracteres']);
afirmar('requisitos: exatamente 8 é aceito', requisitosSenhaPendentes('Abcde1!x') === []);
afirmar('mensagem com dois itens', mensagemRequisitosSenha(['uma letra maiúscula', 'um número']) === 'A senha precisa ter uma letra maiúscula e um número.');
afirmar('mensagem com três itens', mensagemRequisitosSenha(['pelo menos 8 caracteres', 'uma letra maiúscula', 'um número'])
    === 'A senha precisa ter pelo menos 8 caracteres, uma letra maiúscula e um número.');
afirmar('mensagem com um item', mensagemRequisitosSenha(['um número']) === 'A senha precisa ter um número.');

// ---------- inteiroValido ----------
afirmar('inteiroValido: inteiro positivo', inteiroValido(5) === true);
afirmar('inteiroValido: string numérica', inteiroValido('5') === true);
afirmar('inteiroValido: zero é inválido (ids começam em 1)', inteiroValido(0) === false);
afirmar('inteiroValido: negativo', inteiroValido(-3) === false);
afirmar('inteiroValido: decimal', inteiroValido(1.5) === false);
afirmar('inteiroValido: texto não numérico', inteiroValido('abc') === false);
afirmar('inteiroValido: null', inteiroValido(null) === false);

// ---------- dataNascimentoValida ----------
afirmar('dataNascimentoValida: data válida no passado', dataNascimentoValida('2012-05-10') === true);
afirmar('dataNascimentoValida: data futura', dataNascimentoValida(date('Y-m-d', strtotime('+1 day'))) === false);
afirmar('dataNascimentoValida: 30 de fevereiro (não existe)', dataNascimentoValida('2024-02-30') === false);
afirmar('dataNascimentoValida: formato errado', dataNascimentoValida('10/05/2012') === false);
afirmar('dataNascimentoValida: idade implausível (>120 anos)', dataNascimentoValida('1800-01-01') === false);
afirmar('dataNascimentoValida: vazia', dataNascimentoValida('') === false);
afirmar('dataNascimentoValida: hoje é válido (recém-nascido)', dataNascimentoValida(date('Y-m-d')) === true);

// ---------- calendário escolar (helpers/calendario.php) ----------
afirmar('Páscoa de 2024, 2025, 2026 e 2027', domingoDePascoa(2024) === '2024-03-31' && domingoDePascoa(2025) === '2025-04-20'
    && domingoDePascoa(2026) === '2026-04-05' && domingoDePascoa(2027) === '2027-03-28');
$feriados2026 = feriadosDoAno(2026);
afirmar('2026: Carnaval na segunda e na terça (16 e 17/02)', ($feriados2026['2026-02-16'] ?? '') === 'Carnaval' && ($feriados2026['2026-02-17'] ?? '') === 'Carnaval');
afirmar('2026: Sexta-feira Santa (03/04) e Corpus Christi (04/06)', isset($feriados2026['2026-04-03']) && ($feriados2026['2026-06-04'] ?? '') === 'Corpus Christi');
afirmar('2026: 9 de julho, feriado de São Paulo', isset($feriados2026['2026-07-09']));
afirmar('2026: Finados (02/11) e Consciência Negra (20/11)', isset($feriados2026['2026-11-02'], $feriados2026['2026-11-20']));
afirmar('Consciência Negra só é feriado nacional desde 2024', !isset(feriadosDoAno(2023)['2023-11-20']));
afirmar('terça-feira comum é dia letivo', situacaoDoDia('2026-11-03') === ['letivo' => true, 'motivo' => null]);
afirmar('sábado não é dia letivo', situacaoDoDia('2026-10-31') === ['letivo' => false, 'motivo' => 'sábado']);
afirmar('domingo não é dia letivo', situacaoDoDia('2026-11-01')['motivo'] === 'domingo');
afirmar('feriado não é dia letivo, com o nome no motivo', situacaoDoDia('2026-11-02') === ['letivo' => false, 'motivo' => 'feriado de Finados']);
$calendarioEscola = [
    ['data_inicio' => '2026-07-13', 'data_fim' => '2026-07-24', 'tipo' => 'sem_aula', 'descricao' => 'Férias de julho'],
    ['data_inicio' => '2026-10-31', 'data_fim' => '2026-10-31', 'tipo' => 'aula_extra', 'descricao' => 'Sábado letivo'],
];
afirmar('período sem aula da escola (férias)', situacaoDoDia('2026-07-15', $calendarioEscola) === ['letivo' => false, 'motivo' => 'Férias de julho']);
afirmar('sábado letivo da escola vale mais que o fim de semana', situacaoDoDia('2026-10-31', $calendarioEscola)['letivo'] === true);
afirmar('diasLetivosEntre: 26/10 a 01/11/2026 = 5 dias (fim de semana fora)', count(diasLetivosEntre('2026-10-26', '2026-11-01')) === 5);
afirmar('diasLetivosEntre: 01 a 06/11/2026 sem o domingo e Finados', diasLetivosEntre('2026-11-01', '2026-11-06') === ['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06']);
afirmar('horário padrão do Matutino', horarioDaTurma('Matutino') === ['inicio' => '07:00', 'fim' => '12:20']);
afirmar('horário próprio da turma vale mais que o padrão', horarioDaTurma('Matutino', '07:30', '12:50') === ['inicio' => '07:30', 'fim' => '12:50']);
afirmar('turma sem período conhecido usa o dia escolar inteiro', horarioDaTurma(null) === ['inicio' => '07:00', 'fim' => '23:00']);
afirmar('horaValida: 07:05 sim; 7:05 e 24:00 não', horaValida('07:05') && !horaValida('7:05') && !horaValida('24:00'));

$letivo = ['letivo' => true, 'motivo' => null];
$manha = ['inicio' => '07:00', 'fim' => '12:20'];
$conferir = fn(string $tipo, string $data, string $hora, ?array $dia = null) => conferirHorarioDoRegistro($tipo, $data, $hora, $dia ?? $letivo, $manha, 10, '1A');
afirmar('entrada atrasada às 07:30 na turma da manhã: pode', $conferir('atraso', '2026-11-03', '07:30') === null);
afirmar('entrada atrasada às 17:00 de aluno da manhã: recusada (caso de produção)', str_contains((string) $conferir('atraso', '2026-11-03', '17:00'), 'das 07:00 às 12:20'));
afirmar('chegada às 07:10 está dentro da tolerância de 10 min: não é atraso', str_contains((string) $conferir('atraso', '2026-11-03', '07:10'), 'tolerância'));
afirmar('chegada às 07:11 já é entrada atrasada', $conferir('atraso', '2026-11-03', '07:11') === null);
afirmar('entrada antes do início da aula: recusada', $conferir('atraso', '2026-11-03', '06:50') !== null);
afirmar('entrada atrasada num sábado: recusada', str_contains((string) $conferir('atraso', '2026-10-31', '08:00', situacaoDoDia('2026-10-31')), 'sábado'));
afirmar('entrada atrasada num feriado: recusada', str_contains((string) $conferir('atraso', '2026-11-02', '08:00', situacaoDoDia('2026-11-02')), 'Finados'));
afirmar('saída antecipada às 10:00: pode', $conferir('saida', '2026-11-03', '10:00') === null);
afirmar('saída logo depois do início também pode (tolerância é só da entrada)', $conferir('saida', '2026-11-03', '07:05') === null);
afirmar('saída no horário do fim da aula não é antecipada: recusada', $conferir('saida', '2026-11-03', '12:20') !== null);
afirmar('presença às 07:05 (tolerância): no horário', situacaoDaEntrada('07:05', $letivo, $manha, 10) === 'no_horario');
afirmar('presença às 07:25: entrada atrasada', situacaoDaEntrada('07:25', $letivo, $manha, 10) === 'atrasada');
afirmar('presença às 13:00 de aluno da manhã: fora do horário (não vira atraso)', situacaoDaEntrada('13:00', $letivo, $manha, 10) === 'fora_do_horario');
afirmar('presença num domingo: sem aula', situacaoDaEntrada('08:00', situacaoDoDia('2026-11-01'), $manha, 10) === 'sem_aula');

// ---------- indicadores (helpers/indicadores.php) ----------
afirmar('taxa: 4 dias com atraso em 18 dias de aula = 22,2%', taxaPercentual(4, 18) === 22.2);
afirmar('taxa sem nenhum dia de aula é null (nunca 0% ou 100% inventados)', taxaPercentual(0, 0) === null);
afirmar('taxa nunca passa de 100%', taxaPercentual(5, 3) === 100.0);
afirmar('pontualidade: 2 atrasos em 40 dias-aluno = 95%', pontualidadePercentual(2, 40) === 95.0);
afirmar('pontualidade sem dia de aula é null', pontualidadePercentual(0, 0) === null);
$padrao = CONFIGURACAO_PADRAO;
afirmar('classificar: 3 atrasos em 15 dias (20%) = média (avisa o responsável)', classificarTaxa(20.0, 3, $padrao) === 'media');
afirmar('classificar: 6 em 15 dias (40%) = alta', classificarTaxa(40.0, 6, $padrao) === 'alta');
afirmar('classificar: 2 em 18 dias (11%) = baixa (perto do limite)', classificarTaxa(11.1, 2, $padrao) === 'baixa');
afirmar('classificar: 1 atraso em 2 dias (50%) não é alerta (mínimo de ocorrências)', classificarTaxa(50.0, 1, $padrao) === null);
afirmar('classificar: 2 atrasos a 50% ficam em baixa (mínimo de 3 para avisar)', classificarTaxa(50.0, 2, $padrao) === 'baixa');
afirmar('classificar: com o limite da escola em 30%, 25% é só baixa', classificarTaxa(25.0, 4, ['limite_alerta_percentual' => 30] + $padrao) === 'baixa');
afirmar('situação do aluno: a pior entre atrasos e saídas', situacaoDoAluno('baixa', 'alta', 10) === 'Crítico' && situacaoDoAluno(null, 'media', 10) === 'Acima do limite');
afirmar('situação sem ocorrência: Regular; sem dia de aula: Sem dias de aula', situacaoDoAluno(null, null, 5) === 'Regular' && situacaoDoAluno(null, null, 0) === 'Sem dias de aula');
afirmar('dias de aula do aluno contam desde o cadastro', diasDeAulaDoAluno(['2026-11-03', '2026-11-04', '2026-11-05'], '2026-11-04') === 2);
afirmar('aluno sem data de cadastro (antigo) conta o período todo', diasDeAulaDoAluno(['2026-11-03', '2026-11-04'], null) === 2);
afirmar('registro de um dia de aula antes do cadastro: os dias contam desde ele (taxa nunca passa de 100%)',
    diasDeAulaDoAluno(['2026-11-03', '2026-11-04', '2026-11-05'], '2026-11-05', ['2026-11-04']) === 2);
afirmar('registro antigo num domingo não estica os dias de aula do aluno',
    diasDeAulaDoAluno(['2026-11-03', '2026-11-04'], '2026-11-04', ['2026-11-01']) === 1);
afirmar('aluno cadastrado num sábado com registros da semana: os dias de aula da semana contam',
    diasDeAulaDoAluno(['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'], '2026-11-07', ['2026-11-06', '2026-11-04']) === 3);
$resumoComRegistroAntigo = resumoDoPeriodo(
    [['id_aluno' => 3, 'cadastrado_em' => '2026-11-06']],
    ['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'],
    [3 => ['2026-11-04']],
    []
);
afirmar('resumo: entrada atrasada antes do cadastro conta com os dias de aula desde ela (3 dias, não 1)',
    $resumoComRegistroAntigo['aluno_dias'] === 3 && $resumoComRegistroAntigo['atrasos'] === 1);
$resumo = resumoDoPeriodo(
    [['id_aluno' => 1, 'cadastrado_em' => null], ['id_aluno' => 2, 'cadastrado_em' => '2026-11-05']],
    ['2026-11-03', '2026-11-04', '2026-11-05', '2026-11-06'],
    // 01/11/2026 é domingo: o registro antigo desse dia não conta.
    [1 => ['2026-11-03', '2026-11-01'], 2 => ['2026-11-06']],
    [1 => ['2026-11-04']]
);
afirmar('resumo: dias-aluno somam o cadastro de cada um (4 + 2)', $resumo['aluno_dias'] === 6);
afirmar('resumo: atraso num domingo (registro antigo) não conta', $resumo['atrasos'] === 2);
afirmar('resumo: pontualidade = 100% - 2/6', $resumo['pontualidade'] === 66.7);
afirmar('resumo: saídas só em dia letivo', $resumo['saidas'] === 1);
afirmar('resumo sem alunos: pontualidade null (não 100%)', resumoDoPeriodo([], ['2026-11-03'], [], [])['pontualidade'] === null);
afirmar('numeroBr: vírgula decimal e inteiro sem ",0"', numeroBr(22.5) === '22,5' && numeroBr(20.0) === '20');

// ---------- configuração da escola (helpers/configuracaoEscola.php) ----------
afirmar('escola sem configuração gravada usa o padrão', normalizarConfiguracao(null) === CONFIGURACAO_PADRAO);
$doBanco = normalizarConfiguracao(['tolerancia_minutos' => '15', 'aviso_automatico' => 'f']);
afirmar('configuração do banco: número e booleano com os tipos certos', $doBanco['tolerancia_minutos'] === 15 && $doBanco['aviso_automatico'] === false);
[$nova, $erroConfig] = lerConfiguracao(['limite_alerta_percentual' => 25, 'aviso_cada_registro' => true], CONFIGURACAO_PADRAO);
afirmar('alteração parcial: só muda o que veio', $erroConfig === null && $nova['limite_alerta_percentual'] === 25
    && $nova['aviso_cada_registro'] === true && $nova['tolerancia_minutos'] === 10);
afirmar('tolerância acima de 60 minutos: recusada', lerConfiguracao(['tolerancia_minutos' => 90], CONFIGURACAO_PADRAO)[1] !== null);
afirmar('limite de 0%: recusado', lerConfiguracao(['limite_alerta_percentual' => 0], CONFIGURACAO_PADRAO)[1] !== null);
afirmar('booleano em texto: recusado', lerConfiguracao(['aviso_automatico' => 'sim'], CONFIGURACAO_PADRAO)[1] !== null);
afirmar('número decimal: recusado', lerConfiguracao(['janela_alerta_dias' => 30.5], CONFIGURACAO_PADRAO)[1] !== null);
$porTipo = normalizarConfiguracao(['aviso_cada_registro' => 't', 'aviso_automatico' => 'f', 'aviso_entrada_atrasada' => 't',
    'aviso_saida_antecipada' => 'f', 'aviso_limite_atrasos' => 't', 'aviso_limite_saidas' => 'f']);
afirmar('avisos por tipo vindos do banco; as chaves antigas saem deles', $porTipo['aviso_entrada_atrasada'] === true
    && $porTipo['aviso_saida_antecipada'] === false && $porTipo['aviso_limite_atrasos'] === true && $porTipo['aviso_limite_saidas'] === false
    && $porTipo['aviso_cada_registro'] === true && $porTipo['aviso_automatico'] === true);
$semTipos = normalizarConfiguracao(['aviso_cada_registro' => 't', 'aviso_automatico' => 'f']);
afirmar('banco sem a migração 011: os tipos vêm das chaves antigas', $semTipos['aviso_entrada_atrasada'] === true
    && $semTipos['aviso_saida_antecipada'] === true && $semTipos['aviso_limite_atrasos'] === false && $semTipos['aviso_limite_saidas'] === false);
afirmar('escola nova: aviso a cada entrada atrasada e a cada saída antecipada já vem ligado',
    CONFIGURACAO_PADRAO['aviso_entrada_atrasada'] === true && CONFIGURACAO_PADRAO['aviso_saida_antecipada'] === true);
afirmar('escola nova: resumo semanal às famílias', CONFIGURACAO_PADRAO['resumo_periodico'] === 'semanal');
[$mensal] = lerConfiguracao(['resumo_periodico' => 'mensal'], CONFIGURACAO_PADRAO);
afirmar('resumo mensal aceito', $mensal['resumo_periodico'] === 'mensal');
afirmar('resumo com frequência estranha: recusado', lerConfiguracao(['resumo_periodico' => 'diario'], CONFIGURACAO_PADRAO)[1] !== null);
afirmar('resumo vindo do banco com valor estranho: fica o padrão',
    normalizarConfiguracao(['resumo_periodico' => 'anual'])['resumo_periodico'] === 'semanal'
    && normalizarConfiguracao(['resumo_periodico' => 'desligado'])['resumo_periodico'] === 'desligado');
$avisosPorRegistroDesligados = array_merge(CONFIGURACAO_PADRAO, ['aviso_entrada_atrasada' => false, 'aviso_saida_antecipada' => false, 'aviso_cada_registro' => false]);
[$soEntrada] = lerConfiguracao(['aviso_entrada_atrasada' => true], $avisosPorRegistroDesligados);
afirmar('liga só o aviso de entrada atrasada', $soEntrada['aviso_entrada_atrasada'] === true && $soEntrada['aviso_saida_antecipada'] === false
    && $soEntrada['aviso_cada_registro'] === true);
[$programaAntigo] = lerConfiguracao(['tolerancia_minutos' => 12, 'aviso_cada_registro' => true, 'aviso_automatico' => true], $soEntrada);
afirmar('programa antigo salvando sem mudar as chaves antigas não desfaz a escolha por tipo', $programaAntigo['tolerancia_minutos'] === 12
    && $programaAntigo['aviso_entrada_atrasada'] === true && $programaAntigo['aviso_saida_antecipada'] === false);
[$antigoDesliga] = lerConfiguracao(['aviso_cada_registro' => false], $soEntrada);
afirmar('programa antigo desligando "a cada registro" desliga os dois tipos', $antigoDesliga['aviso_entrada_atrasada'] === false
    && $antigoDesliga['aviso_saida_antecipada'] === false && $antigoDesliga['aviso_cada_registro'] === false);
afirmar('tipo de aviso em texto: recusado', lerConfiguracao(['aviso_limite_saidas' => 'nao'], CONFIGURACAO_PADRAO)[1] !== null);

// ---------- catálogo de escolas (helpers/catalogoEscolas.php) ----------
afirmar('nome de exibição: escola estadual ganha "E.E."', nomeDeExibicaoEscola('FLEURIDES CAVALLINI MENECHINO PROFA', 8) === 'E.E. Fleurides Cavallini Menechino Profa.');
afirmar('nome de exibição: "EE" da planilha vira "E.E." uma vez só', nomeDeExibicaoEscola('EE MARIA NILDE MASCELLANI', 8) === 'E.E. Maria Nilde Mascellani');
afirmar('nome de exibição: preposição minúscula, número e romano mantidos',
    nomeDeExibicaoEscola('9 DE JULHO', 8) === 'E.E. 9 de Julho' && nomeDeExibicaoEscola('DOM PEDRO II', 8) === 'E.E. Dom Pedro II');
afirmar('nome de exibição: outros tipos sem prefixo, siglas mantidas', nomeDeExibicaoEscola('CEL JTO A EE HELEN KELLER', 6) === 'CEL Jto a EE Helen Keller');
afirmar('busca sem acento e sem pontuação', normalizarTextoBusca(' São  Bernardo-do Campo ') === 'SAO BERNARDO DO CAMPO');
afirmar('mesma escola com prefixos diferentes tem a mesma chave', chaveNomeEscola('E.E. Maria Nilde Mascellani') === chaveNomeEscola('EE MARIA NILDE MASCELLANI'));
$catalogo = lerCatalogoCsv(ARQUIVO_CATALOGO_ESCOLAS);
afirmar('catálogo da SEDUC: 5.795 escolas com código CIE único', count($catalogo) === 5795
    && count(array_unique(array_column($catalogo, 'codigo_cie'))) === 5795);
afirmar('catálogo: CEP com 8 dígitos (zero à esquerda mantido)', count(array_filter($catalogo, fn($e) => $e['cep'] !== null && !preg_match('/^\d{8}$/', $e['cep']))) === 0);
afirmar('nome de exibição de escola privada: sem "E.E.", siglas e acentos mantidos',
    nomeDeExibicaoEscola('CEI SÃO JOSÉ II', 40) === 'CEI São José II' && nomeDeExibicaoEscola('COLÉGIO DOM PEDRO I', 0) === 'Colégio Dom Pedro I');
afirmar('busca no SQL: cada acento vira a mesma letra de normalizarTextoBusca()',
    mb_strlen(ACENTOS_BUSCA) === strlen(SEM_ACENTOS_BUSCA)
    && normalizarTextoBusca(implode(' ', mb_str_split(ACENTOS_BUSCA))) === implode(' ', str_split(SEM_ACENTOS_BUSCA)));
afirmar('busca no SQL: coluna em maiúsculas e sem acento', colunaSemAcento('e.bairro') === "translate(upper(e.bairro), '" . ACENTOS_BUSCA . "', '" . SEM_ACENTOS_BUSCA . "')");

// Migração 021: escolas privadas da cidade de São Paulo (MIEST da SEDUC).
$sqlPrivadas = (string) file_get_contents(__DIR__ . '/../database/migrations/021_escolas_privadas_sp.sql');
$colunasPrivadas = ['codigo_cie', 'codigo_inep', 'nome_escola', 'nome_oficial', 'diretoria_ensino', 'distrito', 'tipo_escola',
    'endereco', 'numero', 'complemento', 'bairro', 'cep', 'zona', 'latitude', 'longitude'];
$privadas = [];
foreach (preg_split('/\R/', $sqlPrivadas) as $linhaSql) {
    if (preg_match('/^\((.*)\),?$/', $linhaSql, $tupla)) {
        $valores = array_map(fn($v) => $v === 'NULL' ? null : $v, str_getcsv($tupla[1], ',', "'", ''));
        $privadas[] = count($valores) === count($colunasPrivadas) ? array_combine($colunasPrivadas, array_map('trim', $valores)) : [];
    }
}
afirmar('migração 021: 4.411 escolas privadas, com CIE e INEP únicos', count($privadas) === 4411
    && count(array_filter($privadas, fn($e) => $e === [])) === 0
    && count(array_unique(array_column($privadas, 'codigo_cie'))) === 4411 && count(array_unique(array_column($privadas, 'codigo_inep'))) === 4411);
afirmar('migração 021: INEP de SP é 35 + o código CIE, como nas estaduais',
    count(array_filter($privadas, fn($e) => $e['codigo_inep'] !== sprintf('35%06d', (int) $e['codigo_cie']))) === 0);
afirmar('migração 021: nenhum código já usado por uma estadual do catálogo',
    array_intersect(array_column($privadas, 'codigo_cie'), array_column($catalogo, 'codigo_cie')) === []);
afirmar('migração 021: nome oficial em maiúsculas e nome de exibição gerado por nomeDeExibicaoEscola()',
    count(array_filter($privadas, fn($e) => $e['nome_oficial'] !== mb_strtoupper($e['nome_oficial'])
        || $e['nome_escola'] !== nomeDeExibicaoEscola($e['nome_oficial'], $e['tipo_escola'] === null ? null : (int) $e['tipo_escola']))) === 0);
afirmar('migração 021: toda escola com diretoria de ensino, e CEP com 8 dígitos',
    count(array_filter($privadas, fn($e) => $e['diretoria_ensino'] === null || ($e['cep'] !== null && !preg_match('/^\d{8}$/', $e['cep'])))) === 0);
$sqlPrivadasSemComentarios = (string) preg_replace('/--[^\n]*/', '', $sqlPrivadas);
afirmar('migração 021: rede PRIVADA e município SAO PAULO (IBGE 3550308), na escola nova e na vinculada',
    substr_count($sqlPrivadas, 'INSERT INTO tb_escola') === 1
    && str_contains($sqlPrivadas, "'PRIVADA', p.diretoria_ensino, 'SAO PAULO', 3550308")
    && str_contains($sqlPrivadas, "rede = 'PRIVADA',") && str_contains($sqlPrivadas, "municipio = 'SAO PAULO', codigo_ibge = 3550308"));
afirmar('migração 021: pula a escola cujo CIE ou INEP já existe, e não apaga nada',
    str_contains($sqlPrivadas, "WHERE NOT EXISTS (SELECT 1 FROM tb_escola e WHERE e.codigo_cie = p.codigo_cie)\n  AND NOT EXISTS (SELECT 1 FROM tb_escola e WHERE e.codigo_inep = p.codigo_inep);")
    && !preg_match('/^\s*DELETE\b/mi', $sqlPrivadasSemComentarios) && problemaNaMigracaoAutomatica($sqlPrivadas) === null);
afirmar('migração 021: só atualiza escola cadastrada à mão (sem CIE nem INEP), pela chave do nome de chaveNomeEscola()',
    preg_match_all('/^\s*UPDATE\b/mi', $sqlPrivadasSemComentarios) === 1
    && str_contains($sqlPrivadas, "WHERE e.codigo_cie IS NULL AND e.codigo_inep IS NULL")
    && str_contains($sqlPrivadas, "WHERE e.id_escola = v.id_escola AND e.codigo_cie IS NULL;")
    && str_contains($sqlPrivadas, colunaSemAcento('p.nome_oficial')) && str_contains($sqlPrivadas, colunaSemAcento('e.nome_escola'))
    && substr_count($sqlPrivadas, "'[^A-Z0-9]+', ' ', 'g')),\n                          '^(E E|EE|ESCOLA ESTADUAL) ', '')") === 2);

// ---------- avisos aos responsáveis (helpers/avisos.php) ----------
$contatos = ['telefone_responsavel' => '11999990001', 'email_responsavel' => 'mae@exemplo.test'];
afirmar('canal preferido WhatsApp', canaisDoResponsavel($contatos + ['canal_preferido' => 'whatsapp']) === ['whatsapp']);
afirmar('canal "ambos"', canaisDoResponsavel($contatos + ['canal_preferido' => 'ambos']) === ['whatsapp', 'email']);
afirmar('prefere e-mail mas não tem e-mail: vai pelo WhatsApp', canaisDoResponsavel(['telefone_responsavel' => '11999990001', 'email_responsavel' => null, 'canal_preferido' => 'email']) === ['whatsapp']);
afirmar('sem telefone válido nem e-mail: nenhum canal', canaisDoResponsavel(['telefone_responsavel' => '123', 'email_responsavel' => '', 'canal_preferido' => 'whatsapp']) === []);
afirmar('mensagem de limite: números que a família entende',
    str_contains(mensagemAvisoLimite('E.E. Teste', 'Ana', 'atrasos', 4, 18, 22.2, 30), '4 entradas atrasadas em 18 dias de aula nos últimos 30 dias (22,2%)'));
afirmar('mensagem de limite no singular', str_contains(mensagemAvisoLimite('E.E. Teste', 'Ana', 'saidas', 1, 5, 20.0, 30), '1 saída antecipada'));
$mensagemRegistro = mensagemAvisoRegistro('E.E. Teste', 'Ana', 'saida', '2026-11-03', '10:15', 'Consulta', 'Maria (mãe)');
afirmar('mensagem do registro: data, hora, motivo e quem buscou', str_contains($mensagemRegistro, 'saída antecipada de Ana em 03/11/2026 às 10:15')
    && str_contains($mensagemRegistro, 'Motivo: Consulta.') && str_contains($mensagemRegistro, 'Retirado(a) por: Maria (mãe).'));
afirmar('WhatsApp sem modelo configurado: texto livre', corpoWhatsapp('5511999990001', 'Oi')['type'] === 'text');
putenv('WHATSAPP_TEMPLATE=aviso_escola');
$corpoModelo = corpoWhatsapp('5511999990001', 'Oi');
$corpoVariasLinhas = corpoWhatsapp('5511999990001', "Olá, Maria.\r\n\nA reunião é amanhã.\tAté     logo.\n");
putenv('WHATSAPP_TEMPLATE');
afirmar('WhatsApp com modelo aprovado: a mensagem vai na variável do modelo', $corpoModelo['type'] === 'template'
    && $corpoModelo['template']['name'] === 'aviso_escola' && $corpoModelo['template']['language']['code'] === 'pt_BR'
    && $corpoModelo['template']['components'][0]['parameters'][0]['text'] === 'Oi');
// A Meta recusa variável de modelo com quebra de linha, tabulação ou mais de 4 espaços seguidos (erro 132018).
afirmar('WhatsApp com modelo: mensagem de várias linhas vai numa linha só, sem tabulação nem espaços repetidos',
    $corpoVariasLinhas['template']['components'][0]['parameters'][0]['text'] === 'Olá, Maria. A reunião é amanhã. Até logo.');
afirmar('WhatsApp sem modelo: o texto livre mantém as quebras de linha',
    corpoWhatsapp('5511999990001', "Linha 1\nLinha 2")['text']['body'] === "Linha 1\nLinha 2");

// ---------- equipe da escola (helpers/equipe.php) ----------
// Toda conta nova é pendente; a aprovação exige o e-mail confirmado (migração 009).
$pendente = ['situacao' => 'pendente', 'papel' => 'coordenador', 'email_verificado' => true];
$gestorAtivo = ['situacao' => 'ativo', 'papel' => 'gestor', 'email_verificado' => true];
afirmar('aprovar conta pendente numa escola com gestão: coordenador', proximoEstadoDoMembro($pendente, 'aprovar', false) === ['ativo', 'coordenador', null]);
afirmar('aprovar a primeira conta de uma escola sem gestão: vira gestor', proximoEstadoDoMembro($pendente, 'aprovar', true) === ['ativo', 'gestor', null]);
afirmar('conta pedida como gestora, aprovada quando a escola já tem gestão: coordenador',
    proximoEstadoDoMembro(['papel' => 'gestor'] + $pendente, 'aprovar', false) === ['ativo', 'coordenador', null]);
// Cargo e permissão (migração 010): quem aprova escolhe; sem escolha, vale a sugerida pelo cargo.
afirmar('diretora aprovada numa escola que já tem gestão: Gestão (sugerida pelo cargo)',
    proximoEstadoDoMembro(['cargo' => 'direcao'] + $pendente, 'aprovar', false) === ['ativo', 'gestor', null]);
afirmar('vice-direção: também Gestão', proximoEstadoDoMembro(['cargo' => 'vice_direcao'] + $pendente, 'aprovar', false)[1] === 'gestor');
afirmar('coordenadora pedagógica: Coordenação', proximoEstadoDoMembro(['cargo' => 'coordenacao'] + $pendente, 'aprovar', false)[1] === 'coordenador');
afirmar('quem aprova escolhe Coordenação para a diretora',
    proximoEstadoDoMembro(['cargo' => 'direcao'] + $pendente, 'aprovar', false, 'coordenador') === ['ativo', 'coordenador', null]);
afirmar('quem aprova escolhe Gestão para a secretaria',
    proximoEstadoDoMembro(['cargo' => 'secretaria'] + $pendente, 'aprovar', false, 'gestor') === ['ativo', 'gestor', null]);
afirmar('escola sem gestão: a pessoa aprovada é gestor mesmo com Coordenação escolhida',
    proximoEstadoDoMembro(['cargo' => 'secretaria'] + $pendente, 'aprovar', true, 'coordenador') === ['ativo', 'gestor', null]);
afirmar('cargo: válidos e inválidos', cargoValido('direcao') && cargoValido('outro') && !cargoValido('diretor') && !cargoValido(null) && !cargoValido(''));
afirmar('cargo: sugestão de permissão', papelSugeridoPeloCargo('direcao') === 'gestor' && papelSugeridoPeloCargo('vice_direcao') === 'gestor'
    && papelSugeridoPeloCargo('coordenacao') === 'coordenador' && papelSugeridoPeloCargo(null) === 'coordenador');
$semEmail = ['email_verificado' => false] + $pendente;
afirmar('aprovar conta que não confirmou o e-mail: recusado, sem mudar nada', proximoEstadoDoMembro($semEmail, 'aprovar', true) === ['pendente', 'coordenador',
    proximoEstadoDoMembro($semEmail, 'aprovar', true)[2]] && str_contains((string) proximoEstadoDoMembro($semEmail, 'aprovar', true)[2], 'e-mail'));
afirmar('recusar conta que não confirmou o e-mail: pode (limpa a fila)', proximoEstadoDoMembro($semEmail, 'recusar', false)[0] === 'recusado');
afirmar('reativar conta recusada sem e-mail confirmado: recusado',
    proximoEstadoDoMembro(['situacao' => 'recusado', 'papel' => 'coordenador', 'email_verificado' => false], 'reativar', false)[2] !== null);
afirmar('aprovar conta já ativa: recusado', proximoEstadoDoMembro($gestorAtivo, 'aprovar', false)[2] !== null);
afirmar('recusar conta pendente', proximoEstadoDoMembro($pendente, 'recusar', false)[0] === 'recusado');
afirmar('desativar a última gestão: recusado (a escola ficaria sem gestor)', proximoEstadoDoMembro($gestorAtivo, 'desativar', true)[2] !== null);
afirmar('desativar gestor quando há outro', proximoEstadoDoMembro($gestorAtivo, 'desativar', false)[0] === 'desativado');
afirmar('rebaixar a última gestão: recusado', proximoEstadoDoMembro($gestorAtivo, 'tornar_coordenador', true)[2] !== null);
afirmar('promover coordenador ativo', proximoEstadoDoMembro(['situacao' => 'ativo', 'papel' => 'coordenador'], 'tornar_gestor', false) === ['ativo', 'gestor', null]);
afirmar('promover conta pendente: recusado (aprove antes)', proximoEstadoDoMembro($pendente, 'tornar_gestor', false)[2] !== null);
afirmar('reativar conta desativada', proximoEstadoDoMembro(['situacao' => 'desativado', 'papel' => 'coordenador', 'email_verificado' => true], 'reativar', false)[0] === 'ativo');

// ---------- confirmação de e-mail (helpers/emailConta.php) ----------
afirmar('link: pode pedir o primeiro', esperaParaNovoLink(0, null) === null);
afirmar('link: menos de um minuto depois do anterior, espera', str_contains((string) esperaParaNovoLink(1, 30.0), 'minuto'));
afirmar('link: depois de um minuto, pode', esperaParaNovoLink(1, 61.0) === null);
afirmar('link: no máximo cinco por dia', esperaParaNovoLink(LINKS_POR_DIA, 7200.0) !== null && esperaParaNovoLink(LINKS_POR_DIA - 1, 7200.0) === null);
$codigo = str_repeat('a1', 32);
afirmar('código do link: 64 caracteres hexadecimais', codigoDeConfirmacaoValido($codigo) && !codigoDeConfirmacaoValido(substr($codigo, 1))
    && !codigoDeConfirmacaoValido(str_repeat('g', 64)) && !codigoDeConfirmacaoValido(null) && !codigoDeConfirmacaoValido(['x']));
afirmar('o banco guarda só o hash do código', hashDoCodigo($codigo) === hash('sha256', $codigo) && hashDoCodigo($codigo) !== $codigo);

putenv('SITE_URL=https://biofrequencia.example/');
afirmar('endereço do site: SITE_URL, sem a barra no fim', urlDoSite() === 'https://biofrequencia.example'
    && linkDeConfirmacao($codigo) === "https://biofrequencia.example/confirmar-email?codigo=$codigo");
putenv('SITE_URL');
putenv('CORS_ORIGENS=https://site-git-*-equipe.vercel.app,https://site.example');
afirmar('sem SITE_URL: a primeira origem fixa do CORS (pula as com *)', urlDoSite() === 'https://site.example');
putenv('CORS_ORIGENS');

[$assunto, $texto, $html] = mensagemDeConfirmacao('Ana  Lima <b>', 'E.E. Helen Keller', 'https://site.example/confirmar-email?codigo=x', 'cadastro');
afirmar('e-mail de confirmação: assunto, primeiro nome, escola e link', str_contains($assunto, 'Confirme o seu e-mail') && str_contains($texto, 'Olá, Ana!')
    && str_contains($texto, 'E.E. Helen Keller') && str_contains($texto, 'https://site.example/confirmar-email?codigo=x'));
afirmar('e-mail de confirmação: o HTML escapa o que veio da pessoa', str_contains($html, 'href="https://site.example/confirmar-email?codigo=x"')
    && !str_contains(mensagemDeConfirmacao('<script>', 'E.E. <i>', 'https://x', 'cadastro')[2], '<script>')
    && !str_contains(mensagemDeConfirmacao('<script>', 'E.E. <i>', 'https://x', 'cadastro')[2], '<i>'));
afirmar('e-mail de troca: fala do e-mail novo e diz o que acontece se não foi a pessoa',
    str_contains(mensagemDeConfirmacao('Ana', 'E.E. X', 'https://x', 'troca_email')[0], 'novo e-mail')
    && str_contains(mensagemDeConfirmacao('Ana', 'E.E. X', 'https://x', 'troca_email')[1], 'continua o mesmo'));

afirmar('cadastro com o e-mail enviado: diz para onde foi e quem aprova (equipe)',
    str_contains(mensagemDoCadastro('ana@escola.test', 'E.E. X', 'equipe', ENVIO_OK), 'ana@escola.test')
    && str_contains(mensagemDoCadastro('ana@escola.test', 'E.E. X', 'equipe', ENVIO_OK), 'equipe do BioFrequência'));
afirmar('cadastro numa escola com gestão: quem aprova é a gestão', str_contains(mensagemDoCadastro('ana@escola.test', 'E.E. X', 'gestao', ENVIO_OK), 'gestão da E.E. X'));
afirmar('cadastro sem provedor de e-mail: não finge que enviou', str_contains(mensagemDoCadastro('a@b.test', 'E.E. X', 'equipe', ENVIO_SEM_PROVEDOR), 'não foi configurado')
    && !str_contains(mensagemDoCadastro('a@b.test', 'E.E. X', 'equipe', ENVIO_SEM_PROVEDOR), 'Enviamos'));
afirmar('cadastro com falha no envio: sugere reenviar', str_contains(mensagemDoCadastro('a@b.test', 'E.E. X', 'equipe', ENVIO_FALHOU), 'Reenviar'));

[$assunto, $texto] = mensagemDePedidoDeAcesso(['nome_coordenacao' => 'Bia Souza', 'email_coordenacao' => 'bia@escola.test',
    'nome_escola' => 'E.E. X', 'municipio' => 'SANTOS'], 'https://site.example/admin?aba=contas');
afirmar('pedido de acesso para quem aprova: quem, de que escola e onde aprovar', str_contains($assunto, 'Bia Souza') && str_contains($texto, 'bia@escola.test')
    && str_contains($texto, 'E.E. X (SANTOS)') && str_contains($texto, 'https://site.example/admin?aba=contas'));
$aprovada = mensagemDoResultadoDoPedido('Bia Souza', 'E.E. X', 'aprovar', 'https://site.example');
afirmar('conta aprovada: e-mail com o link do login', $aprovada !== null && str_contains($aprovada[0], 'aprovada') && str_contains($aprovada[1], 'https://site.example/login'));
$recusada = mensagemDoResultadoDoPedido('Bia Souza', 'E.E. X', 'recusar', 'https://site.example');
afirmar('conta recusada: e-mail avisando', $recusada !== null && str_contains($recusada[0], 'não foi aprovado'));
afirmar('outras ações não mandam e-mail', mensagemDoResultadoDoPedido('Bia', 'E.E. X', 'desativar', 'https://x') === null);
putenv('ADMIN_EMAILS= Equipe@Escola.test , outra@escola.test');
afirmar('administradores vêm de ADMIN_EMAILS, sem diferenciar maiúsculas',
    ehAdministrador('equipe@escola.test') && ehAdministrador('OUTRA@escola.test') && !ehAdministrador('coord@escola.test'));
putenv('ADMIN_EMAILS');
afirmar('sem ADMIN_EMAILS ninguém é administrador', !ehAdministrador('equipe@escola.test'));

// ---------- fuso da escola (helpers/tempo.php) ----------
$madrugadaUtc = new DateTimeImmutable('2026-11-01 01:30:00', new DateTimeZone('UTC')); // 31/10 22:30 em São Paulo
afirmar('hojeNaEscola: 01:30 UTC ainda é o dia anterior em São Paulo', hojeNaEscola($madrugadaUtc) === '2026-10-31');
afirmar('inicioDoMesUtc: mês corrente no fuso da escola, em UTC', inicioDoMesUtc(0, $madrugadaUtc) === '2026-10-01 03:00:00');
afirmar('inicioDoMesUtc: próximo mês (-1)', inicioDoMesUtc(-1, $madrugadaUtc) === '2026-11-01 03:00:00');
afirmar('inicioDoMesUtc: mês passado (1)', inicioDoMesUtc(1, $madrugadaUtc) === '2026-09-01 03:00:00');
afirmar('inicioDoMesLocal: rótulo do mês', inicioDoMesLocal(0, $madrugadaUtc) === '2026-10-01');
afirmar('inicioDoDiaUtc: 7 dias atrás', inicioDoDiaUtc(7, $madrugadaUtc) === '2026-10-24 03:00:00');
afirmar('localParaUtc: meia-noite local = 03:00 UTC', localParaUtc('2026-10-29') === '2026-10-29 03:00:00');
afirmar('dataNaEscola: 01:00 UTC é o dia anterior', dataNaEscola('2026-10-30 01:00:00') === '2026-10-29');
afirmar('dataNaEscola: aceita microssegundos', dataNaEscola('2026-10-30 14:25:11.870724') === '2026-10-30');
afirmar('dataIsoValida: data real', dataIsoValida('2026-02-28') === true);
afirmar('dataIsoValida: 30 de fevereiro', dataIsoValida('2026-02-30') === false);
afirmar('dataIsoValida: formato brasileiro', dataIsoValida('28/02/2026') === false);
afirmar('lerMomentoDoEvento: data e hora locais', lerMomentoDoEvento('2026-10-28 22:30') === '2026-10-29 01:30:00');
afirmar('lerMomentoDoEvento: vazio = agora (null)', lerMomentoDoEvento(null) === null);
afirmar('sqlDataNaEscola: converte de UTC para o fuso da escola', sqlDataNaEscola('f.dta_falta') === "((f.dta_falta) AT TIME ZONE 'UTC' AT TIME ZONE 'America/Sao_Paulo')::date");

// ---------- timestamp assinado do app (helpers/dispositivo.php) ----------
$ts = lerTimestampAssinado('2026-10-29T13:45:00.123Z');
afirmar('lerTimestampAssinado: toISOString() do app é UTC', $ts !== false && $ts->getTimestamp() === (new DateTimeImmutable('2026-10-29 13:45:00', new DateTimeZone('UTC')))->getTimestamp());
$ts = lerTimestampAssinado('2026-10-29T10:45:00-03:00');
afirmar('lerTimestampAssinado: com fuso explícito', $ts !== false && $ts->getTimestamp() === (new DateTimeImmutable('2026-10-29 13:45:00', new DateTimeZone('UTC')))->getTimestamp());
afirmar('lerTimestampAssinado: sem milissegundos', lerTimestampAssinado('2026-10-29T13:45:00Z') !== false);
afirmar('lerTimestampAssinado: texto inválido', lerTimestampAssinado('ontem') === false);
afirmar('assinaturaCheckin: HMAC igual ao do app (crypto-js)', assinaturaCheckin('uuid-1', 'falta', '2026-10-29T13:45:00.123Z', 'segredo') === hash_hmac('sha256', 'uuid-1|falta|2026-10-29T13:45:00.123Z', 'segredo'));

// ---------- CPF / responsável ----------
afirmar('cpfValido: CPF real com pontuação', cpfValido('529.982.247-25') === true);
afirmar('cpfValido: CPF real só dígitos', cpfValido('52998224725') === true);
afirmar('cpfValido: dígito verificador errado', cpfValido('52998224724') === false);
afirmar('cpfValido: todos os dígitos iguais', cpfValido('11111111111') === false);
afirmar('cpfValido: curto', cpfValido('1234567890') === false);
afirmar('normalizarGeneroResponsavel: "Outro" vira "Indefinido" (valor aceito pelo banco)', normalizarGeneroResponsavel('Outro') === 'Indefinido');
afirmar('normalizarGeneroResponsavel: valor do banco', normalizarGeneroResponsavel('Feminino') === 'Feminino');
afirmar('normalizarGeneroResponsavel: inválido', normalizarGeneroResponsavel('X') === null);
afirmar('mensagemCpfInvalido: faltam números', mensagemCpfInvalido('123.456') === 'Informe os 11 números do CPF.');
afirmar('mensagemCpfInvalido: 11 números com dígito errado', mensagemCpfInvalido('529.982.247-24') === 'CPF inválido: confira os números.');
afirmar('mascararCpf: só os dígitos 7 a 9 aparecem', mascararCpf('52998224725') === '***.***.247-**' && mascararCpf('529.982.247-25') === '***.***.247-**');
afirmar('mascararCpf: vazio vira null e legado estranho não vaza', mascararCpf(null) === null && mascararCpf('') === null && mascararCpf('12345') === '***');
afirmar('celularValido: 11 dígitos com 9 depois do DDD', celularValido('(11) 98888-7777') === true);
afirmar('celularValido: fixo e 11 dígitos sem 9 recusados', celularValido('(11) 3333-4444') === false && celularValido('11388887777') === false && celularValido(null) === false);
afirmar('lerGeneroResponsavel: ausente ou vazio vira NULL sem erro', lerGeneroResponsavel(null) === [null, null] && lerGeneroResponsavel('  ') === [null, null]);
afirmar('lerGeneroResponsavel: clientes antigos ("Outro") continuam aceitos', lerGeneroResponsavel('Outro') === ['Indefinido', null]);
afirmar('lerGeneroResponsavel: valor estranho é erro', lerGeneroResponsavel('X')[1] !== null);
afirmar('erroDoCanalResponsavel: WhatsApp exige celular', str_contains((string) erroDoCanalResponsavel('whatsapp', '1133334444', null), 'celular')
    && erroDoCanalResponsavel('whatsapp', '11988887777', null) === null);
afirmar('erroDoCanalResponsavel: e-mail exige e-mail, fixo serve', str_contains((string) erroDoCanalResponsavel('email', '1133334444', null), 'email')
    && erroDoCanalResponsavel('email', '1133334444', 'a@b.test') === null);
afirmar('erroDoCanalResponsavel: ambos exige celular e e-mail', erroDoCanalResponsavel('ambos', '11988887777', null) !== null
    && erroDoCanalResponsavel('ambos', '1133334444', 'a@b.test') !== null && erroDoCanalResponsavel('ambos', '11988887777', 'a@b.test') === null);
afirmar('mensagemDuplicidadeResponsavel: telefone', str_contains(mensagemDuplicidadeResponsavel('duplicate key value violates unique constraint "tb_responsavel_telefone_responsavel_key"'), 'telefone'));
afirmar('mensagemDuplicidadeResponsavel: email', str_contains(mensagemDuplicidadeResponsavel('... "tb_responsavel_email_responsavel_key"'), 'email'));
afirmar('mensagemDuplicidadeResponsavel: índices por escola (migração 018)',
    str_contains(mensagemDuplicidadeResponsavel('duplicate key value violates unique constraint "uq_responsavel_escola_telefone"'), 'telefone')
    && str_contains(mensagemDuplicidadeResponsavel('... "uq_responsavel_escola_email" DETAIL: Key (id_escola, lower(email_responsavel))'), 'email')
    && str_contains(mensagemDuplicidadeResponsavel('... "uq_responsavel_escola_cpf"'), 'CPF'));
afirmar('mensagemDuplicidadeResponsavel: vínculo repetido', str_contains(mensagemDuplicidadeResponsavel('... "tb_aluno_responsavel_pkey"'), 'vinculado'));

// ---------- status de notificação (valores do banco de produção) ----------
afirmar('statusNotificacaoParaBanco: pendente', statusNotificacaoParaBanco('pendente') === 'Pendente');
afirmar('statusNotificacaoParaBanco: enviada', statusNotificacaoParaBanco('enviada') === 'Enviado');
afirmar('statusNotificacaoParaBanco: erro', statusNotificacaoParaBanco('ERRO') === 'Erro');
afirmar('statusNotificacaoParaBanco: inválido', statusNotificacaoParaBanco('lida') === null);
afirmar('statusNotificacaoParaApi: Enviado -> enviada', statusNotificacaoParaApi('Enviado') === 'enviada');
afirmar('statusNotificacaoParaApi: Pendente -> pendente', statusNotificacaoParaApi('Pendente') === 'pendente');

// ---------- CORS ----------
afirmar('corsNormalizarOrigem: barra final e maiúsculas', corsNormalizarOrigem(' https://Site.Vercel.app/ ') === 'https://site.vercel.app');
$origens = corsOrigensPermitidas('https://site.vercel.app/, https://site-git-*-equipe.vercel.app');
afirmar('corsOrigemPermitida: origem configurada com barra final', corsOrigemPermitida('https://site.vercel.app', $origens));
afirmar('corsOrigemPermitida: preview da Vercel pelo padrão', corsOrigemPermitida('https://site-git-ajuste-login-equipe.vercel.app', $origens));
afirmar('corsOrigemPermitida: "*" não atravessa ponto', !corsOrigemPermitida('https://site-git-x.evil.com-equipe.vercel.app', $origens));
afirmar('corsOrigemPermitida: outra origem', !corsOrigemPermitida('https://outro.vercel.app', $origens));
afirmar('corsOrigemPermitida: sem Origin', !corsOrigemPermitida('', $origens));
afirmar('corsOrigemPermitida: http no lugar de https', !corsOrigemPermitida('http://site.vercel.app', $origens));
afirmar('corsPadraoAceito: *.vercel.app inteiro é recusado', corsPadraoAceito('https://*.vercel.app') === false);
afirmar('corsOrigemPermitida: padrão amplo demais é ignorado', !corsOrigemPermitida('https://qualquer.vercel.app', corsOrigensPermitidas('https://*.vercel.app')));
afirmar('corsOrigensPermitidas: sem configuração vale o padrão local', corsOrigensPermitidas('') === CORS_ORIGENS_PADRAO);

// ---------- escalonamento dos alertas ----------
$agora = strtotime('2026-10-29 12:00:00 UTC');
$alta = [['prioridade' => 'alta', 'tipo' => 'atrasos']];
afirmar('calcularNivelAluno: alerta alto sem histórico = 3', calcularNivelAluno($alta, null, $agora)['nivel'] === 3);
afirmar(
    'calcularNivelAluno: alto mantido há 8 dias escala para 4',
    calcularNivelAluno($alta, ['nivel' => 3, 'atualizado_em' => '2026-10-21 12:00:00'], $agora)['nivel'] === 4
);
afirmar(
    'calcularNivelAluno: depois de escalar, NÃO volta a 3 no dia seguinte (oscilava 3-4-3-4)',
    calcularNivelAluno($alta, ['nivel' => 4, 'atualizado_em' => '2026-10-28 12:00:00'], $agora)['nivel'] === 4
);
afirmar(
    'calcularNivelAluno: alto há menos de 7 dias continua 3',
    calcularNivelAluno($alta, ['nivel' => 3, 'atualizado_em' => '2026-10-25 12:00:00'], $agora)['nivel'] === 3
);
afirmar(
    'calcularNivelAluno: quem saiu do alerta (nível zerado) não escala na hora ao voltar',
    calcularNivelAluno($alta, ['nivel' => 0, 'atualizado_em' => '2026-09-01 12:00:00'], $agora)['nivel'] === 3
);
afirmar(
    'calcularNivelAluno: dois alertas altos = crítico (4)',
    calcularNivelAluno([['prioridade' => 'alta', 'tipo' => 'atrasos'], ['prioridade' => 'alta', 'tipo' => 'saidas']], null, $agora)['nivel'] === 4
);
afirmar(
    'calcularNivelAluno: melhora (de 4 para só alerta baixo) desce o nível',
    calcularNivelAluno([['prioridade' => 'baixa', 'tipo' => 'atrasos']], ['nivel' => 4, 'atualizado_em' => '2026-10-27 12:00:00'], $agora)['nivel'] === 1
);

// ---------- similaridadeCosseno ----------
afirmar('similaridadeCosseno: vetor idêntico a si mesmo = 1.0', abs(similaridadeCosseno([1, 2, 3], [1, 2, 3]) - 1.0) < 0.0001);
afirmar('similaridadeCosseno: vetores ortogonais = 0.0', abs(similaridadeCosseno([1, 0], [0, 1]) - 0.0) < 0.0001);
afirmar('similaridadeCosseno: vetores opostos = -1.0', abs(similaridadeCosseno([1, 1], [-1, -1]) - (-1.0)) < 0.0001);
afirmar('similaridadeCosseno: tamanhos diferentes = 0.0 (não quebra)', similaridadeCosseno([1, 2], [1, 2, 3]) === 0.0);
afirmar('similaridadeCosseno: vetor de zeros = 0.0 (não divide por zero)', similaridadeCosseno([0, 0], [1, 1]) === 0.0);

// ---------- embeddingValido ----------
afirmar('embeddingValido: array numérico de tamanho razoável', embeddingValido(array_fill(0, 128, 0.5)) === true);
afirmar('embeddingValido: array pequeno demais (< 8)', embeddingValido([1, 2, 3]) === false);
afirmar('embeddingValido: não é array', embeddingValido('não é array') === false);
afirmar('embeddingValido: contém elemento não numérico', embeddingValido([1, 2, 3, 4, 5, 6, 7, 'oito']) === false);

afirmar('embeddingValido: número em texto não vale (o app manda números)', embeddingValido(array_fill(0, 8, '0.5')) === false);

// ---------- amostras e identificação facial (helpers/biometriaFacial.php) ----------
afirmar('amostrasValidas: 3 amostras de 128', amostrasValidas(array_fill(0, 3, array_fill(0, 128, 0.1))) === true);
afirmar('amostrasValidas: nenhuma amostra', amostrasValidas([]) === false);
afirmar('amostrasValidas: mais que o máximo', amostrasValidas(array_fill(0, MAXIMO_AMOSTRAS_FACIAIS + 1, array_fill(0, 128, 0.1))) === false);
afirmar('amostrasValidas: tamanhos diferentes', amostrasValidas([array_fill(0, 128, 0.1), array_fill(0, 64, 0.1)]) === false);
afirmar('distanciaEuclidiana: 3-4-5', abs(distanciaEuclidiana([0, 0], [3, 4]) - 5.0) < 1e-9);
afirmar('distanciaEuclidiana: tamanhos diferentes = infinito', distanciaEuclidiana([1, 2], [1, 2, 3]) === INF);

$cadastros = [10 => [[0.0, 0.0], [0.1, 0.0]], 20 => [[1.0, 1.0]], 30 => [[0.0, 2.0]]];
$r = identificarRosto([0.05, 0.05], $cadastros, 0.5, 0.06);
afirmar('identificarRosto: reconhece o aluno mais próximo (menor distância entre as amostras dele)', $r['id_aluno'] === 10 && $r['distancia'] < 0.08);
$r = identificarRosto([5.0, 5.0], $cadastros, 0.5, 0.06);
afirmar('identificarRosto: longe de todos = não reconhecido', $r['id_aluno'] === null && $r['distancia'] > 0.5);
$r = identificarRosto([0.5, 0.5], [10 => [[0.3, 0.3]], 20 => [[0.7, 0.7]]], 0.5, 0.06);
afirmar('identificarRosto: dois alunos à mesma distância = recusa (não decide pela foto)', $r['id_aluno'] === null);
$r = identificarRosto([0.0, 0.0], [], 0.5, 0.06);
afirmar('identificarRosto: sem cadastros = não reconhecido', $r['id_aluno'] === null && $r['distancia'] === null);

// ---------- criptografia da biometria (helpers/criptografia.php) ----------
$chaveTeste = chaveBiometria(str_repeat('ab', 32));
afirmar('chaveBiometria: 64 hexadecimais = 32 bytes', is_string($chaveTeste) && strlen($chaveTeste) === 32);
afirmar('chaveBiometria: base64 de 32 bytes (generateValue do Render)', strlen((string) chaveBiometria(base64_encode(str_repeat('x', 32)))) === 32);
afirmar('chaveBiometria: curta = desligada', chaveBiometria('abc') === null);
afirmar('chaveBiometria: vazia = desligada', chaveBiometria('') === null);
$guardado = cifrarDado('[[0.1,0.2]]', $chaveTeste, 'facial:aluno:7');
afirmar('cifrarDado: formato gcm1 e sem o texto original', str_starts_with($guardado, 'gcm1:') && !str_contains($guardado, '0.1'));
afirmar('cifrarDado: duas cifras do mesmo dado são diferentes (IV aleatório)', $guardado !== cifrarDado('[[0.1,0.2]]', $chaveTeste, 'facial:aluno:7'));
afirmar('decifrarDado: volta ao original', decifrarDado($guardado, $chaveTeste, 'facial:aluno:7') === '[[0.1,0.2]]');
afirmar('decifrarDado: outro aluno (contexto) não abre', decifrarDado($guardado, $chaveTeste, 'facial:aluno:8') === null);
afirmar('decifrarDado: outra chave não abre', decifrarDado($guardado, chaveBiometria(str_repeat('cd', 32)), 'facial:aluno:7') === null);
$adulterado = substr($guardado, 0, -2) . (substr($guardado, -2, 1) === 'A' ? 'B' : 'A') . substr($guardado, -1);
afirmar('decifrarDado: dado adulterado não abre', decifrarDado($adulterado, $chaveTeste, 'facial:aluno:7') === null);
afirmar('decifrarDado: texto sem o prefixo não abre', decifrarDado('[[0.1,0.2]]', $chaveTeste, 'facial:aluno:7') === null);

// ---------- conta: duração da sessão ----------
afirmar('sessão do site: 2 horas', duracaoDaSessao('site', false) === 2 * 3600);
afirmar('site com "Lembrar de mim": 30 dias', duracaoDaSessao('site', true) === 30 * 86400);
afirmar('app: 12 horas; com "manter conectado neste tablet", 30 dias', duracaoDaSessao('app', false) === 12 * 3600 && duracaoDaSessao('app', true) === 30 * 86400);

// ---------- conta: nome do aparelho ----------
$uaChromeWindows = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
$uaEdge = $uaChromeWindows . ' Edg/130.0.0.0';
$uaChromeAndroid = 'Mozilla/5.0 (Linux; Android 14; SM-X200) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36';
$uaSafariIphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
$uaFirefoxLinux = 'Mozilla/5.0 (X11; Linux x86_64; rv:132.0) Gecko/20100101 Firefox/132.0';
afirmar('aparelho: Chrome no Windows', descreverDispositivo($uaChromeWindows, 'site') === 'Chrome no Windows');
afirmar('aparelho: Edge antes de Chrome', descreverDispositivo($uaEdge, 'site') === 'Edge no Windows');
afirmar('aparelho: Android antes de Linux', descreverDispositivo($uaChromeAndroid, 'site') === 'Chrome no Android');
afirmar('aparelho: iPhone antes de macOS', descreverDispositivo($uaSafariIphone, 'site') === 'Safari no iOS');
afirmar('aparelho: Firefox no Linux', descreverDispositivo($uaFirefoxLinux, 'site') === 'Firefox no Linux');
afirmar('aparelho: o software desktop', descreverDispositivo('BioFrequencia-Desktop/2.0.0 (Windows NT 10.0)', 'site') === 'Software desktop (Windows)');
afirmar('aparelho: sem User-Agent', descreverDispositivo(null, 'site') === 'Navegador');
afirmar('aparelho: login do app', descreverDispositivo($uaChromeAndroid, 'app') === 'App BioFrequência (Android)');

// ---------- conta: preferências ----------
[$prefs, $erro] = lerPreferencias(['tema' => 'escuro', 'volume_sons' => 40], PREFERENCIAS_PADRAO);
afirmar('preferências: muda só o que veio', $erro === null && $prefs['tema'] === 'escuro' && $prefs['volume_sons'] === 40 && $prefs['sons_ativos'] === true);
[$prefs, $erro] = lerPreferencias(['campo_estranho' => 1], PREFERENCIAS_PADRAO);
afirmar('preferências: campo desconhecido é ignorado', $erro === null && $prefs === PREFERENCIAS_PADRAO);
afirmar('preferências: tema inválido', lerPreferencias(['tema' => 'azul'], PREFERENCIAS_PADRAO)[1] !== null);
afirmar('preferências: volume acima de 100', lerPreferencias(['volume_sons' => 101], PREFERENCIAS_PADRAO)[1] !== null);
afirmar('preferências: volume não inteiro', lerPreferencias(['volume_sons' => 50.5], PREFERENCIAS_PADRAO)[1] !== null);
afirmar('preferências: liga/desliga precisa ser booleano', lerPreferencias(['som_erro' => 'false'], PREFERENCIAS_PADRAO)[1] !== null);

// ---------- conta: chamado de suporte ----------
[$chamado, $erro] = lerChamado(['categoria' => 'biometria', 'assunto' => '  Rosto não reconhecido ', 'mensagem' => 'O tablet não acha o rosto de nenhum aluno.']);
afirmar('chamado válido, com espaços aparados', $erro === null && $chamado['assunto'] === 'Rosto não reconhecido');
afirmar('chamado: categoria desconhecida', lerChamado(['categoria' => 'outra', 'assunto' => 'Assunto', 'mensagem' => 'Mensagem longa o bastante.'])[1] !== null);
afirmar('chamado: assunto curto demais', lerChamado(['categoria' => 'duvida', 'assunto' => 'Oi', 'mensagem' => 'Mensagem longa o bastante.'])[1] !== null);
afirmar('chamado: mensagem curta demais', lerChamado(['categoria' => 'duvida', 'assunto' => 'Assunto', 'mensagem' => 'Curta'])[1] !== null);
afirmar('chamado: mensagem longa demais', lerChamado(['categoria' => 'duvida', 'assunto' => 'Assunto', 'mensagem' => str_repeat('a', 4001)])[1] !== null);

// ---------- hash de senha (helpers/senha.php) ----------
$comArgon = defined('PASSWORD_ARGON2ID');
$hashNovo = gerarHashSenha('Senha@123');
afirmar('hash novo: Argon2id (ou bcrypt num PHP sem argon2)', str_starts_with($hashNovo, $comArgon ? '$argon2id$' : '$2y$'));
afirmar('hash novo confere e não precisa atualizar', verificarSenhaComMigracao('Senha@123', $hashNovo) === ['valida' => true, 'precisaAtualizar' => false]);
afirmar('senha errada contra hash novo', verificarSenhaComMigracao('Senha@124', $hashNovo) === ['valida' => false, 'precisaAtualizar' => false]);
$hashBcrypt = password_hash('Senha@123', PASSWORD_BCRYPT);
afirmar('hash bcrypt antigo: confere e pede conversão (com argon2)', verificarSenhaComMigracao('Senha@123', $hashBcrypt) === ['valida' => true, 'precisaAtualizar' => $comArgon]);
afirmar('hash antigo com senha errada: não pede conversão', verificarSenhaComMigracao('errada', $hashBcrypt) === ['valida' => false, 'precisaAtualizar' => false]);
afirmar('texto puro legado: confere e pede conversão', verificarSenhaComMigracao('antiga', 'antiga') === ['valida' => true, 'precisaAtualizar' => true]);
afirmar('hash para e-mail inexistente nunca confere', !password_verify('Senha@123', HASH_PARA_EMAIL_INEXISTENTE)
    && str_starts_with(HASH_PARA_EMAIL_INEXISTENTE, '$argon2id$'));

// ---------- limite de tentativas de login (helpers/tentativas.php) ----------
afirmar('login: 4 erros com o e-mail ainda deixam tentar', esperaParaNovoLogin([10, 20, 30, 40], []) === null);
afirmar('login: 5 erros em 15 min bloqueiam até o quinto mais novo sair da janela', esperaParaNovoLogin([10, 20, 30, 40, 50], []) === 850);
afirmar('login: erro de mais de 15 min não conta', esperaParaNovoLogin([10, 20, 30, 40, 1000], []) === null);
afirmar('login: com 6 erros, vale o quinto mais novo', esperaParaNovoLogin([60, 10, 50, 20, 40, 30], []) === 850);
afirmar('login: 19 erros da rede ainda deixam tentar', esperaParaNovoLogin([], array_fill(0, 19, 5)) === null);
afirmar('login: 20 erros da rede bloqueiam a rede', esperaParaNovoLogin([], array_fill(0, 20, 100)) === 800);
afirmar('login: com os dois limites, vale a espera maior', esperaParaNovoLogin([1, 2, 3, 4, 5], array_fill(0, 20, 600)) === 895);
afirmar('login: mensagem em minutos (arredonda para cima)', mensagemDeEsperaDoLogin(61) === 'Muitas tentativas erradas. Por segurança, espere 2 minutos e tente de novo.'
    && str_contains(mensagemDeEsperaDoLogin(30), 'espere 1 minuto '));
afirmar('login: e-mail igual com caixa e espaços diferentes = mesma chave', chaveDoEmailDeLogin(' Ana@Escola.test ') === chaveDoEmailDeLogin('ana@escola.test'));
$_SERVER['HTTP_X_FORWARDED_FOR'] = '1.2.3.4, 203.0.113.9';
$_SERVER['REMOTE_ADDR'] = '10.0.0.1';
afirmar('IP: o último do X-Forwarded-For (o que o balanceador acrescentou)', ipDoCliente() === '203.0.113.9');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'lixo';
afirmar('IP: X-Forwarded-For inválido cai no REMOTE_ADDR', ipDoCliente() === '10.0.0.1');
unset($_SERVER['HTTP_X_FORWARDED_FOR'], $_SERVER['REMOTE_ADDR']);

// ---------- e-mail de senha nova (helpers/emailConta.php) ----------
[$assuntoSenha, $textoSenha, $htmlSenha] = mensagemDeNovaSenha('Ana Lima', 'https://site.test/redefinir-senha?codigo=abc');
afirmar('e-mail de senha nova: link, validade de 1 hora e "ignore se não foi você"', str_contains($textoSenha, 'https://site.test/redefinir-senha?codigo=abc')
    && str_contains($textoSenha, '1 hora') && str_contains($textoSenha, 'ignore') && str_contains($assuntoSenha, 'senha nova')
    && str_contains($htmlSenha, 'Criar uma senha nova'));

// ---------- importação de turmas e alunos por planilha ----------
afirmar('importação: cabeçalho sem acento e sem diferença de maiúsculas', normalizarTexto('  Período  da AULA ') === 'periodo da aula');
$cabecalho = mapearCabecalho([1 => 'Nome completo', 2 => 'TURMA', 3 => 'Data de Nascimento', 4 => 'Sexo', 5 => 'Observações'], COLUNAS_ALUNOS, COLUNAS_OBRIGATORIAS['alunos']);
afirmar('importação: acha as colunas pelos nomes aceitos (Sexo = Gênero)', $cabecalho['mapa'] === ['nome' => 1, 'turma' => 2, 'nascimento' => 3, 'genero' => 4]
    && $cabecalho['faltando'] === [] && $cabecalho['ignoradas'] === ['Observações']);
$semTurma = mapearCabecalho([1 => 'Aluno', 3 => 'Nascimento'], COLUNAS_ALUNOS, COLUNAS_OBRIGATORIAS['alunos']);
afirmar('importação: diz qual coluna obrigatória falta', $semTurma['faltando'] === ['Turma']);
$soNomeETurma = mapearCabecalho([1 => 'Nome completo', 2 => 'Turma'], COLUNAS_ALUNOS, COLUNAS_OBRIGATORIAS['alunos']);
afirmar('importação: nascimento e gênero não são colunas obrigatórias', $soNomeETurma['faltando'] === []
    && mapearCabecalho([1 => 'Turma'], COLUNAS_TURMAS, COLUNAS_OBRIGATORIAS['turmas'])['faltando'] === []);
afirmar('importação: período por sinônimo', lerPeriodo('manhã') === 'Matutino' && lerPeriodo('TARDE') === 'Vespertino'
    && lerPeriodo('Noite') === 'Noturno' && lerPeriodo('integral') === 'Integral' && lerPeriodo('Indefinido') === null && lerPeriodo('') === null);
afirmar('importação: gênero do aluno por letra ou nome', lerGeneroAluno('f') === 'Feminino' && lerGeneroAluno(' MASC ') === 'Masculino' && lerGeneroAluno('X') === null);
afirmar('importação: canal em branco vale WhatsApp', lerCanal('') === 'whatsapp' && lerCanal('E-mail') === 'email' && lerCanal('Ambos') === 'ambos' && lerCanal('carta') === null);
afirmar('importação: horário em texto', lerHora('7:05') === ['07:05', null] && lerHora('07h30') === ['07:30', null] && lerHora('13h') === ['13:00', null]);
afirmar('importação: horário guardado pelo Excel (fração do dia)', lerHora(0.3125) === ['07:30', null] && lerHora(null) === [null, null]);
afirmar('importação: horário impossível', lerHora('25:00')[1] !== null && lerHora('tarde')[1] !== null);
afirmar('importação: data guardada pelo Excel (dias desde 30/12/1899)', lerDataDeNascimento(40179) === ['2010-01-01', null] && lerDataDeNascimento('40179') === ['2010-01-01', null]);
afirmar('importação: data em texto', lerDataDeNascimento('05/03/2014') === ['2014-03-05', null] && lerDataDeNascimento('5-3-2014') === ['2014-03-05', null]
    && lerDataDeNascimento('2014-03-05') === ['2014-03-05', null]);
afirmar('importação: data inválida ou futura', lerDataDeNascimento('31/02/2014')[1] !== null
    && lerDataDeNascimento(date('d/m/Y', strtotime('+2 days')))[1] !== null);
afirmar('importação: data em branco é aceita (o aluno entra sem ela)', lerDataDeNascimento('') === [null, null] && lerDataDeNascimento(null) === [null, null]);
afirmar('importação: célula com número inteiro vira texto sem ".0"', textoDaCelula(12345.0) === '12345' && textoDaCelula('  1º   A ') === '1º A');

$turmaOk = conferirLinhaDeTurma(['turma' => ' 6º  B ', 'periodo' => 'tarde', 'inicio' => '13:00', 'fim' => '18:20']);
afirmar('importação: turma válida sai arrumada', $turmaOk['erros'] === [] && $turmaOk['nome'] === '6º B' && $turmaOk['periodo'] === 'Vespertino'
    && $turmaOk['inicio'] === '13:00' && $turmaOk['fim'] === '18:20');
$turmaRuim = conferirLinhaDeTurma(['turma' => '', 'periodo' => 'madrugada', 'inicio' => '10:00', 'fim' => null]);
afirmar('importação: turma sem nome, com período desconhecido e só o início', count($turmaRuim['erros']) === 3);
afirmar('importação: fim da aula antes do início', in_array('o fim da aula precisa ser depois do início',
    conferirLinhaDeTurma(['turma' => '1º A', 'periodo' => 'Matutino', 'inicio' => '12:00', 'fim' => '07:00'])['erros'], true));
$turmaSemPeriodo = conferirLinhaDeTurma(['turma' => '1A', 'periodo' => '']);
afirmar('importação: turma sem período nem horário é erro (nada é completado, nada de "Indefinido")', $turmaSemPeriodo['periodo'] === null
    && $turmaSemPeriodo['erros'] === ['falta o período (Matutino, Vespertino, Noturno ou Integral)', 'falta o início da aula (ex.: 07:00)',
        'falta o fim da aula (ex.: 12:20)'], $turmaSemPeriodo);
afirmar('importação: só o início da aula é erro', conferirLinhaDeTurma(['turma' => '1A', 'periodo' => 'manhã', 'inicio' => '07:00'])['erros']
    === ['falta o fim da aula (ex.: 12:20)']);
afirmar('importação: horário do Excel (fração do dia) e "7h" continuam valendo',
    conferirLinhaDeTurma(['turma' => '1A', 'periodo' => 'Matutino', 'inicio' => 0.2916666667, 'fim' => '12h20'])['erros'] === []);

// A regra de toda turma gravada (cadastro, edição, importação).
afirmar('turma: período e horário certos passam', problemaNoHorarioDaTurma('Matutino', '07:00', '12:20') === null);
afirmar('turma: sem período é recusada', str_contains((string) problemaNoHorarioDaTurma(null, '07:00', '12:20'), 'Informe o período'));
afirmar('turma: "Indefinido" não é mais gravado', str_contains((string) problemaNoHorarioDaTurma('Indefinido', '07:00', '23:00'), 'Indefinido'));
afirmar('turma: período desconhecido', str_contains((string) problemaNoHorarioDaTurma('Madrugada', '07:00', '12:20'), 'Período inválido'));
afirmar('turma: sem início ou sem fim é recusada (o padrão do período não é usado sozinho)',
    problemaNoHorarioDaTurma('Matutino', null, null) !== null && problemaNoHorarioDaTurma('Matutino', '07:00', '') !== null);
afirmar('turma: hora fora do formato', str_contains((string) problemaNoHorarioDaTurma('Matutino', '7h', '12:20'), 'HH:MM'));
afirmar('turma: fim antes do início', problemaNoHorarioDaTurma('Vespertino', '18:20', '13:00') === 'O fim da aula precisa ser depois do início.');
afirmar('turma: horário definido com período conhecido ou com início e fim', horarioDefinido('Noturno', null, null)
    && horarioDefinido('Indefinido', '07:00', '12:20') && !horarioDefinido('Indefinido', null, null) && !horarioDefinido(null, '07:00', null));

$alunoOk = conferirLinhaDeAluno(['nome' => 'Ana Lima', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F']);
afirmar('importação: aluno sem responsável', $alunoOk['erros'] === [] && $alunoOk['responsavel'] === null && $alunoOk['nascimento'] === '2015-03-02'
    && $alunoOk['avisos'] === []);
$alunoSoNome = conferirLinhaDeAluno(['nome' => 'Ana Lima', 'turma' => '1A']);
afirmar('importação: aluno só com nome e turma entra sem data e com gênero "Indefinido", com um aviso', $alunoSoNome['erros'] === []
    && $alunoSoNome['nascimento'] === null && $alunoSoNome['genero'] === 'Indefinido' && count($alunoSoNome['avisos']) === 1
    && str_contains($alunoSoNome['avisos'][0], 'data de nascimento e gênero'), $alunoSoNome);
afirmar('importação: gênero preenchido errado continua erro', conferirLinhaDeAluno(['nome' => 'Ana', 'turma' => '1A', 'genero' => 'X'])['erros'] !== []);
$comResponsavel = conferirLinhaDeAluno(['nome' => 'Ana Lima', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F',
    'responsavel' => 'Maria Lima', 'cpf' => 52998224725, 'telefone' => '(11) 98888-7777', 'email' => 'Maria@Escola.test', 'parentesco' => 'Mãe', 'canal' => 'ambos']);
afirmar('importação: responsável com CPF e telefone só com dígitos e e-mail minúsculo', $comResponsavel['erros'] === []
    && $comResponsavel['responsavel']['cpf'] === '52998224725' && $comResponsavel['responsavel']['telefone'] === '11988887777'
    && $comResponsavel['responsavel']['email'] === 'maria@escola.test' && $comResponsavel['responsavel']['canal'] === 'ambos');
$cpfSemZero = conferirLinhaDeAluno(['nome' => 'Bia', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F',
    'responsavel' => 'Rui', 'cpf' => 4580213696.0, 'telefone' => '11977776666']);
afirmar('importação: CPF que o Excel guardou como número volta com o zero da frente', $cpfSemZero['responsavel']['cpf'] === '04580213696' && $cpfSemZero['erros'] === []);
$responsavelIncompleto = conferirLinhaDeAluno(['nome' => 'Ana', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F', 'email' => 'a@b.test', 'canal' => 'e-mail']);
afirmar('importação: responsável começado pede nome, CPF e telefone', count($responsavelIncompleto['erros']) === 3);
afirmar('importação: avisar por e-mail sem e-mail', in_array('para avisar por e-mail, informe o e-mail do responsável', conferirLinhaDeAluno([
    'nome' => 'Ana', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F', 'responsavel' => 'Rui', 'cpf' => '52998224725',
    'telefone' => '11977776666', 'canal' => 'E-mail'])['erros'], true));

$escolaVazia = ['turmas' => [], 'alunos' => [], 'responsaveis' => [], 'telefones' => [], 'emails' => []];
$escola = [
    'turmas' => ['1o a' => ['id_sala' => 1, 'nome_sala' => '1º A']],
    'alunos' => ['carla dias|2014-05-01' => true],
    'responsaveis' => [
        '52998224725' => ['id_responsavel' => 7, 'nome' => 'Maria Lima', 'telefone' => '11988887777', 'email' => null, 'na_escola' => true],
        // Cadastro da escola que ficou sem vínculo: a linha com o CPF o reaproveita.
        '11144477735' => ['id_responsavel' => 8, 'nome' => 'Sem Vínculo', 'telefone' => '11955554444', 'email' => null, 'na_escola' => false],
    ],
    'telefones' => ['11988887777' => '52998224725', '11955554444' => '11144477735'],
    'emails' => [],
];
$previa = montarPreviaDaImportacao([
    'turmas' => [
        [2, ['turma' => '1º A', 'periodo' => 'Matutino']],
        [3, ['turma' => '2º B', 'periodo' => 'Vespertino', 'inicio' => '13:00', 'fim' => '18:20']],
        [4, ['turma' => '2º  b', 'periodo' => 'Vespertino', 'inicio' => '13:00', 'fim' => '18:20']],
        [5, ['turma' => '3º C', 'periodo' => 'madrugada']],
    ],
    'alunos' => [
        [2, ['nome' => 'Ana Lima', 'turma' => '1º a', 'nascimento' => '02/03/2015', 'genero' => 'F', 'responsavel' => 'Maria', 'cpf' => '52998224725', 'telefone' => '11988887777']],
        [3, ['nome' => 'Bruno Lima', 'turma' => '2º B', 'nascimento' => '10/10/2013', 'genero' => 'M', 'responsavel' => 'João Souza', 'cpf' => '39053344705', 'telefone' => '11933332222']],
        [4, ['nome' => 'Caio Lima', 'turma' => '2º B', 'nascimento' => '11/11/2016', 'genero' => 'M', 'responsavel' => 'João Souza', 'cpf' => '39053344705', 'telefone' => '11933332222']],
        [5, ['nome' => 'Carla Dias', 'turma' => '1º A', 'nascimento' => '01/05/2014', 'genero' => 'F']],
        [6, ['nome' => 'Davi', 'turma' => '3º C', 'nascimento' => '01/01/2015', 'genero' => 'M']],
        [7, ['nome' => 'Eva', 'turma' => '9º Z', 'nascimento' => '01/01/2015', 'genero' => 'F']],
        [8, ['nome' => 'Bruno  LIMA', 'turma' => '2º B', 'nascimento' => '10/10/2013', 'genero' => 'M']],
        [9, ['nome' => 'Fábio', 'turma' => '1º A', 'nascimento' => '01/01/2015', 'genero' => 'M', 'responsavel' => 'X', 'cpf' => '11144477735', 'telefone' => '11911112222']],
        [10, ['nome' => 'Gil', 'turma' => '1º A', 'nascimento' => '01/01/2015', 'genero' => 'M', 'responsavel' => 'Y', 'cpf' => '86288366757', 'telefone' => '11955554444']],
    ],
], $escola);
$situacoes = fn(array $linhas) => array_map(fn($l) => $l['linha'] . ':' . $l['situacao'], $linhas);
afirmar('importação: turma que a escola já tem fica como está; repetida e com período desconhecido são erro',
    $situacoes($previa['turmas']) === ['2:existente', '3:nova', '4:erro', '5:erro']);
afirmar('importação: alunos novos, irmãos, já cadastrado, turma com erro, turma inexistente, repetido, CPF sem vínculo e telefone de outro',
    $situacoes($previa['alunos']) === ['2:novo', '3:novo', '4:novo', '5:existente', '6:erro', '7:erro', '8:erro', '9:novo', '10:erro']);
afirmar('importação: o aluno usa o nome da turma como está na escola', $previa['alunos'][0]['turma'] === '1º A');
afirmar('importação: responsável que já está na escola só é vinculado', $previa['alunos'][0]['responsavel']['situacao'] === 'vincular'
    && $previa['alunos'][0]['responsavel']['id_responsavel'] === 7);
afirmar('importação: irmãos com o mesmo CPF - o segundo usa o responsável do primeiro',
    $previa['alunos'][1]['responsavel']['situacao'] === 'novo' && $previa['alunos'][2]['responsavel']['situacao'] === 'mesmo');
afirmar('importação: os erros dizem o motivo', str_contains(implode(' ', $previa['alunos'][4]['erros']), 'tem erro na aba Turmas')
    && str_contains(implode(' ', $previa['alunos'][5]['erros']), 'não existe na escola')
    && str_contains(implode(' ', $previa['alunos'][6]['erros']), 'repetido na planilha (linha 3)')
    && str_contains(implode(' ', $previa['alunos'][8]['erros']), 'telefone do responsável já é de outro'));
afirmar('importação: CPF da escola sem vínculo é reaproveitado', $previa['alunos'][7]['responsavel']['situacao'] === 'reaproveitar'
    && $previa['alunos'][7]['responsavel']['id_responsavel'] === 8 && $previa['alunos'][7]['erros'] === []);
afirmar('importação: resumo da prévia', $previa['resumo'] === [
    'turmas_novas' => 1, 'turmas_existentes' => 1, 'turmas_com_erro' => 2,
    'alunos_novos' => 4, 'alunos_completados' => 0, 'alunos_existentes' => 1, 'alunos_com_erro' => 4,
    'responsaveis_novos' => 2, 'responsaveis_vinculados' => 2,
]);
afirmar('importação: com linhas com erro, nada é importado (6 linhas, das duas abas)', linhasComErroNaPrevia($previa) === 6
    && importacaoBloqueada($previa) === 'A planilha tem 6 linhas com erro. Corrija e envie de novo: nada foi importado.');
// Os dados da escola só trazem os responsáveis dela (migração 018): CPF,
// telefone e e-mail cadastrados em outra escola não aparecem e não impedem nada.
$deOutraEscola = montarPreviaDaImportacao(['alunos' => [
    [2, ['nome' => 'Ana Lima', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F', 'responsavel' => 'Maria Lima',
        'cpf' => '52998224725', 'telefone' => '11988887777', 'email' => 'maria@familia.test']],
]], ['turmas' => ['1o a' => ['id_sala' => 3, 'nome_sala' => '1º A']]] + $escolaVazia);
afirmar('importação: responsável que só existe em outra escola é cadastrado nesta', $deOutraEscola['alunos'][0]['situacao'] === 'novo'
    && $deOutraEscola['alunos'][0]['responsavel']['situacao'] === 'novo' && $deOutraEscola['alunos'][0]['erros'] === [], $deOutraEscola['alunos']);
afirmar('importação: sem erro, a importação segue', importacaoBloqueada(['turmas' => [['situacao' => 'nova']], 'alunos' => [['situacao' => 'existente']]]) === null
    && importacaoBloqueada(['linhas' => [['situacao' => 'erro']]]) === 'A planilha tem 1 linha com erro. Corrija e envie de novo: nada foi importado.');
// Aluno cadastrado antes sem data de nascimento (pela planilha de entradas e saídas): a importação completa, não duplica.
$escolaComIncompleto = $escolaVazia;
$escolaComIncompleto['turmas'] = ['1o a' => ['id_sala' => 7, 'nome_sala' => '1º A']];
$escolaComIncompleto['incompletos'] = ['ana lima|1a' => 41];
$escolaComIncompleto['por_turma'] = ['ana lima|1a' => true];
$completa = montarPreviaDaImportacao(['alunos' => [
    [2, ['nome' => 'ANA LIMA', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F']],
    [3, ['nome' => 'Ana Lima', 'turma' => '1º A', 'nascimento' => '04/05/2016', 'genero' => 'F']],
]], $escolaComIncompleto);
afirmar('importação: aluno sem data de nascimento na mesma turma é completado (uma vez só)',
    $completa['alunos'][0]['situacao'] === 'completar' && $completa['alunos'][0]['id_aluno'] === 41
    && $completa['alunos'][1]['situacao'] === 'novo' && $completa['resumo']['alunos_completados'] === 1, $completa['alunos']);
afirmar('importação: mensagem final com alunos completados', mensagemDaImportacao(0, 0, 0, 2) === 'Importação concluída: 2 alunos completados (data de nascimento e gênero).'
    && mensagemDaImportacao(0, 1, 0, 1) === 'Importação concluída: 1 aluno cadastrado; 1 aluno completado (data de nascimento e gênero).');
$semDataDoIncompleto = montarPreviaDaImportacao(['alunos' => [[2, ['nome' => 'Ana Lima', 'turma' => '1A']]]], $escolaComIncompleto);
afirmar('importação: aluno incompleto numa linha também sem data fica como está (e diz como completar)',
    $semDataDoIncompleto['alunos'][0]['situacao'] === 'existente' && $semDataDoIncompleto['alunos'][0]['turma'] === '1º A'
    && str_contains($semDataDoIncompleto['alunos'][0]['avisos'][0], 'preencha a data'), $semDataDoIncompleto['alunos']);

// A planilha só com nome e turma (como a da escola: sem período, horário, nascimento e gênero).
$escolaCom1A = $escolaVazia;
$escolaCom1A['turmas'] = ['1o a' => ['id_sala' => 7, 'nome_sala' => '1º A']];
$escolaCom1A['por_turma'] = ['carla dias|1a' => true];
$soNomes = montarPreviaDaImportacao([
    'turmas' => [[2, ['turma' => '1A', 'periodo' => '']], [3, ['turma' => '2B', 'periodo' => '']], [4, ['turma' => '2 b', 'periodo' => '']]],
    'alunos' => [
        [2, ['nome' => 'Ana Nova', 'turma' => '1A']],
        [3, ['nome' => 'Beto Novo', 'turma' => '2B']],
        [4, ['nome' => 'ANA NOVA', 'turma' => '1º A']],
        [5, ['nome' => 'Carla Dias', 'turma' => '1A']],
        [6, ['nome' => 'Ana Nova', 'turma' => '2B']],
    ],
], $escolaCom1A);
afirmar('importação: "1A" é a turma "1º A" da escola (fica como está, mesmo sem horário); "2B" sem período e horário é erro; "2 b" repetida',
    $situacoes($soNomes['turmas']) === ['2:existente', '3:erro', '4:erro']
    && str_contains($soNomes['turmas'][0]['avisos'][0], '"1º A"'), $soNomes['turmas']);
afirmar('importação: só nome e turma - novo na turma da escola, repetido, já na escola; turma nova sem horário barra os alunos dela',
    $situacoes($soNomes['alunos']) === ['2:novo', '3:erro', '4:erro', '5:existente', '6:erro']
    && $soNomes['alunos'][0]['turma'] === '1º A' && $soNomes['alunos'][0]['genero'] === 'Indefinido' && $soNomes['alunos'][0]['nascimento'] === null
    && str_contains(implode(' ', $soNomes['alunos'][1]['erros']), 'tem erro na aba Turmas')
    && str_contains(implode(' ', $soNomes['alunos'][2]['erros']), 'repetido na planilha (linha 2)'), $soNomes['alunos']);
$dataDiferente = montarPreviaDaImportacao(['alunos' => [
    [2, ['nome' => 'Davi', 'turma' => '1A', 'nascimento' => '01/01/2015']],
    [3, ['nome' => 'Davi', 'turma' => '1A', 'nascimento' => '02/02/2016']],
    [4, ['nome' => 'Davi', 'turma' => '1A']],
]], $escolaCom1A);
afirmar('importação: mesmo nome na turma com datas diferentes são dois alunos; sem a data é repetido',
    $situacoes($dataDiferente['alunos']) === ['2:novo', '3:novo', '4:erro'], $dataDiferente['alunos']);

$soAlunos = montarPreviaDaImportacao(['alunos' => [[2, ['nome' => 'Ana', 'turma' => '1º A', 'nascimento' => '02/03/2015', 'genero' => 'F']]]], $escolaVazia);
afirmar('importação: sem a turma na escola nem no arquivo, o aluno não entra', $soAlunos['alunos'][0]['situacao'] === 'erro' && $soAlunos['turmas'] === []);
afirmar('importação: mensagem final com plural e "e" antes do último', mensagemDaImportacao(2, 3, 1) === 'Importação concluída: 2 turmas, 3 alunos e 1 responsável cadastrados.');
afirmar('importação: mensagem final só com turmas concorda no feminino', mensagemDaImportacao(1, 0, 0) === 'Importação concluída: 1 turma cadastrada.'
    && mensagemDaImportacao(4, 0, 0) === 'Importação concluída: 4 turmas cadastradas.');
afirmar('importação: mensagem final no singular e sem turmas', mensagemDaImportacao(0, 1, 0) === 'Importação concluída: 1 aluno cadastrado.'
    && mensagemDaImportacao(0, 2, 2) === 'Importação concluída: 2 alunos e 2 responsáveis cadastrados.');

// ---------- importação de entradas e saídas registradas sem internet ----------
afirmar('ocorrências: tipo pelo nome ou pela palavra solta', lerTipoDeOcorrencia('Entrada atrasada') === 'atraso' && lerTipoDeOcorrencia(' ATRASO ') === 'atraso'
    && lerTipoDeOcorrencia('Saída antecipada') === 'saida' && lerTipoDeOcorrencia('saida') === 'saida' && lerTipoDeOcorrencia('falta') === null);
afirmar('ocorrências: "Justificada?" em branco é não', lerSimNao(null) === false && lerSimNao('Sim') === true && lerSimNao('NÃO') === false
    && lerSimNao(true) === true && lerSimNao('talvez') === null);
afirmar('ocorrências: código do aluno', lerCodigoDoAluno(12.0) === 12 && lerCodigoDoAluno('#7') === 7 && lerCodigoDoAluno('') === null
    && lerCodigoDoAluno('abc') === false && lerCodigoDoAluno('0') === false);
afirmar('ocorrências: data com ano de dois dígitos e número do Excel', lerDataDaCelula('05/11/26', true) === '2026-11-05'
    && lerDataDaCelula('05/11/26') === null && lerDataDaCelula(46331) === '2026-11-05' && lerDataDaCelula('31/02/2026', true) === null);
$linhaVazia = conferirLinhaDeOcorrencia([]);
afirmar('ocorrências: linha vazia só pede o aluno (a entrada/saída é opcional)', $linhaVazia['erros'] === [
    'informe o código ou o nome do aluno',
] && $linhaVazia['ocorrencia'] === false, $linhaVazia['erros']);
$soNomeETurma = conferirLinhaDeOcorrencia(['nome' => 'Ana', 'turma' => '1A']);
afirmar('ocorrências: só nome e turma é uma linha válida, sem entrada/saída', $soNomeETurma['erros'] === [] && $soNomeETurma['ocorrencia'] === false);
$metade = conferirLinhaDeOcorrencia(['nome' => 'Ana', 'tipo' => 'Entrada atrasada']);
afirmar('ocorrências: com algum campo da entrada/saída, data e horário passam a ser obrigatórios', $metade['erros'] === [
    'falta a data', 'falta o horário',
] && $metade['ocorrencia'] === true, $metade['erros']);
$linhaAtraso = conferirLinhaDeOcorrencia(['codigo' => 3, 'data' => '05/11/2026', 'horario' => 0.3125, 'tipo' => 'Entrada atrasada', 'retirado_por' => 'Mãe']);
afirmar('ocorrências: "Quem buscou" numa entrada atrasada vira aviso e fica de fora', $linhaAtraso['erros'] === [] && $linhaAtraso['hora'] === '07:30'
    && $linhaAtraso['retirado_por'] === null && count($linhaAtraso['avisos']) === 1);
$linhaRuim = conferirLinhaDeOcorrencia(['nome' => 'Ana', 'data' => 'ontem', 'horario' => '25:00', 'tipo' => 'falta', 'motivo' => str_repeat('x', 151), 'justificada' => 'talvez']);
afirmar('ocorrências: data, horário, tipo, motivo e "Justificada?" inválidos', count($linhaRuim['erros']) === 5, $linhaRuim['erros']);

// Ana (1º A, manhã 07:00-12:20), dois Bruno Lima (1º A e 2º B) e Caio (2º B,
// 13:30-18:00). Quinta 05/11/2026 é dia de aula; 02/11 é Finados; 31/10 é sábado.
$escolaDeOcorrencias = [
    'alunos' => [
        10 => ['nome' => 'Ana Souza', 'turma' => '1º A', 'periodo' => 'Matutino', 'inicio' => null, 'fim' => null],
        11 => ['nome' => 'Bruno Lima', 'turma' => '1º A', 'periodo' => 'Matutino', 'inicio' => null, 'fim' => null],
        12 => ['nome' => 'Bruno Lima', 'turma' => '2º B', 'periodo' => 'Vespertino', 'inicio' => null, 'fim' => null],
        13 => ['nome' => 'Caio Reis', 'turma' => '2º B', 'periodo' => 'Vespertino', 'inicio' => '13:30', 'fim' => '18:00'],
    ],
    'registros' => ['atraso|10|2026-11-04' => '07:45'],
    'calendario' => [],
    'tolerancia' => 10,
];
$ocorrencia = fn(int $linha, array $valores) => [$linha, $valores + ['data' => '05/11/2026', 'tipo' => 'Entrada atrasada']];
$previaOc = montarPreviaDeOcorrencias([
    $ocorrencia(2, ['codigo' => 10, 'horario' => '07:40']),                                           // nova
    $ocorrencia(3, ['codigo' => 10, 'horario' => '08:00']),                                           // repetida no arquivo
    $ocorrencia(4, ['codigo' => 10, 'data' => '04/11/2026', 'horario' => '07:50']),                   // já registrada
    $ocorrencia(5, ['codigo' => 99, 'horario' => '07:40']),                                           // código de outra escola
    $ocorrencia(6, ['codigo' => 11, 'nome' => 'Ana Souza', 'horario' => '07:40']),                    // código de outro aluno
    $ocorrencia(7, ['nome' => 'Bruno Lima', 'horario' => '07:40']),                                   // homônimos sem turma
    $ocorrencia(8, ['nome' => 'bruno  lima', 'turma' => '2º B', 'horario' => '15:00', 'tipo' => 'Saída antecipada', 'retirado_por' => 'Pai']), // nova
    $ocorrencia(9, ['codigo' => 13, 'data' => '31/10/2026', 'horario' => '14:00', 'tipo' => 'saida']), // sábado
    $ocorrencia(10, ['codigo' => 13, 'horario' => '13:35']),                                          // dentro da tolerância
    $ocorrencia(11, ['codigo' => 11, 'data' => '06/11/2026', 'horario' => '11:00']),                  // depois de agora
    $ocorrencia(12, ['codigo' => 11, 'turma' => '2º B', 'horario' => '10:00', 'tipo' => 'saida']),    // turma errada
    $ocorrencia(13, ['codigo' => 11, 'horario' => '10:00', 'tipo' => 'Saída antecipada', 'justificada' => 'Sim', 'motivo' => 'Consulta']), // nova
    $ocorrencia(14, ['codigo' => 13, 'horario' => '10:00']),                                          // fora do horário da turma
    $ocorrencia(15, ['codigo' => 10, 'data' => '02/11/2026', 'horario' => '08:00']),                  // feriado
], $escolaDeOcorrencias, '2026-11-06 10:30');
$situacoesOc = array_column($previaOc['linhas'], 'situacao', 'linha');
$errosOc = array_map(fn($l) => implode(' | ', $l['erros']), array_column($previaOc['linhas'], null, 'linha'));
afirmar('ocorrências: situação de cada linha', $situacoesOc === [
    2 => 'nova', 3 => 'erro', 4 => 'existente', 5 => 'erro', 6 => 'erro', 7 => 'erro', 8 => 'nova', 9 => 'erro',
    10 => 'erro', 11 => 'erro', 12 => 'erro', 13 => 'nova', 14 => 'erro', 15 => 'erro',
], $situacoesOc);
afirmar('ocorrências: os erros dizem o motivo', str_contains($errosOc[3], 'a linha 2 já tem entrada atrasada')
    && str_contains($errosOc[5], 'código 99') && str_contains($errosOc[6], 'é de Bruno Lima, não de ANA SOUZA')
    && str_contains($errosOc[7], 'mais de um aluno') && str_contains($errosOc[9], 'sábado') && str_contains($errosOc[10], 'tolerância')
    && str_contains($errosOc[11], 'futuro') && str_contains($errosOc[12], 'é da turma 1º A, não da 2º B')
    && str_contains($errosOc[14], 'das 13:30 às 18:00') && str_contains($errosOc[15], 'feriado'), $errosOc);
$linha8 = $previaOc['linhas'][6];
afirmar('ocorrências: sem código, nome e turma acham o aluno (o nome sai como no cadastro)', $linha8['id_aluno'] === 12
    && $linha8['aluno'] === 'Bruno Lima' && $linha8['tipo'] === 'saida' && $linha8['retirado_por'] === 'Pai');
afirmar('ocorrências: já registrada no sistema avisa o horário que está lá', str_contains(implode(' ', $previaOc['linhas'][2]['avisos']), '07:45'));
afirmar('ocorrências: resumo da prévia', $previaOc['resumo'] === [
    'novas' => 3, 'existentes' => 1, 'com_erro' => 10, 'atrasos_novos' => 1, 'saidas_novas' => 2,
    'alunos_novos' => 0, 'turmas_novas' => 0, 'ja_cadastrados' => 0,
], $previaOc['resumo']);
// Cadastro pela planilha: nome e turma de quem a escola não tem viram aluno novo.
$escolaDeOcorrencias['turmas'] = [
    '1o a' => ['id_sala' => 1, 'nome' => '1º A', 'periodo' => 'Matutino', 'inicio' => null, 'fim' => null],
    '2o b' => ['id_sala' => 2, 'nome' => '2º B', 'periodo' => 'Vespertino', 'inicio' => null, 'fim' => null],
    '3o c' => ['id_sala' => 3, 'nome' => '3º C', 'periodo' => 'Matutino', 'inicio' => null, 'fim' => null],
];
$cad = montarPreviaDeOcorrencias([
    [2, ['nome' => 'Davi Rocha', 'turma' => '1A'], 'Alunos'],                                              // novo, na 1º A (1A = 1º A)
    [3, ['nome' => 'DAVI ROCHA', 'turma' => '1º A'], 'Alunos'],                                            // o mesmo novo: não repete
    [4, ['codigo' => 10, 'nome' => 'Ana Souza', 'turma' => '1º A'], 'Alunos'],                            // já existe: só conta
    [5, ['codigo' => 555, 'nome' => 'Eva Prado', 'turma' => '9Z', 'periodo' => 'Vespertino'], 'Alunos'],  // código de fora: vale o nome; turma que não existe: erro
    [6, ['nome' => 'Ana Sousa', 'turma' => '1º A'], 'Alunos'],                                             // parecido com Ana Souza: erro
    [7, ['nome' => 'Caio Reis', 'turma' => '3º C'], 'Alunos'],                                             // existe em outra turma: erro
    [8, ['nome' => 'Fabio Lins'], 'Alunos'],                                                                // sem turma: erro
    [9, ['nome' => 'Hugo Dias', 'turma' => '2B'], 'Alunos'],                                               // novo, na 2º B
    [2, ['nome' => 'Hugo Dias', 'turma' => '2B', 'data' => '05/11/2026', 'horario' => '13:20', 'tipo' => 'Entrada atrasada'], 'Ocorrências'], // atraso do novo
    [3, ['nome' => 'Gil Mota', 'turma' => '3º C', 'data' => '31/10/2026', 'horario' => '08:00', 'tipo' => 'Entrada atrasada'], 'Ocorrências'], // sábado: erro, não cadastra
    [4, ['nome' => 'Eva Prado', 'turma' => '9Z', 'data' => '05/11/2026', 'horario' => '13:20', 'tipo' => 'Entrada atrasada'], 'Ocorrências'], // turma que não existe: erro
], $escolaDeOcorrencias, '2026-11-06 10:30');
$porRotulo = [];
foreach ($cad['linhas'] as $l) $porRotulo[$l['aba'] . ' ' . $l['linha']] = $l;
afirmar('cadastro pela planilha: situação de cada linha (o já cadastrado e o repetido não aparecem)', array_map(fn($l) => $l['situacao'], $porRotulo) === [
    'Alunos 2' => 'cadastro', 'Alunos 5' => 'erro', 'Alunos 6' => 'erro', 'Alunos 7' => 'erro', 'Alunos 8' => 'erro', 'Alunos 9' => 'cadastro',
    'Ocorrências 2' => 'nova', 'Ocorrências 3' => 'erro', 'Ocorrências 4' => 'erro',
], array_map(fn($l) => $l['situacao'] . ' ' . implode(' | ', $l['erros']), $porRotulo));
afirmar('cadastro pela planilha: 1A acha a turma 1º A; turma que a escola não tem não é criada (a planilha não tem o horário)',
    ($porRotulo['Alunos 2']['turma'] ?? '') === '1º A' && ($porRotulo['Alunos 9']['turma'] ?? '') === '2º B' && $cad['turmas_novas'] === []
    && str_contains(implode(' ', $porRotulo['Alunos 5']['erros'] ?? []), 'a turma "9Z" não está cadastrada')
    && str_contains(implode(' ', $porRotulo['Ocorrências 4']['erros'] ?? []), 'cadastre a turma (com o horário)'), $porRotulo);
afirmar('cadastro pela planilha: os erros dizem o motivo (nome parecido, outra turma, sem turma)',
    str_contains(implode(' ', $porRotulo['Alunos 6']['erros'] ?? []), 'há "Ana Souza"')
    && str_contains(implode(' ', $porRotulo['Alunos 7']['erros'] ?? []), 'é da turma 2º B, não da 3º C')
    && str_contains(implode(' ', $porRotulo['Alunos 8']['erros'] ?? []), 'informe a turma'));
afirmar('cadastro pela planilha: código de outro lugar com nome vale o nome (com aviso)', str_contains(implode(' ', $porRotulo['Alunos 5']['avisos'] ?? []), 'valeu o nome'));
afirmar('cadastro pela planilha: a entrada atrasada do aluno novo usa a mesma chave de cadastro', ($porRotulo['Ocorrências 2']['aluno_novo'] ?? null) === true
    && ($porRotulo['Ocorrências 2']['chave_aluno_novo'] ?? 'x') === ($porRotulo['Alunos 9']['chave_aluno_novo'] ?? 'y'));
afirmar('cadastro pela planilha: resumo com os alunos novos (o da linha com erro não entra; nenhuma turma nova)', $cad['resumo'] === [
    'novas' => 1, 'existentes' => 0, 'com_erro' => 6, 'atrasos_novos' => 1, 'saidas_novas' => 0,
    'alunos_novos' => 2, 'turmas_novas' => 0, 'ja_cadastrados' => 1,
], $cad['resumo']);
afirmar('cadastro pela planilha: com linha com erro, a importação inteira fica bloqueada', importacaoBloqueada($cad) !== null);
afirmar('cadastro pela planilha: repetida em abas diferentes diz a aba', str_contains(implode(' ', montarPreviaDeOcorrencias([
    [2, ['codigo' => 10, 'data' => '05/11/2026', 'horario' => '07:40', 'tipo' => 'atraso'], 'Ocorrências'],
    [2, ['codigo' => 10, 'data' => '05/11/2026', 'horario' => '07:45', 'tipo' => 'atraso'], 'Outra'],
], $escolaDeOcorrencias, '2026-11-06 10:30')['linhas'][1]['erros']), 'linha 2 da aba Ocorrências'));
afirmar('ocorrências: mensagem final com cadastros', mensagemDaImportacaoDeOcorrencias(1, 0, 2, 1) === 'Importação concluída: 1 entrada atrasada registrada; 2 alunos e 1 turma cadastrados.'
    && mensagemDaImportacaoDeOcorrencias(0, 0, 1) === 'Importação concluída: 1 aluno cadastrado.'
    && mensagemDaImportacaoDeOcorrencias(0, 0, 0, 2) === 'Importação concluída: 2 turmas cadastradas.');
afirmar('ocorrências: mensagem final com plural e concordância', mensagemDaImportacaoDeOcorrencias(3, 1) === 'Importação concluída: 3 entradas atrasadas e 1 saída antecipada registradas.'
    && mensagemDaImportacaoDeOcorrencias(1, 0) === 'Importação concluída: 1 entrada atrasada registrada.'
    && mensagemDaImportacaoDeOcorrencias(0, 2) === 'Importação concluída: 2 saídas antecipadas registradas.');

// ---------- mensagens que a coordenação envia (helpers/mensagemManual.php) ----------
afirmar('mensagem: as variáveis viram os dados (a desconhecida fica)', montarMensagem('Olá, {responsavel}. {aluno} ({turma}) - {escola}, {data}. {outra}', [
    'responsavel' => 'Maria', 'aluno' => 'Ana Souza', 'turma' => '1º A', 'escola' => 'E.E. Teste', 'data' => '06/11/2026',
]) === 'Olá, Maria. Ana Souza (1º A) - E.E. Teste, 06/11/2026. {outra}');
afirmar('mensagem: primeiro nome do responsável', primeiroNomeDoResponsavel('  Maria  da Silva ') === 'Maria');
afirmar('mensagem: vazia ou longa demais é recusada', conferirTextoDaMensagem('   ')[1] !== null
    && conferirTextoDaMensagem(str_repeat('x', 1001))[1] !== null && conferirTextoDaMensagem(" Oi\r\ntudo bem ")[0] === "Oi\ntudo bem");
[$destinosLidos, $erroDestinos] = lerDestinos([['id_responsavel' => 5, 'canal' => 'whatsapp'], ['id_responsavel' => '5', 'canal' => 'whatsapp'],
    ['id_responsavel' => 5, 'canal' => 'email']]);
afirmar('mensagem: destinos sem repetidos', $erroDestinos === null && count($destinosLidos) === 2);
afirmar('mensagem: canal desconhecido ou nenhum destino é recusado', lerDestinos([['id_responsavel' => 5, 'canal' => 'sms']])[1] !== null
    && lerDestinos([])[1] !== null);
afirmar('mensagem: chave do envio', chaveDeEnvioValida('9b2c1d5e-3f4a-4b6c-8d7e-1f2a3b4c5d6e') && !chaveDeEnvioValida('curta')
    && !chaveDeEnvioValida('abc def ghi') && !chaveDeEnvioValida(null));
$responsaveisTeste = [
    5 => ['nome_responsavel' => 'Maria da Silva', 'telefone_responsavel' => '(11) 98888-7777', 'email_responsavel' => 'maria@familia.test', 'parentesco' => 'Mãe'],
    6 => ['nome_responsavel' => 'João Souza', 'telefone_responsavel' => '123', 'email_responsavel' => null, 'parentesco' => 'Pai'],
];
$envios = montarEnvios(['nome' => 'Ana Souza', 'turma' => '1º A'], $responsaveisTeste,
    [['id_responsavel' => 5, 'canal' => 'whatsapp'], ['id_responsavel' => 5, 'canal' => 'email']],
    'Olá, {responsavel}: {aluno}.', 'E.E. Teste', '2026-11-06', ['whatsapp' => false, 'email' => true]);
afirmar('prévia: a mensagem montada para cada responsável e canal', $envios['erros'] === [] && count($envios['envios']) === 2
    && $envios['envios'][0]['mensagem'] === 'Olá, Maria: Ana Souza.' && $envios['envios'][0]['contato'] === '5511988887777');
afirmar('prévia: WhatsApp não configurado fica indisponível; e-mail sai pelo BioFrequência, com assunto', $envios['envios'][0]['saida'] === 'indisponivel'
    && $envios['envios'][1]['saida'] === 'biofrequencia' && $envios['envios'][0]['como'] === 'fila' && $envios['envios'][1]['como'] === 'automatico' && $envios['envios'][1]['assunto'] === 'Aviso da E.E. Teste: Ana Souza');
afirmar('prévia: o rodapé do WhatsApp (SAIR) e o do e-mail (sem e-mail para respostas)',
    str_ends_with($envios['envios'][0]['rodape'], 'responda SAIR.') && str_contains($envios['envios'][1]['rodape'], 'não recebe respostas'));
$semContato = montarEnvios(['nome' => 'Ana Souza', 'turma' => '1º A'], $responsaveisTeste,
    [['id_responsavel' => 6, 'canal' => 'whatsapp'], ['id_responsavel' => 6, 'canal' => 'email'], ['id_responsavel' => 99, 'canal' => 'email']],
    'Oi', 'E.E. Teste', '2026-11-06', ['whatsapp' => true, 'email' => true]);
afirmar('prévia: sem telefone, sem e-mail e responsável de outro aluno viram erro', $semContato['envios'] === [] && count($semContato['erros']) === 3);
afirmar('mensagem do envio diz o que saiu, o que ficou pendente e se repetiu', mensagemDoEnvio(['enviadas' => 2, 'pendentes' => 1, 'erros' => 0, 'repetidas' => 0])
    === 'Mensagem: 2 enviadas, 1 pendente (canal ainda não disponível).'
    && str_contains(mensagemDoEnvio(['enviadas' => 1, 'pendentes' => 0, 'erros' => 0, 'repetidas' => 1]), 'nada foi mandado de novo'));
$textoComSinais = 'Olá, Maria & cia: 50% + 1 = ok? #1';
afirmar('enviar: a mensagem antiga gravada como link wa.me volta a ser o texto',
    textoDaMensagemGravada('https://wa.me/5511988887777?text=' . rawurlencode($textoComSinais)) === $textoComSinais
    && textoDaMensagemGravada('https://wa.me/5511988887777?text=Ol%C3%A1+Jo%C3%A3o') === 'Olá João'
    && textoDaMensagemGravada('Texto comum, sem link') === 'Texto comum, sem link'
    && textoDaMensagemGravada('https://wa.me/5511988887777') === 'https://wa.me/5511988887777');

// ---------- identificação facial em três níveis (migração 012) ----------
// Vetores de 2 posições: o aluno 10 fica na origem, o 20 a 1,0 e o 30 a 0,46 dele.
$cadastrosF = [10 => [[0.0, 0.0]], 20 => [[1.0, 0.0]], 30 => [[0.0, 0.46]]];
$d = decidirIdentificacao([[0.05, 0.0], [0.08, -0.02]], $cadastrosF);
afirmar('facial: duas fotos perto do mesmo aluno e longe dos outros = reconhecido (grava sozinho)',
    $d['situacao'] === 'reconhecido' && $d['id_aluno'] === 10 && $d['fotos'] === 2 && abs($d['distancia'] - sqrt(0.08 ** 2 + 0.02 ** 2)) < 1e-9);
$d = decidirIdentificacao([[0.44, 0.0], [0.43, 0.0]], [10 => [[0.0, 0.0]], 20 => [[2.0, 0.0]]]);
afirmar('facial: dentro do limite de "parece" mas acima do automático = incerto (não grava; pede confirmação)',
    $d['situacao'] === 'incerto' && $d['id_aluno'] === 10 && $d['motivo'] === 'pouca_semelhanca');
$d = decidirIdentificacao([[0.0, 0.19], [0.0, 0.185]], $cadastrosF);
afirmar('facial: perto de dois alunos ao mesmo tempo (folga pequena) = incerto, "parecido com outro"',
    $d['situacao'] === 'incerto' && $d['id_aluno'] === 10 && $d['motivo'] === 'parecido_com_outro');
$d = decidirIdentificacao([[0.02, 0.0], [0.98, 0.0]], $cadastrosF);
afirmar('facial: fotos que apontam alunos diferentes = não reconhecido (nunca escolhe um)',
    $d['situacao'] === 'nao_reconhecido' && $d['id_aluno'] === null && $d['motivo'] === 'fotos_divergentes');
$d = decidirIdentificacao([[0.02, 0.0], [5.0, 5.0]], $cadastrosF);
afirmar('facial: uma foto boa e outra sem semelhança = incerto (não grava)', $d['situacao'] === 'incerto' && $d['motivo'] === 'fotos_insuficientes');
$d = decidirIdentificacao([[5.0, 5.0]], $cadastrosF);
afirmar('facial: longe de todos = não reconhecido', $d['situacao'] === 'nao_reconhecido' && $d['id_aluno'] === null);
$d = decidirIdentificacao([[0.40, 0.0]], [10 => [[0.0, 0.0]], 20 => [[3.0, 0.0]]]);
afirmar('facial: uma foto só exige mais (0,40 com uma foto = incerto)', $d['situacao'] === 'incerto');
$d = decidirIdentificacao([[0.40, 0.0], [0.40, 0.0]], [10 => [[0.0, 0.0]], 20 => [[3.0, 0.0]]]);
afirmar('facial: a mesma distância em duas fotos que concordam = reconhecido', $d['situacao'] === 'reconhecido' && $d['id_aluno'] === 10);
afirmar('facial: sem cadastros = não reconhecido', decidirIdentificacao([[0.0, 0.0]], [])['situacao'] === 'nao_reconhecido');
afirmar('facial: texto do motivo para a tela', str_contains(textoDoMotivoFacial('parecido_com_outro'), 'outro aluno')
    && textoDoMotivoFacial(null) !== '');

// ---------- cancelamento de registros (helpers/cancelamento.php) ----------
$agoraT = new DateTimeImmutable('2026-11-20 12:00:00', new DateTimeZone('UTC'));
$gestora = ['id_coordenacao' => 1, 'papel' => 'gestor'];
$coordenadora = ['id_coordenacao' => 2, 'papel' => 'coordenador'];
afirmar('cancelar: a gestão cancela qualquer registro, mesmo antigo e de outra pessoa',
    podeCancelarRegistro($gestora, ['id_coordenacao' => 2, 'criado_em' => null], $agoraT));
afirmar('cancelar: quem registrou desfaz no mesmo dia (manhã cedo, 7h40 em Brasília)',
    podeCancelarRegistro($coordenadora, ['id_coordenacao' => 2, 'criado_em' => '2026-11-20 10:40:00'], $agoraT));
afirmar('cancelar: no dia seguinte, só a gestão',
    !podeCancelarRegistro($coordenadora, ['id_coordenacao' => 2, 'criado_em' => '2026-11-19 20:00:00'], $agoraT));
afirmar('cancelar: o dia é o da escola, não o UTC (23h30 em Brasília de ontem = 02h30 UTC de hoje)',
    !podeCancelarRegistro($coordenadora, ['id_coordenacao' => 2, 'criado_em' => '2026-11-20 02:30:00'], $agoraT));
afirmar('cancelar: a coordenação não cancela registro de outra pessoa',
    !podeCancelarRegistro($coordenadora, ['id_coordenacao' => 3, 'criado_em' => '2026-11-20 11:59:00'], $agoraT));
afirmar('cancelar: registro antigo, sem a hora em que foi feito, só a gestão',
    !podeCancelarRegistro($coordenadora, ['id_coordenacao' => 2, 'criado_em' => null], $agoraT));
afirmar('motivo do cancelamento: espaços juntados; vazio = sem motivo; longo demais = erro',
    lerMotivoCancelamento("  Aluno   errado\n no reconhecimento ")[0] === 'Aluno errado no reconhecimento'
    && lerMotivoCancelamento('   ') === [null, null] && lerMotivoCancelamento(str_repeat('a', 201))[1] !== null
    && lerMotivoCancelamento(42)[1] !== null);
$resumoAuditoria = resumoDoRegistroAuditado('atraso', ['dta_atraso' => '2026-11-19 10:20:00', 'motivo_atraso' => 'Ônibus', 'origem' => 'presenca',
    'cancelado_em' => '2026-11-19 10:30:00', 'motivo_cancelamento' => 'Aluno errado']);
afirmar('auditoria: resumo do registro (quando, motivo, origem e se estava cancelado)', $resumoAuditoria['momento'] === '2026-11-19 10:20:00'
    && $resumoAuditoria['motivo'] === 'Ônibus' && $resumoAuditoria['detalhe'] === 'Pela presença do app' && $resumoAuditoria['cancelado'] === true
    && resumoDoRegistroAuditado('presenca', ['registrada_em' => 'x', 'metodo' => 'facial'])['detalhe'] === 'Reconhecimento facial');

// ---------- contato de cada escola (helpers/contatoEscola.php e avisos.php) ----------
[$contato, $erroContato] = lerContatoDaEscola(['email_contato' => ' Contato@EscolaA.com.br ', 'telefone_contato' => '(11) 99999-1111'], []);
afirmar('contato da escola: e-mail em minúsculas e telefone só com dígitos', $erroContato === null
    && $contato === ['email' => 'contato@escolaa.com.br', 'telefone' => '11999991111']);
afirmar('contato da escola: e-mail inválido e telefone sem DDD são recusados',
    lerContatoDaEscola(['email_contato' => 'sem-arroba'], [])[1] !== null && lerContatoDaEscola(['telefone_contato' => '99999-1111'], [])[1] !== null
    && lerContatoDaEscola(['telefone_contato' => '(01) 3333-4444'], [])[1] !== null);
afirmar('contato da escola: campo ausente não muda; vazio apaga', lerContatoDaEscola(['telefone_contato' => ''], ['email' => 'a@b.br', 'telefone' => '1133334444'])[0]
    === ['email' => 'a@b.br', 'telefone' => null]);
$escolaA = ['nome' => 'Escola A', 'email' => 'contato@escolaa.com.br', 'telefone' => '11999991111'];
afirmar('assinatura: o contato da própria escola no fim da mensagem', comAssinaturaDaEscola('Aviso.', $escolaA)
    === "Aviso.\n\nContato da Escola A: (11) 99999-1111 · contato@escolaa.com.br.");
afirmar('assinatura: escola sem contato não ganha linha', comAssinaturaDaEscola('Aviso.', ['nome' => 'Escola B', 'email' => null, 'telefone' => null]) === 'Aviso.');
$enviosComContato = montarEnvios(['nome' => 'Ana Souza', 'turma' => '1º A'], $responsaveisTeste,
    [['id_responsavel' => 5, 'canal' => 'email']], 'Olá, {responsavel}.', $escolaA, '2026-11-06', ['whatsapp' => false, 'email' => true]);
afirmar('mensagem da coordenação: assinatura da escola e "responder para" o e-mail dela',
    str_ends_with($enviosComContato['envios'][0]['mensagem'], 'contato@escolaa.com.br.')
    && $enviosComContato['envios'][0]['responder_para'] === 'contato@escolaa.com.br'
    && $enviosComContato['envios'][0]['assunto'] === 'Aviso da Escola A: Ana Souza'
    && str_contains($enviosComContato['envios'][0]['rodape'], 'responder este e-mail'));
$enviosCaixaAlta = montarEnvios(['nome' => 'ANA DA SILVA', 'turma' => '1º A'], $responsaveisTeste,
    [['id_responsavel' => 5, 'canal' => 'email']], 'Sobre {aluno}.', $escolaA, '2026-11-06', ['whatsapp' => true, 'email' => true]);
afirmar('mensagem da coordenação: o nome do aluno sai da caixa alta no assunto e no texto',
    $enviosCaixaAlta['envios'][0]['assunto'] === 'Aviso da Escola A: Ana da Silva' && str_starts_with($enviosCaixaAlta['envios'][0]['mensagem'], 'Sobre Ana da Silva.'));

// ---------- falhas do provedor e diagnóstico do envio ----------
$motivoResend = motivoDaFalhaDoProvedor(403, '{"statusCode":403,"name":"validation_error","message":"You can only send testing emails to your own email address (dono@exemplo.com)."}', 'e-mail');
afirmar('motivo da falha: código HTTP e explicação do provedor, sem o e-mail', str_contains($motivoResend, 'HTTP 403')
    && str_contains($motivoResend, 'testing emails') && !str_contains($motivoResend, 'dono@exemplo.com') && str_contains($motivoResend, '[e-mail]'));
$motivoMeta = motivoDaFalhaDoProvedor(400, '{"error":{"message":"(#131030) Recipient phone number 5511988887777 not in allowed list","code":131030}}', 'WhatsApp');
afirmar('motivo da falha: erro da Meta com o código, sem o telefone', str_contains($motivoMeta, '131030')
    && !str_contains($motivoMeta, '5511988887777') && str_contains($motivoMeta, '[telefone]'));
afirmar('motivo da falha: provedor que não respondeu', motivoDaFalhaDoProvedor(0, false, 'e-mail') === 'e-mail: o provedor não respondeu');
afirmar('envio de e-mail: endereço base do Resend ganha /emails; outros não mudam',
    enderecoDeEnvioDeEmail('https://api.resend.com') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('https://api.resend.com/') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('https://api.resend.com/emails') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('http://provedores-falsos:8099/email') === 'http://provedores-falsos:8099/email');
afirmar('envio de e-mail: o endereço do PAINEL do Resend (redireciona para o login, HTTP 307) vira o da API',
    enderecoDeEnvioDeEmail('https://resend.com/emails') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail(' resend.com/emails ') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('https://www.resend.com/emails/') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('http://api.resend.com/emails') === 'https://api.resend.com/emails'
    && enderecoDeEnvioDeEmail('api.resend.com') === 'https://api.resend.com/emails');
afirmar('envio de e-mail: endereço que só parece do Resend não é trocado', enderecoDeEnvioDeEmail('https://naoresend.com/emails') === 'https://naoresend.com/emails');
afirmar('envio de e-mail: Brevo (e o nome antigo, Sendinblue) pelo endereço',
    provedorDeEmail('https://api.brevo.com/v3/smtp/email') === 'brevo' && provedorDeEmail('app.brevo.com') === 'brevo'
    && provedorDeEmail('https://api.sendinblue.com/v3/smtp/email') === 'brevo'
    && provedorDeEmail('https://api.resend.com/emails') === 'resend' && provedorDeEmail('http://provedores-falsos:8099/email') === 'resend'
    && enderecoDeEnvioDeEmail('https://api.brevo.com') === 'https://api.brevo.com/v3/smtp/email'
    && enderecoDeEnvioDeEmail('https://app.brevo.com/settings/keys/api') === 'https://api.brevo.com/v3/smtp/email');
afirmar('envio de e-mail: nome e e-mail do remetente',
    partesDoRemetente('BioFrequência <nao-responda@escola.br>') === ['nome' => 'BioFrequência', 'email' => 'nao-responda@escola.br']
    && partesDoRemetente(' "Escola A" <a@b.br> ') === ['nome' => 'Escola A', 'email' => 'a@b.br']
    && partesDoRemetente('a@b.br') === ['nome' => null, 'email' => 'a@b.br'] && partesDoRemetente('sem e-mail') === null);
$pedidoBrevo = pedidoDeEmail('brevo', 'chave-teste', 'BioFrequência <nao-responda@escola.br>', 'mae@familia.test', 'Assunto', 'Texto', '<p>Texto</p>', 'contato@escola.br', 'chave-1');
afirmar('envio de e-mail: pedido no formato da Brevo (sender, to, textContent, replyTo e api-key, sem Bearer)',
    $pedidoBrevo['corpo'] === [
        'sender' => ['name' => 'BioFrequência', 'email' => 'nao-responda@escola.br'],
        'to' => [['email' => 'mae@familia.test']],
        'subject' => 'Assunto',
        'textContent' => 'Texto',
        'htmlContent' => '<p>Texto</p>',
        'replyTo' => ['email' => 'contato@escola.br'],
    ] && in_array('api-key: chave-teste', $pedidoBrevo['cabecalhos'], true)
    && !array_filter($pedidoBrevo['cabecalhos'], fn($c) => str_starts_with($c, 'Authorization')), $pedidoBrevo);
$pedidoResend = pedidoDeEmail('resend', 'chave-teste', 'X <a@b.br>', 'mae@familia.test', 'Assunto', 'Texto', null, ' ', 'chave-1');
afirmar('envio de e-mail: pedido no formato do Resend (Bearer e chave de idempotência; "responder para" em branco fica de fora)',
    $pedidoResend['corpo'] === ['from' => 'X <a@b.br>', 'to' => ['mae@familia.test'], 'subject' => 'Assunto', 'text' => 'Texto']
    && $pedidoResend['cabecalhos'] === ['Authorization: Bearer chave-teste', 'Idempotency-Key: chave-1'], $pedidoResend);
$motivoRedireciona = motivoDaFalhaDoProvedor(307, '<html>Redirecting to /login</html>', 'e-mail');
afirmar('motivo da falha: redirecionamento diz que o endereço não é o da API', str_contains($motivoRedireciona, 'HTTP 307')
    && str_contains($motivoRedireciona, 'redirecionou') && str_contains($motivoRedireciona, 'api.resend.com/emails'), $motivoRedireciona);
$textosPainel = implode(' | ', array_column(avisosDaConfiguracaoDeEnvio(['EMAIL_API_URL' => 'https://resend.com/emails', 'EMAIL_API_TOKEN' => 't',
    'EMAIL_REMETENTE' => 'X <nao-responda@escola.br>']), 'texto'));
afirmar('diagnóstico: EMAIL_API_URL no painel do Resend é apontado (o motivo do HTTP 307)', str_contains($textosPainel, 'painel do Resend')
    && str_contains($textosPainel, 'HTTP 307') && str_contains($textosPainel, 'https://api.resend.com/emails'), $textosPainel);
$avisosBrevo = avisosDaConfiguracaoDeEnvio(['EMAIL_API_URL' => 'https://api.brevo.com/v3/smtp/email', 'EMAIL_API_TOKEN' => 't',
    'EMAIL_REMETENTE' => 'Escola <coordenacao@gmail.com>']);
afirmar('diagnóstico: Brevo lembra de verificar o remetente e não acusa erro de e-mail',
    !array_filter($avisosBrevo, fn($a) => $a['canal'] === 'email' && $a['nivel'] === 'erro')
    && str_contains(implode(' ', array_column($avisosBrevo, 'texto')), 'verificado na Brevo'), $avisosBrevo);
afirmar('diagnóstico: domínio do remetente', dominioDoRemetente('BioFrequência <nao-responda@escola.sp.gov.br>') === 'escola.sp.gov.br'
    && dominioDoRemetente('x@Resend.dev') === 'resend.dev' && dominioDoRemetente('sem endereço') === null);
$avisosEnvio = avisosDaConfiguracaoDeEnvio(['EMAIL_API_URL' => 'https://api.resend.com', 'EMAIL_API_TOKEN' => 't', 'EMAIL_REMETENTE' => 'X <a@resend.dev>']);
$textosEnvio = implode(' | ', array_column($avisosEnvio, 'texto'));
afirmar('diagnóstico: aponta remetente de teste do Resend, URL base e WhatsApp não configurado',
    str_contains($textosEnvio, 'resend.dev') && str_contains($textosEnvio, '/emails') && str_contains($textosEnvio, 'WhatsApp do BioFrequência não configurado'));
afirmar('diagnóstico: sem provedor de e-mail diz o que falta', str_contains(implode(' ', array_column(avisosDaConfiguracaoDeEnvio([]), 'texto')), 'EMAIL_API_TOKEN'));
afirmar('diagnóstico: WhatsApp configurado sem modelo aprovado', str_contains(implode(' ', array_column(
    avisosDaConfiguracaoDeEnvio(['WHATSAPP_API_URL' => 'u', 'WHATSAPP_TOKEN' => 't', 'SMTP_REMETENTE' => 'a@b.br']), 'texto')), 'WHATSAPP_TEMPLATE'));
afirmar('diagnóstico: domínio verificado, não verificado, ausente e chave só de envio',
    situacaoDoDominio(200, '{"data":[{"name":"escola.sp.gov.br","status":"verified"}]}', 'escola.sp.gov.br')['situacao'] === 'verificado'
    && situacaoDoDominio(200, '{"data":[{"name":"escola.sp.gov.br","status":"pending"}]}', 'escola.sp.gov.br')['situacao'] === 'nao_verificado'
    && situacaoDoDominio(200, '{"data":[]}', 'escola.sp.gov.br')['situacao'] === 'nao_encontrado'
    && situacaoDoDominio(401, '{}', 'escola.sp.gov.br')['situacao'] === 'sem_permissao');

afirmar('diagnóstico: WhatsApp da Meta no formato certo não gera aviso de endereço',
    problemaNoEnderecoDoWhatsapp('https://graph.facebook.com/v23.0/123456789012345/messages') === null
    && problemaNoEnderecoDoWhatsapp('https://graph.facebook.com/v21/123456789012345/messages/') === null);
afirmar('diagnóstico: WhatsApp da Meta sem o ID do número, sem /messages ou em http é apontado',
    problemaNoEnderecoDoWhatsapp('https://graph.facebook.com/') !== null
    && problemaNoEnderecoDoWhatsapp('https://graph.facebook.com/v23.0/123456789012345') !== null
    && problemaNoEnderecoDoWhatsapp('https://graph.facebook.com/v23.0/+55 11 99999-0000/messages') !== null
    && problemaNoEnderecoDoWhatsapp('http://graph.facebook.com/v23.0/123456789012345/messages') !== null);
afirmar('diagnóstico: endereço de outro provedor (compatível com a Cloud API) não é julgado',
    problemaNoEnderecoDoWhatsapp('https://waba-v2.360dialog.io/messages') === null && problemaNoEnderecoDoWhatsapp('u') === null);
$textosMeta = implode(' | ', array_column(avisosDaConfiguracaoDeEnvio(['WHATSAPP_API_URL' => 'https://graph.facebook.com/v23.0', 'WHATSAPP_TOKEN' => 't',
    'WHATSAPP_TEMPLATE' => 'aviso_escola', 'SMTP_REMETENTE' => 'a@b.br']), 'texto'));
afirmar('diagnóstico: o aviso do endereço da Meta aparece na lista (e o do modelo não, quando há modelo)',
    str_contains($textosMeta, 'ID do número de telefone') && !str_contains($textosMeta, 'WHATSAPP_TEMPLATE'));

afirmar('teste de envio: destino de e-mail válido passa; inválido ou longo demais não',
    destinoDoTeste('email', ' equipe@escola.sp.gov.br ') === 'equipe@escola.sp.gov.br'
    && destinoDoTeste('email', 'sem-arroba') === null
    && destinoDoTeste('email', str_repeat('a', 150) . '@x.br') === null);
afirmar('teste de envio: celular com DDD vira o número do WhatsApp com 55; sem DDD ou canal estranho, não',
    destinoDoTeste('whatsapp', '(11) 99999-1234') === '5511999991234'
    && destinoDoTeste('whatsapp', '99999-1234') === null
    && destinoDoTeste('sms', '11999991234') === null);
afirmar('teste de envio: cada resultado tem a sua explicação (sem provedor diz o que falta; falha mostra o motivo)',
    str_contains(mensagemDoResultadoDoTeste('email', ENVIO_SEM_PROVEDOR, null), 'EMAIL_API_TOKEN')
    && str_contains(mensagemDoResultadoDoTeste('whatsapp', ENVIO_SEM_PROVEDOR, null), 'WHATSAPP_TOKEN')
    && str_contains(mensagemDoResultadoDoTeste('whatsapp', ENVIO_OK, null), 'aceitou')
    && mensagemDoResultadoDoTeste('email', ENVIO_FALHOU, 'e-mail: o provedor recusou (HTTP 403)') === 'e-mail: o provedor recusou (HTTP 403)'
    && str_contains(mensagemDoResultadoDoTeste('email', ENVIO_FALHOU, null), 'recusou'));

// ---------- resumo periódico às famílias ----------
$semana = periodoDoResumo('semanal', '2026-11-23'); // segunda-feira
afirmar('resumo semanal na segunda: a semana anterior inteira (segunda a domingo)',
    $semana === ['inicio' => '2026-11-16', 'fim' => '2026-11-22', 'rotulo' => 'na semana de 16/11 a 22/11', 'chave' => 'semana-2026-11-16']);
afirmar('resumo semanal fora da segunda: não manda', periodoDoResumo('semanal', '2026-11-24') === null);
$mes = periodoDoResumo('mensal', '2026-12-01');
afirmar('resumo mensal no dia 1º: o mês anterior inteiro',
    $mes === ['inicio' => '2026-11-01', 'fim' => '2026-11-30', 'rotulo' => 'em novembro de 2026', 'chave' => 'mes-2026-11']);
afirmar('resumo mensal de janeiro cobre dezembro do ano anterior', periodoDoResumo('mensal', '2027-01-01')['inicio'] === '2026-12-01');
afirmar('resumo mensal fora do dia 1º e resumo desligado: não manda',
    periodoDoResumo('mensal', '2026-11-23') === null && periodoDoResumo('desligado', '2026-11-23') === null && periodoDoResumo('desligado', '2026-12-01') === null);
afirmar('texto do resumo: só o que aconteceu, no singular e no plural',
    mensagemDoResumo('E.E. Exemplo', 'Ana', 'na semana de 16/11 a 22/11', 2, 1)
        === 'E.E. Exemplo: resumo de Ana na semana de 16/11 a 22/11 - 2 entradas atrasadas e 1 saída antecipada. Os detalhes de cada registro estão com a coordenação da escola.'
    && str_contains(mensagemDoResumo('E', 'Bia', 'em novembro de 2026', 0, 3), '- 3 saídas antecipadas.')
    && !str_contains(mensagemDoResumo('E', 'Bia', 'x', 1, 0), 'saída'));
afirmar('agendador: chave certa passa; errada, vazia ou curta demais no servidor, não',
    chaveDoAgendadorConfere('chave-do-agendador-teste', 'chave-do-agendador-teste')
    && !chaveDoAgendadorConfere('chave-do-agendador-teste', 'outra-chave-qualquer-xx')
    && !chaveDoAgendadorConfere('chave-do-agendador-teste', null)
    && !chaveDoAgendadorConfere('curta', 'curta')
    && !chaveDoAgendadorConfere('', ''));

// ---------- encerrar o ano letivo ----------
$turmasAno = [10 => [1, 2, 3], 20 => [4, 5], 30 => [6]];
[$planoAno, $erroAno] = planoDoEncerramento($turmasAno,
    [['id_sala' => 10, 'destino' => 20], ['id_sala' => 20, 'destino' => 30], ['id_sala' => 30, 'destino' => 'concluiu']],
    [['id_aluno' => 2, 'destino' => 'manter'], ['id_aluno' => 5, 'destino' => 'transferido']]);
afirmar('ano letivo: 1º->2º e 2º->3º ao mesmo tempo, quem repete fica e o 3º conclui',
    $erroAno === null
    && $planoAno['mover'] === [1 => 20, 3 => 20, 4 => 30]
    && $planoAno['sair'] === [5 => 'transferido', 6 => 'concluiu']
    && $planoAno['reprovados'] === []);
afirmar('ano letivo: turma sem escolha fica como está', planoDoEncerramento($turmasAno, [['id_sala' => 30, 'destino' => 'concluiu']], [])[0]
    === ['mover' => [], 'sair' => [6 => 'concluiu'], 'reprovados' => []]);
[$planoRepete] = planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 20], ['id_sala' => 20, 'destino' => 'abandonou']],
    [['id_aluno' => 2, 'destino' => 'manter', 'resultado' => 'reprovado'], ['id_aluno' => 3, 'destino' => 20, 'resultado' => 'reprovado']]);
afirmar('ano letivo: quem repetiu fica (ou vai para a turma escolhida) marcado como reprovado; "deixou a escola" é uma saída',
    $planoRepete['mover'] === [1 => 20, 3 => 20] && $planoRepete['reprovados'] === [2, 3]
    && $planoRepete['sair'] === [4 => 'abandonou', 5 => 'abandonou']);
afirmar('ano letivo: só um "repetiu o ano" já é o que mudar',
    planoDoEncerramento($turmasAno, [], [['id_aluno' => 6, 'destino' => 'manter', 'resultado' => 'reprovado']])[0]
    === ['mover' => [], 'sair' => [], 'reprovados' => [6]]);
afirmar('ano letivo: quem sai da escola não "repete o ano"',
    planoDoEncerramento($turmasAno, [], [['id_aluno' => 6, 'destino' => 'transferido', 'resultado' => 'reprovado']])[1] !== null);
afirmar('ano letivo: resultado desconhecido é recusado',
    planoDoEncerramento($turmasAno, [], [['id_aluno' => 6, 'destino' => 'manter', 'resultado' => 'expulso']])[1] !== null);
afirmar('ano letivo: destino só entre as turmas que podem receber (as ativas)',
    planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 40]], [], [10, 20, 30])[1] !== null
    && planoDoEncerramento([10 => [1]], [['id_sala' => 10, 'destino' => 40]], [], [10, 40])[0]['mover'] === [1 => 40]);

$agoraDez = new DateTimeImmutable('2026-12-10 10:00', new DateTimeZone('America/Sao_Paulo'));
$agoraJan = new DateTimeImmutable('2027-01-15 10:00', new DateTimeZone('America/Sao_Paulo'));
$agoraMar = new DateTimeImmutable('2027-03-15 10:00', new DateTimeZone('America/Sao_Paulo'));
afirmar('ano letivo vigente: o do calendário, ou o seguinte ao último encerrado',
    anoLetivoVigente(null, $agoraDez) === 2026 && anoLetivoVigente(2026, $agoraDez) === 2027 && anoLetivoVigente(2025, $agoraJan) === 2027);
afirmar('ano a encerrar: o corrente; em jan/fev, sempre o anterior',
    anoParaEncerrar($agoraDez) === 2026 && anoParaEncerrar($agoraJan) === 2026 && anoParaEncerrar($agoraMar) === 2027
    && anoParaEncerrar(new DateTimeImmutable('2027-02-28 23:59', new DateTimeZone('America/Sao_Paulo'))) === 2026
    && anoParaEncerrar(new DateTimeImmutable('2027-03-01 00:00', new DateTimeZone('America/Sao_Paulo'))) === 2027);
afirmar('lembrete do ano letivo: dezembro ou começo do ano com o anterior aberto, só com alunos ativos',
    lembreteDoAnoLetivo(null, true, $agoraDez) === 2026 && lembreteDoAnoLetivo(2026, true, $agoraDez) === null
    && lembreteDoAnoLetivo(2025, true, $agoraJan) === 2026 && lembreteDoAnoLetivo(2026, true, $agoraJan) === null
    && lembreteDoAnoLetivo(null, true, $agoraMar) === null && lembreteDoAnoLetivo(null, false, $agoraDez) === null);

afirmar('série da turma: os jeitos de escrever das escolas',
    serieDaTurma('6º ano C') === ['serie' => 6, 'letra' => 'C', 'nivel' => 'EF']
    && serieDaTurma('1ª série A') === ['serie' => 1, 'letra' => 'A', 'nivel' => 'EM']
    && serieDaTurma('3ª Série EM A') === ['serie' => 3, 'letra' => 'A', 'nivel' => 'EM']
    && serieDaTurma('1º A') === ['serie' => 1, 'letra' => 'A', 'nivel' => 'EF']
    && serieDaTurma('1ª A') === ['serie' => 1, 'letra' => 'A', 'nivel' => 'EM']
    && serieDaTurma('1A') === ['serie' => 1, 'letra' => 'A', 'nivel' => null]
    && serieDaTurma('9 A') === ['serie' => 9, 'letra' => 'A', 'nivel' => null]
    && serieDaTurma('1º ano B') === ['serie' => 1, 'letra' => 'B', 'nivel' => 'EF']
    && serieDaTurma('2ª Série') === ['serie' => 2, 'letra' => null, 'nivel' => 'EM']);
afirmar('série da turma: nome sem série é null', serieDaTurma('Sala Azul') === null && serieDaTurma('EJA Termo 1') === null
    && serieDaTurma('10º A') === null);
$turmasDaEscolaSugestao = [
    ['id_sala' => 1, 'nome_sala' => '6º A'], ['id_sala' => 2, 'nome_sala' => '7º A'], ['id_sala' => 3, 'nome_sala' => '9º A'],
    ['id_sala' => 4, 'nome_sala' => '1ª Série A'], ['id_sala' => 5, 'nome_sala' => '2ª Série A'], ['id_sala' => 6, 'nome_sala' => '3ª Série A'],
    ['id_sala' => 7, 'nome_sala' => '8º B'], ['id_sala' => 8, 'nome_sala' => 'Sala Azul'],
];
$sugestao = fn(string $nome) => sugestaoDeDestino(['id_sala' => 0, 'nome_sala' => $nome], $turmasDaEscolaSugestao)['destino'];
afirmar('sugestão: próxima série com a mesma letra e do mesmo nível',
    $sugestao('6º A') === 2 && $sugestao('1ª Série A') === 5 && $sugestao('2ª Série A') === 6);
afirmar('sugestão: a 3ª série conclui', $sugestao('3ª Série A') === 'concluiu');
afirmar('sugestão: do 9º ano para a 1ª série do Ensino Médio com a mesma letra', $sugestao('9º A') === 4
    && str_starts_with(sugestaoDeDestino(['id_sala' => 3, 'nome_sala' => '9º A'], $turmasDaEscolaSugestao)['motivo'], 'Do 9º ano para a 1ª série do Ensino Médio'));
$sugestao9B = sugestaoDeDestino(['id_sala' => 9, 'nome_sala' => '9º B'], $turmasDaEscolaSugestao);
afirmar('sugestão: com Ensino Médio mas sem a 1ª série da mesma letra, a gestão escolhe',
    $sugestao9B['destino'] === null && str_contains($sugestao9B['motivo'], 'Ensino Médio'));
$soFundamental = [['id_sala' => 1, 'nome_sala' => '8º A'], ['id_sala' => 2, 'nome_sala' => '9º A']];
afirmar('sugestão: escola sem Ensino Médio, o 9º ano conclui',
    sugestaoDeDestino(['id_sala' => 2, 'nome_sala' => '9º A'], $soFundamental)['destino'] === 'concluiu');afirmar('sugestão: sem a turma seguinte, ou sem série no nome, a gestão escolhe',
    $sugestao('7º A') === null && $sugestao('8º B') === null && $sugestao('Sala Azul') === null
    && str_contains(sugestaoDeDestino(['id_sala' => 8, 'nome_sala' => 'Sala Azul'], $turmasDaEscolaSugestao)['motivo'], 'série'));
afirmar('sugestão: escola que só escreve "1A", "2A", "3A": a última conclui',
    sugestaoDeDestino(['id_sala' => 3, 'nome_sala' => '3A'], [['id_sala' => 1, 'nome_sala' => '1A'], ['id_sala' => 2, 'nome_sala' => '2A'],
        ['id_sala' => 3, 'nome_sala' => '3A']])['destino'] === 'concluiu'
    && sugestaoDeDestino(['id_sala' => 1, 'nome_sala' => '1A'], [['id_sala' => 1, 'nome_sala' => '1A'], ['id_sala' => 2, 'nome_sala' => '2A']])['destino'] === 2);

// ---------- ordem das séries no fim do ano ----------
$nomesOrdem = [1 => '1º ANO A', 2 => '2º ANO A', 3 => '3º ANO A', 4 => '2º ANO B', 5 => '9º ANO A', 6 => '1ª Série A',
    7 => '3ª Série A', 8 => 'Sala Azul', 9 => '1º ANO B'];
$ordem = fn(int $origem, $destino, bool $repetiu = false, ?string $aluno = null) => erroNaOrdemDasSeries($origem, $destino, $repetiu, $nomesOrdem, $aluno);
afirmar('ordem das séries: quem passou vai para a série seguinte, de qualquer letra',
    $ordem(1, 2) === null && $ordem(1, 4) === null && $ordem(2, 3) === null);
afirmar('ordem das séries: do 9º ano para a 1ª série do Ensino Médio', $ordem(5, 6) === null && $ordem(5, 7) !== null);
afirmar('ordem das séries: pular série é recusado, com a turma e a série seguinte na mensagem',
    str_contains((string) $ordem(1, 3), 'turma 1º ANO A') && str_contains((string) $ordem(1, 3), 'série seguinte (2º ano)')
    && str_contains((string) $ordem(1, 3), '3º ANO A'));
afirmar('ordem das séries: voltar de série é recusado', $ordem(3, 2) !== null && $ordem(3, 1) !== null && $ordem(2, 9) !== null);
afirmar('ordem das séries: quem passou não vai para outra turma da mesma série', $ordem(1, 9) !== null);
afirmar('ordem das séries: quem passou não fica na turma quando a escola tem a série seguinte (nem "para ela mesma")',
    str_contains((string) $ordem(1, 'manter'), 'série seguinte (2º ano)') && $ordem(1, 1) !== null && $ordem(5, 'manter') !== null);
afirmar('ordem das séries: sem a série seguinte na escola, a turma pode ficar (e ser renomeada)',
    $ordem(3, 'manter') === null && $ordem(7, 'manter') === null);
afirmar('ordem das séries: quem repetiu fica na mesma série, em qualquer turma dela',
    $ordem(1, 'manter', true) === null && $ordem(1, 9, true) === null && $ordem(1, 1, true) === null
    && str_contains((string) $ordem(1, 2, true, 'BETO'), 'BETO (1º ANO A) repetiu o ano') && $ordem(3, 2, true) !== null);
afirmar('ordem das séries: só conclui quem está na última série',
    $ordem(5, 'concluiu') === null && $ordem(7, 'concluiu') === null
    && str_contains((string) $ordem(1, 'concluiu'), 'última série') && $ordem(6, 'concluiu') !== null);
afirmar('ordem das séries: transferido e "deixou a escola" valem de qualquer série',
    $ordem(1, 'transferido') === null && $ordem(6, 'abandonou') === null);
afirmar('ordem das séries: nome sem série (de um lado ou do outro) aceita qualquer destino',
    $ordem(1, 8) === null && $ordem(8, 3) === null && $ordem(8, 'concluiu') === null && $ordem(8, 'manter') === null
    && $ordem(8, 1, true) === null);
afirmar('ordem das séries: a mensagem de um aluno diz o nome dele e a turma',
    str_starts_with((string) $ordem(1, 3, false, 'ANA SILVA'), 'ANA SILVA (1º ANO A) passou de ano: só pode ir'));
$nomesSemEtapa = [11 => '1A', 12 => '2A', 13 => '3A', 14 => '3H', 15 => '2B'];
afirmar('ordem das séries: escola que escreve "1A".."3H": 1 -> 2 -> 3, e a 3ª conclui',
    erroNaOrdemDasSeries(11, 12, false, $nomesSemEtapa) === null && erroNaOrdemDasSeries(11, 15, false, $nomesSemEtapa) === null
    && erroNaOrdemDasSeries(11, 13, false, $nomesSemEtapa) !== null && erroNaOrdemDasSeries(13, 12, false, $nomesSemEtapa) !== null
    && erroNaOrdemDasSeries(13, 'concluiu', false, $nomesSemEtapa) === null && erroNaOrdemDasSeries(14, 'concluiu', false, $nomesSemEtapa) === null
    && erroNaOrdemDasSeries(12, 'concluiu', false, $nomesSemEtapa) !== null && erroNaOrdemDasSeries(12, 15, true, $nomesSemEtapa) === null);
afirmar('ordem das séries: "3°A" e "1º ANO A" (jeitos da produção) também são lidos',
    erroNaOrdemDasSeries(1, 2, false, [1 => '2°A', 2 => '3°A']) === null && erroNaOrdemDasSeries(2, 1, false, [1 => '2°A', 2 => '3°A']) !== null);
afirmar('ordem das séries: com a 4ª série (curso técnico), a 3ª passa e a 4ª conclui',
    erroNaOrdemDasSeries(1, 'concluiu', false, [1 => '3ª série A', 2 => '4ª série A']) !== null
    && erroNaOrdemDasSeries(1, 2, false, [1 => '3ª série A', 2 => '4ª série A']) === null
    && erroNaOrdemDasSeries(2, 'concluiu', false, [1 => '3ª série A', 2 => '4ª série A']) === null);
$fundamentalCompleto = [1 => '1º ano A', 2 => '2º ano A', 3 => '3º ano A', 4 => '4º ano A', 5 => '5º ano A', 6 => '6º ano A',
    7 => '7º ano A', 8 => '8º ano A', 9 => '9º ano A'];
afirmar('ordem das séries: "9A" (sem etapa) vai para a 1ª série do Ensino Médio; no Fundamental completo, o 9º ano não volta para o 1º ano',
    erroNaOrdemDasSeries(1, 2, false, [1 => '9A', 2 => '1ª Série A']) === null
    && str_contains((string) erroNaOrdemDasSeries(9, 1, false, $fundamentalCompleto), 'série seguinte (1ª série do Ensino Médio)')
    && erroNaOrdemDasSeries(9, 'manter', false, $fundamentalCompleto) === null);
$semEtapaAte9 = [1 => '1A', 2 => '2A', 3 => '3A', 4 => '4A', 5 => '5A', 6 => '6A', 7 => '7A', 8 => '8A', 9 => '9A'];
afirmar('ordem das séries: escola "1A".."9A": o 9A não volta para o 1A, pode ficar ou concluir',
    erroNaOrdemDasSeries(9, 1, false, $semEtapaAte9) !== null && erroNaOrdemDasSeries(9, 'manter', false, $semEtapaAte9) === null
    && erroNaOrdemDasSeries(9, 'concluiu', false, $semEtapaAte9) === null && erroNaOrdemDasSeries(8, 9, false, $semEtapaAte9) === null);
$medioComGrau = [1 => '1°A', 2 => '2°A', 3 => '3°A'];
$medioComAno = [1 => '1º ANO A', 2 => '2º ANO A', 3 => '3º ANO A'];
afirmar('ordem das séries: Ensino Médio escrito "1°A".."3°A" ou "1º ANO A".."3º ANO A": a 3ª conclui, as outras não',
    erroNaOrdemDasSeries(3, 'concluiu', false, $medioComGrau) === null && erroNaOrdemDasSeries(3, 'concluiu', false, $medioComAno) === null
    && erroNaOrdemDasSeries(2, 'concluiu', false, $medioComGrau) !== null && erroNaOrdemDasSeries(1, 'concluiu', false, $medioComAno) !== null
    && erroNaOrdemDasSeries(2, 3, false, $medioComGrau) === null && erroNaOrdemDasSeries(3, 1, false, $medioComAno) !== null);
$fundamentalIIeMedio = [6 => '6º ANO A', 7 => '7º ANO A', 8 => '8º ANO A', 9 => '9º ANO A', 1 => '1º ANO A', 2 => '2º ANO A', 3 => '3º ANO A'];
afirmar('ordem das séries: 6º ao 9º ano com o Médio escrito "1º ANO": o 9º vai para o 1º ANO e o 3º ANO conclui',
    erroNaOrdemDasSeries(9, 1, false, $fundamentalIIeMedio) === null && erroNaOrdemDasSeries(9, 'manter', false, $fundamentalIIeMedio) !== null
    && erroNaOrdemDasSeries(3, 'concluiu', false, $fundamentalIIeMedio) === null && erroNaOrdemDasSeries(9, 2, false, $fundamentalIIeMedio) !== null);
$fundamentalEMedioSemEtapa = [8 => '8º ano A', 9 => '9º ano A', 1 => '1A', 2 => '2A', 3 => '3A'];
afirmar('ordem das séries: 8º e 9º ano com o Médio "1A".."3A": o 9º vai para o 1A e o 3A conclui',
    erroNaOrdemDasSeries(9, 1, false, $fundamentalEMedioSemEtapa) === null
    && erroNaOrdemDasSeries(3, 'concluiu', false, $fundamentalEMedioSemEtapa) === null
    && erroNaOrdemDasSeries(2, 'concluiu', false, $fundamentalEMedioSemEtapa) !== null);
$ate5 = [1 => '1º ano A', 2 => '2º ano A', 3 => '3º ano A', 4 => '4º ano A', 5 => '5º ano A'];
afirmar('ordem das séries: escola que vai até o 5º ano: o 5º conclui, o 4º não',
    erroNaOrdemDasSeries(5, 'concluiu', false, $ate5) === null && erroNaOrdemDasSeries(4, 'concluiu', false, $ate5) !== null);
afirmar('séries da escola: o "1º ano" só é Médio sem 4º/5º ano e sem turma escrita como Médio',
    seriesDaEscola($medioComAno)[1]['nivel'] === 'EM' && seriesDaEscola($fundamentalCompleto)[1]['nivel'] === 'EF'
    && seriesDaEscola([1 => '1º ANO A', 2 => '1ª Série A'])[1]['nivel'] === 'EF' && seriesDaEscola([1 => 'Sala Azul']) === []);
afirmar('podeConcluir: com uma série acima na escola, não (mesmo sem a seguinte)',
    !podeConcluir(serieDaTurma('1ª Série A'), [serieDaTurma('1ª Série A'), serieDaTurma('3ª Série A')])
    && podeConcluir(serieDaTurma('5º ano A'), [serieDaTurma('4º ano A'), serieDaTurma('5º ano A')]));
afirmar('sugestão: "3°A" do Médio conclui; "9A" na escola "1A".."9A" não volta para o 1A; o 5º ano sem 6º deixa a gestão escolher',
    sugestaoDeDestino(['id_sala' => 3, 'nome_sala' => '3°A'], [['id_sala' => 1, 'nome_sala' => '1°A'], ['id_sala' => 3, 'nome_sala' => '3°A']])['destino'] === 'concluiu'
    && sugestaoDeDestino(['id_sala' => 9, 'nome_sala' => '9A'], [['id_sala' => 1, 'nome_sala' => '1A'], ['id_sala' => 5, 'nome_sala' => '5A'],
        ['id_sala' => 9, 'nome_sala' => '9A']])['destino'] === 'concluiu'
    && sugestaoDeDestino(['id_sala' => 5, 'nome_sala' => '5º ano A'], [['id_sala' => 4, 'nome_sala' => '4º ano A'], ['id_sala' => 5, 'nome_sala' => '5º ano A']])['destino'] === null
    && str_contains(sugestaoDeDestino(['id_sala' => 5, 'nome_sala' => '5º ano A'], [['id_sala' => 5, 'nome_sala' => '5º ano A']])['motivo'], 'concluíram'));
afirmar('sugestão: do 9º ANO A para o 1º ANO A quando o Médio é escrito "1º ANO"',
    sugestaoDeDestino(['id_sala' => 9, 'nome_sala' => '9º ANO A'], [['id_sala' => 8, 'nome_sala' => '8º ANO A'], ['id_sala' => 9, 'nome_sala' => '9º ANO A'],
        ['id_sala' => 1, 'nome_sala' => '1º ANO A']])['destino'] === 1);
afirmar('última série: 9º ano, 3ª série e, sem etapa, a maior da escola',
    eUltimaSerie(serieDaTurma('9º A'), []) && !eUltimaSerie(serieDaTurma('5º A'), [serieDaTurma('5º A')])
    && eUltimaSerie(serieDaTurma('3ª A'), [serieDaTurma('1ª A')]) && eUltimaSerie(serieDaTurma('2A'), [serieDaTurma('1A'), serieDaTurma('2A')])
    && !eUltimaSerie(serieDaTurma('2A'), [serieDaTurma('3A')]));

$alunosOrdem = [1 => [101, 102], 2 => [201], 3 => [301], 4 => [], 5 => [501], 6 => [], 7 => [701], 8 => [801], 9 => []];
$nomesAlunosOrdem = [101 => 'ANA', 102 => 'BETO', 201 => 'CAIO', 301 => 'DAVI', 501 => 'EVA', 701 => 'FABI', 801 => 'GIL'];
$planoOrdem = fn(array $turmas, array $excecoes = []) => planoDoEncerramento($alunosOrdem, $turmas, $excecoes, null, $nomesOrdem, $nomesAlunosOrdem);
[$planoBom, $erroBom] = $planoOrdem(
    [['id_sala' => 1, 'destino' => 2], ['id_sala' => 2, 'destino' => 3], ['id_sala' => 5, 'destino' => 6], ['id_sala' => 7, 'destino' => 'concluiu'],
        ['id_sala' => 8, 'destino' => 1]],
    [['id_aluno' => 102, 'destino' => 9, 'resultado' => 'reprovado']]);
afirmar('plano na ordem das séries: 1º -> 2º, 2º -> 3º, 9º -> 1ª série, 3ª série conclui, quem repetiu vai para o 1º B',
    $erroBom === null && $planoBom['mover'] === [101 => 2, 102 => 9, 201 => 3, 501 => 6, 801 => 1]
    && $planoBom['sair'] === [701 => 'concluiu'] && $planoBom['reprovados'] === [102]);
afirmar('plano na ordem das séries: turma pulando série é recusada com o nome da turma',
    str_contains((string) $planoOrdem([['id_sala' => 1, 'destino' => 3]])[1], '1º ANO A'));
afirmar('plano na ordem das séries: aluno voltando de série é recusado com o nome dele',
    str_contains((string) $planoOrdem([['id_sala' => 1, 'destino' => 2]], [['id_aluno' => 301, 'destino' => 1]])[1], 'DAVI (3º ANO A)'));
afirmar('plano na ordem das séries: "aprovado" vale como passou de ano; repetiu indo para a série seguinte, não',
    $planoOrdem([], [['id_aluno' => 101, 'destino' => 9, 'resultado' => 'aprovado']])[1] !== null
    && str_contains((string) $planoOrdem([], [['id_aluno' => 101, 'destino' => 2, 'resultado' => 'reprovado']])[1], 'ANA (1º ANO A) repetiu'));
afirmar('plano na ordem das séries: a escolha da turma não é conferida quando todos os alunos dela têm exceção',
    $planoOrdem([['id_sala' => 1, 'destino' => 3]], [['id_aluno' => 101, 'destino' => 2], ['id_aluno' => 102, 'destino' => 'manter', 'resultado' => 'reprovado']])[1] === null);
afirmar('plano na ordem das séries: concluir fora da última série é recusado', $planoOrdem([['id_sala' => 2, 'destino' => 'concluiu']])[1] !== null);
afirmar('plano sem os nomes das turmas: não confere as séries (como antes)',
    planoDoEncerramento($alunosOrdem, [['id_sala' => 1, 'destino' => 3]], [])[1] === null);

afirmar('nome de aluno: maiúsculas com acento, sem espaço sobrando',
    nomeDeAlunoPadronizado("  joão  da conceição ") === 'JOÃO DA CONCEIÇÃO'
    && nomeDeAlunoPadronizado("kleberson duarte\tsantos") === 'KLEBERSON DUARTE SANTOS'
    && nomeDeAlunoPadronizado('ÂNGELA Müller') === 'ÂNGELA MÜLLER');
afirmar('histórico do aluno: só o que tem, com "e" no fim',
    resumoDoHistorico(['atrasos' => 3, 'saidas' => 1, 'alertas' => 2]) === '3 entradas atrasadas, 1 saída antecipada e 2 alertas'
    && resumoDoHistorico(['presencas' => 1]) === '1 presença'
    && resumoDoHistorico(['atrasos' => 0]) === 'nada');
afirmar('ano letivo: nada a mudar é recusado', planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 'manter']], [])[1] !== null);
afirmar('ano letivo: mandar a turma para ela mesma não muda ninguém', planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 10]], [])[1] !== null);
afirmar('ano letivo: turma de outra escola é recusada', planoDoEncerramento($turmasAno, [['id_sala' => 99, 'destino' => 'concluiu']], [])[1] !== null);
afirmar('ano letivo: destino para turma de outra escola é recusado', planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 99]], [])[1] !== null);
afirmar('ano letivo: destino em texto estranho é recusado', planoDoEncerramento($turmasAno, [['id_sala' => 10, 'destino' => 'apagar']], [])[1] !== null);
afirmar('ano letivo: exceção de aluno que não é ativo da escola é recusada',
    planoDoEncerramento($turmasAno, [['id_sala' => 30, 'destino' => 'concluiu']], [['id_aluno' => 77, 'destino' => 'manter']])[1] !== null);
afirmar('ano letivo: id em texto não vale ("10" não é a turma 10)', planoDoEncerramento($turmasAno, [['id_sala' => '10', 'destino' => 'concluiu']], [])[1] !== null);

// ---------- envio pelos canais do BioFrequência (migração 026) ----------
afirmar('nome para exibir: Title Case com da/de/do/dos/e em minúsculas', nomeParaExibicao('  JOÃO DA SILVA E  SOUZA ') === 'João da Silva e Souza'
    && nomeParaExibicao('ANA-MARIA DOS SANTOS') === 'Ana-Maria dos Santos' && nomeParaExibicao('DE PAULA') === 'De Paula');
afirmar('assunto do aviso: "Aviso da <Escola>: <Aluno>"', assuntoDoAviso('E.E. Maria Nilde', 'CARLA TESTE DE SOUZA') === 'Aviso da E.E. Maria Nilde: Carla Teste de Souza');
afirmar('remetente: nome com ponto vai entre aspas', remetenteFormatado('E.E. Maria', 'a@b.test') === '"E.E. Maria" <a@b.test>');
afirmar('remetente: nome simples sem aspas', remetenteFormatado('Escola Maria', 'a@b.test') === 'Escola Maria <a@b.test>');
afirmar('remetente: sem nome, só o e-mail; quebra de linha e < > saem do nome', remetenteFormatado(null, 'a@b.test') === 'a@b.test'
    && remetenteFormatado("Escola\n<X>", 'a@b.test') === 'Escola X <a@b.test>');
afirmar('Brevo: nome entre aspas vira o nome do remetente',
    pedidoDeEmail('brevo', 'k', '"E.E. Maria" <a@b.test>', 'x@y.test', 's', 't')['corpo']['sender'] === ['name' => 'E.E. Maria', 'email' => 'a@b.test']);
$corpoModelo = corpoWhatsapp('5511999990001', "Linha 1\nLinha 2", 'aviso_escola', 'pt_BR');
afirmar('WhatsApp: modelo e idioma, texto numa linha', $corpoModelo['type'] === 'template'
    && $corpoModelo['template']['name'] === 'aviso_escola' && $corpoModelo['template']['language']['code'] === 'pt_BR'
    && $corpoModelo['template']['components'][0]['parameters'][0]['text'] === 'Linha 1 Linha 2');
afirmar('WhatsApp: o rodapé diz de quem é, que o número não lê respostas, a política e como sair',
    comRodapeDoWhatsapp("Aviso.\n", 'E.E. Teste') === "Aviso.\n\nEnviado por E.E. Teste via BioFrequência. Este número não recebe respostas: "
    . 'para falar com a escola (ou pedir a exclusão dos seus dados), use o contato dela. Privacidade: ' . urlDaPoliticaDePrivacidade()
    . '. Para não receber mais mensagens por aqui, responda SAIR.');
$emailAviso = emailDoAviso('E.E. <Teste>', "Primeiro parágrafo.\nLinha 2.\n\nSegundo & último.", true, '#0a7d33');
afirmar('e-mail do aviso: texto com o rodapé "Enviado por <Escola> via BioFrequência"',
    str_starts_with($emailAviso['texto'], "Primeiro parágrafo.\nLinha 2.\n\nSegundo & último.\n\n--\nEnviado por E.E. <Teste> via BioFrequência.\nPara falar com a escola, é só responder este e-mail.\n\n"));
afirmar('e-mail do aviso: o rodapé diz por que recebe, que a escola é a controladora, a política e como pedir exclusão',
    str_contains($emailAviso['texto'], 'responsável por um(a) aluno(a) da E.E. <Teste>') && str_contains($emailAviso['texto'], 'A escola é a controladora')
    && str_contains($emailAviso['texto'], 'Política de privacidade: ' . urlDaPoliticaDePrivacidade())
    && str_contains($emailAviso['texto'], 'correção ou exclusão dos seus dados, fale com a escola'));
afirmar('e-mail do aviso: HTML com o nome e a cor da escola no cabeçalho, parágrafos e tudo escapado',
    str_contains($emailAviso['html'], 'background:#0a7d33') && str_contains($emailAviso['html'], 'E.E. &lt;Teste&gt;</td>')
    && substr_count($emailAviso['html'], '<p style') === 2 && str_contains($emailAviso['html'], 'Primeiro parágrafo.<br>')
    && str_contains($emailAviso['html'], 'Segundo &amp; último.') && str_contains($emailAviso['html'], 'via BioFrequência.<br>'));
afirmar('e-mail do aviso: cor inválida cai na padrão; sem e-mail para respostas, diz para usar o contato da escola',
    str_contains(emailDoAviso('E', 'Oi', false, 'red;x:1')['html'], 'background:' . COR_PADRAO_DO_EMAIL)
    && str_contains(emailDoAviso('E', 'Oi', false)['texto'], 'use o contato dela.')
    && str_ends_with(emailDoAviso('E', 'Oi', false)['texto'], 'Para não receber mais estes e-mails, peça à escola.'));
// O CI define EMAIL_AVISOS_* no ambiente do job: aqui o teste parte sem elas.
foreach (['EMAIL_AVISOS_API_URL', 'EMAIL_AVISOS_API_TOKEN', 'EMAIL_AVISOS_REMETENTE'] as $variavel) {
    putenv($variavel);
}
putenv('EMAIL_API_URL=https://api.brevo.com/v3/smtp/email');
putenv('EMAIL_API_TOKEN=token-conta');
putenv('EMAIL_REMETENTE=BioFrequência <conta@bio.test>');
afirmar('e-mail dos avisos: sem EMAIL_AVISOS_*, usa a conta do sistema', provedorHttpDeEmail(true) === provedorHttpDeEmail()
    && provedorHttpDeEmail()['remetente'] === 'BioFrequência <conta@bio.test>' && emailConfigurado(true));
putenv('EMAIL_AVISOS_REMETENTE=Avisos <avisos@bio.test>');
putenv('EMAIL_AVISOS_API_TOKEN=token-avisos');
afirmar('e-mail dos avisos: EMAIL_AVISOS_* vale para os avisos; a conta continua com EMAIL_*',
    provedorHttpDeEmail(true) === ['url' => 'https://api.brevo.com/v3/smtp/email', 'token' => 'token-avisos', 'remetente' => 'Avisos <avisos@bio.test>']
    && provedorHttpDeEmail()['token'] === 'token-conta' && remetenteDoSistema() === 'avisos@bio.test');
foreach (['EMAIL_API_URL', 'EMAIL_API_TOKEN', 'EMAIL_REMETENTE', 'EMAIL_AVISOS_REMETENTE', 'EMAIL_AVISOS_API_TOKEN'] as $variavel) {
    putenv($variavel);
}
afirmar('e-mail: sem provedor nenhum, não configurado', provedorHttpDeEmail(true) === null && !emailConfigurado(true));
afirmar('descadastro: celular com e sem o nono dígito casam', hashesDoTelefone('5511987654321') === [hash('sha256', '5511987654321'), hash('sha256', '551187654321')]
    && hashesDoTelefone('551187654321') === [hash('sha256', '551187654321'), hash('sha256', '5511987654321')]
    && hashesDoTelefone('551132654321') === [hash('sha256', '551132654321')]);
afirmar('descadastro: guarda só o hash dos dígitos', hashDoTelefone('+55 (11) 99999-0001') === hash('sha256', '5511999990001'));
$segredoMeta = 'segredo-do-app';
$corpoMeta = '{"entry":[]}';
afirmar('webhook: assinatura da Meta confere (sha256=HMAC do corpo)',
    assinaturaDoWebhookValida($corpoMeta, 'sha256=' . hash_hmac('sha256', $corpoMeta, $segredoMeta), $segredoMeta)
    && assinaturaDoWebhookValida($corpoMeta, 'SHA256=' . strtoupper(hash_hmac('sha256', $corpoMeta, $segredoMeta)), $segredoMeta));
afirmar('webhook: assinatura errada, ausente, sem prefixo ou sem segredo é recusada',
    !assinaturaDoWebhookValida($corpoMeta, 'sha256=' . hash_hmac('sha256', $corpoMeta . ' ', $segredoMeta), $segredoMeta)
    && !assinaturaDoWebhookValida($corpoMeta, null, $segredoMeta) && !assinaturaDoWebhookValida($corpoMeta, hash_hmac('sha256', $corpoMeta, $segredoMeta), $segredoMeta)
    && !assinaturaDoWebhookValida($corpoMeta, 'sha256=' . hash_hmac('sha256', $corpoMeta, ''), ''));
afirmar('webhook: a confirmação do endereço devolve o challenge só com o token certo',
    desafioDoWebhook(['hub_mode' => 'subscribe', 'hub_verify_token' => 'tk', 'hub_challenge' => '123'], 'tk') === '123'
    && desafioDoWebhook(['hub_mode' => 'subscribe', 'hub_verify_token' => 'x', 'hub_challenge' => '123'], 'tk') === null
    && desafioDoWebhook(['hub_mode' => 'outro', 'hub_verify_token' => 'tk', 'hub_challenge' => '123'], 'tk') === null
    && desafioDoWebhook(['hub_mode' => 'subscribe', 'hub_verify_token' => '', 'hub_challenge' => '1'], '') === null);
afirmar('webhook: SAIR, sair!, Parar. pedem descadastro; frase com sair não', pedidoDeDescadastro(' SAIR ') && pedidoDeDescadastro('sair!')
    && pedidoDeDescadastro('Parar.') && pedidoDeDescadastro('stop') && !pedidoDeDescadastro('quero sair da lista') && !pedidoDeDescadastro('Obrigado'));
$eventoMeta = ['entry' => [['changes' => [['value' => ['messages' => [
    ['from' => '5511999990001', 'type' => 'text', 'text' => ['body' => 'Sair']],
    ['from' => '5511999990002', 'type' => 'text', 'text' => ['body' => 'Obrigada!']],
    ['from' => '5511999990003', 'type' => 'button', 'button' => ['text' => 'PARAR']],
    ['from' => '5511999990001', 'type' => 'text', 'text' => ['body' => 'SAIR']],
    ['from' => '5511999990004', 'type' => 'image'],
]]]]]]];
afirmar('webhook: os telefones que pediram para sair (texto e botão), sem repetir',
    telefonesQuePediramParaSair($eventoMeta) === ['5511999990001', '5511999990003'] && telefonesQuePediramParaSair(['entry' => 'x']) === []);
afirmar('recusa: domínio não verificado explicado em português', str_contains(motivoDaFalhaDoProvedor(403,
    json_encode(['message' => 'The biofrequencia.vercel.app domain is not verified. Please, add and verify your domain.']), 'e-mail'), 'domínio do remetente não está verificado'));
afirmar('recusa: token da Meta vencido explicado', str_contains(motivoDaFalhaDoProvedor(401,
    json_encode(['error' => ['message' => 'Error validating access token', 'code' => 190]]), 'WhatsApp'), 'token do WhatsApp'));
afirmar('recusa: desconhecida fica só com o código e a mensagem', motivoDaFalhaDoProvedor(500, json_encode(['message' => 'boom']), 'e-mail') === 'e-mail: o provedor recusou (HTTP 500) - boom');
afirmar('diagnóstico: Brevo com remetente Gmail avisa do @brevosend.com', str_contains(implode(' ', array_column(avisosDaConfiguracaoDeEnvio([
    'EMAIL_API_URL' => 'https://api.brevo.com/v3/smtp/email', 'EMAIL_API_TOKEN' => 'k', 'EMAIL_REMETENTE' => 'Escola <escola@gmail.com>']), 'texto')), 'brevosend.com'));
afirmar('diagnóstico: WhatsApp sem o webhook avisa que o SAIR não é tratado', str_contains(implode(' ', array_column(avisosDaConfiguracaoDeEnvio([
    'WHATSAPP_API_URL' => 'https://graph.facebook.com/v23.0/123/messages', 'WHATSAPP_TOKEN' => 't', 'WHATSAPP_TEMPLATE' => 'aviso']), 'texto')), 'SAIR'));

// ---------- contato comercial do site (migração 017) ----------
$contatoBase = ['nome' => 'Ana Lima', 'email' => 'ana@escola.test', 'mensagem' => 'Quero conhecer o sistema.', 'consentimento' => true, 'site' => ''];
$lerContato = fn(array $mudancas) => lerContatoComercial(array_merge($contatoBase, $mudancas));
[$contatoLido, $erroContato] = $lerContato([
    'nome' => "  Ana \t Lima ", 'email' => ' Ana@Escola.TEST ', 'telefone' => '(11) 98888-7777',
    'escola' => ' E.E. Helen  Keller ', 'cargo' => '', 'mensagem' => "Linha 1\r\nLinha 2\0 com tudo certo.",
]);
afirmar('contato: campos válidos são arrumados (espaços, e-mail em minúsculas, telefone só dígitos)', $erroContato === null
    && $contatoLido['nome'] === 'Ana Lima' && $contatoLido['email'] === 'ana@escola.test' && $contatoLido['telefone'] === '11988887777'
    && $contatoLido['escola'] === 'E.E. Helen Keller' && $contatoLido['cargo'] === null);
afirmar('contato: a mensagem guarda as quebras de linha e perde os caracteres de controle', ($contatoLido['mensagem'] ?? '') === "Linha 1\nLinha 2 com tudo certo.");
afirmar('contato: sem os opcionais, eles ficam null', ($lerContato([])[0] ?? null) !== null
    && $lerContato([])[0]['telefone'] === null && $lerContato([])[0]['escola'] === null && $lerContato([])[0]['cargo'] === null);
$campoDoErro = fn(array $mudancas) => $lerContato($mudancas)[2];
afirmar('contato: nome com 1 caractere ou mais de 120 é recusado', $campoDoErro(['nome' => 'A']) === 'nome'
    && $campoDoErro(['nome' => str_repeat('a', 121)]) === 'nome' && $campoDoErro(['nome' => str_repeat('á', 120)]) === null);
afirmar('contato: nome que não é texto é recusado', $campoDoErro(['nome' => ['Ana']]) === 'nome' && $campoDoErro(['nome' => null]) === 'nome');
afirmar('contato: e-mail inválido ou com mais de 150 caracteres é recusado', $campoDoErro(['email' => 'ana@']) === 'email'
    && $campoDoErro(['email' => str_repeat('a', 140) . '@escola.test']) === 'email' && $campoDoErro(['email' => 5]) === 'email');
afirmar('contato: telefone com 10 ou 11 dígitos passa; 9, 12 ou letras não', $campoDoErro(['telefone' => '1133334444']) === null
    && $campoDoErro(['telefone' => '113333444']) === 'telefone' && $campoDoErro(['telefone' => '+55 11 98888-7777']) === 'telefone'
    && $campoDoErro(['telefone' => 'sem telefone']) === 'telefone' && $campoDoErro(['telefone' => 11988887777]) === 'telefone');
afirmar('contato: telefone vazio ou null fica de fora', $campoDoErro(['telefone' => '  ']) === null && $campoDoErro(['telefone' => null]) === null);
afirmar('contato: escola até 150 e cargo até 80 caracteres', $campoDoErro(['escola' => str_repeat('e', 150), 'cargo' => str_repeat('c', 80)]) === null
    && $campoDoErro(['escola' => str_repeat('e', 151)]) === 'escola' && $campoDoErro(['cargo' => str_repeat('c', 81)]) === 'cargo');
afirmar('contato: mensagem de 10 a 2000 caracteres', $campoDoErro(['mensagem' => 'curta']) === 'mensagem'
    && $campoDoErro(['mensagem' => str_repeat('m', 2001)]) === 'mensagem' && $campoDoErro(['mensagem' => str_repeat('m', 2000)]) === null);
afirmar('contato: consentimento precisa ser exatamente true', $campoDoErro(['consentimento' => 'true']) === 'consentimento'
    && $campoDoErro(['consentimento' => 1]) === 'consentimento' && $campoDoErro(['consentimento' => false]) === 'consentimento'
    && lerContatoComercial(array_diff_key($contatoBase, ['consentimento' => 0]))[1] === MENSAGEM_CONTATO_SEM_CONSENTIMENTO);
afirmar('contato: as mensagens de erro dizem o campo', str_contains((string) $lerContato(['nome' => ''])[1], 'nome')
    && str_contains((string) $lerContato(['email' => 'x'])[1], 'e-mail') && str_contains((string) $lerContato(['telefone' => '1'])[1], 'Telefone')
    && str_contains((string) $lerContato(['cargo' => str_repeat('c', 81)])[1], 'cargo') && str_contains((string) $lerContato(['mensagem' => ''])[1], 'mensagem'));
afirmar('contato: campo "site" vazio ou ausente é de pessoa', !contatoPareceRobo(['site' => '']) && !contatoPareceRobo(['site' => '  '])
    && !contatoPareceRobo([]) && !contatoPareceRobo(['site' => null]));
afirmar('contato: campo "site" preenchido é robô', contatoPareceRobo(['site' => 'https://spam.example'])
    && contatoPareceRobo(['site' => 0]) && contatoPareceRobo(['site' => false]) && contatoPareceRobo(['site' => ['x']]));
afirmar('contato: até 4 mensagens da rede na hora e 99 no dia ainda passam', !contatoPassouDoLimite(4, 99));
afirmar('contato: a 6ª da mesma rede na hora é recusada', contatoPassouDoLimite(5, 5));
afirmar('contato: com 100 no dia ninguém mais envia', contatoPassouDoLimite(0, 100));
$servidorComProxy = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 10.1.2.3'];
afirmar('contato: com CONFIAR_PROXY, vale o último IP do X-Forwarded-For (o que o balanceador acrescentou; o começo pode ser forjado)',
    ipDoVisitante($servidorComProxy, true) === '10.1.2.3'
    && ipDoVisitante(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '1.2.3.4, 203.0.113.9'], true) === '203.0.113.9');
afirmar('contato: sem CONFIAR_PROXY, o X-Forwarded-For é ignorado', ipDoVisitante($servidorComProxy, false) === '10.0.0.1');
afirmar('contato: X-Forwarded-For inválido cai no REMOTE_ADDR', ipDoVisitante(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => 'lixo'], true) === '10.0.0.1'
    && ipDoVisitante(['REMOTE_ADDR' => '10.0.0.1'], true) === '10.0.0.1' && ipDoVisitante([], false) === '0.0.0.0');
afirmar('contato: IPv6 no X-Forwarded-For também vale', ipDoVisitante(['HTTP_X_FORWARDED_FOR' => '2001:db8::1'], true) === '2001:db8::1');
$hashContato = hashDoIpDoContato('203.0.113.9', 'segredo-de-teste');
afirmar('contato: o hash do IP tem 64 caracteres hexadecimais e não contém o IP', preg_match('/^[0-9a-f]{64}$/', $hashContato) === 1
    && !str_contains($hashContato, '203.0.113.9'));
afirmar('contato: o hash depende do segredo e não é o SHA-256 puro do IP', $hashContato !== hashDoIpDoContato('203.0.113.9', 'outro-segredo')
    && $hashContato !== hash('sha256', '203.0.113.9') && $hashContato === hashDoIpDoContato('203.0.113.9', 'segredo-de-teste'));
afirmar('contato: o hash não é o mesmo do limite de login', $hashContato !== hash_hmac('sha256', '203.0.113.9', 'segredo-de-teste'));
[$assuntoContato, $textoContato, $htmlContato] = mensagemDoContatoComercial(
    ['nome' => 'Ana <b>Lima</b>', 'email' => 'ana@escola.test', 'telefone' => '11988887777', 'escola' => null, 'cargo' => 'Diretora',
     'mensagem' => "Primeiro parágrafo.\n\nSegundo parágrafo."],
    'https://site.test/admin?aba=contatos'
);
afirmar('contato: o aviso à equipe traz o nome no assunto e os dados no texto', str_contains($assuntoContato, 'Ana <b>Lima</b>')
    && str_contains($textoContato, '(11) 98888-7777') && str_contains($textoContato, 'Escola ou instituição: não informada')
    && str_contains($textoContato, 'Cargo: Diretora') && str_contains($textoContato, 'https://site.test/admin?aba=contatos'));
afirmar('contato: no HTML do aviso tudo é escapado e cada parágrafo vira um <p>', !str_contains($htmlContato, '<b>Lima</b>')
    && str_contains($htmlContato, '&lt;b&gt;') && str_contains($htmlContato, '<p>Segundo parágrafo.</p>'));
afirmar('contato: nenhum preço ou plano no aviso', !preg_match('/R\$|plano|preço/iu', $textoContato . MENSAGEM_CONTATO_RECEBIDO));

// ---------- planos e cobrança (migração 019) ----------
putenv('COBRANCA_ATIVA');
afirmar('cobrança: desligada sem a variável', cobrancaAtiva() === false);
afirmar('cobrança: "1", "true", "SIM" e "on" ligam', valorLigado('1') && valorLigado('true') && valorLigado(' SIM ') && valorLigado('on'));
afirmar('cobrança: "0", vazio e null não ligam', !valorLigado('0') && !valorLigado('') && !valorLigado(null) && !valorLigado(false));
afirmar('planos: Básico R$ 300/mês ou R$ 3.000/ano sem envio automático, desktop nem IA; Pro R$ 450/mês ou R$ 4.500/ano com os três',
    precoDoPlano('basico', 'mensal') === 300.0 && precoDoPlano('basico', 'anual') === 3000.0
    && precoDoPlano('pro', 'mensal') === 450.0 && precoDoPlano('pro', 'anual') === 4500.0
    && PLANOS['basico']['recursos'] === ['envio_automatico' => false, 'software_desktop' => false, 'assistente_ia' => false]
    && PLANOS['pro']['recursos'] === ['envio_automatico' => true, 'software_desktop' => true, 'assistente_ia' => true]);
afirmar('planos: limite de contas na equipe, Básico 5 e Pro 15', limiteDeContasDoPlano('basico') === 5 && limiteDeContasDoPlano('pro') === 15);
afirmar('limite de contas: abaixo do limite libera; no limite (ou acima, depois de voltar ao Básico) recusa com limite e em uso',
    limiteDeContasAtingido('basico', 4) === null && limiteDeContasAtingido('pro', 14) === null
    && limiteDeContasAtingido('basico', 5) === ['codigo' => 'limite_de_contas', 'limite' => 5, 'em_uso' => 5, 'plano_efetivo' => 'basico']
    && limiteDeContasAtingido('basico', 9)['em_uso'] === 9 && limiteDeContasAtingido('pro', 15)['limite'] === 15);
afirmar('limite de contas: a mensagem do Básico aponta o Pro; a do Pro, desativar uma conta; nenhuma desativa ninguém',
    str_contains(mensagemDoLimiteDeContas(limiteDeContasAtingido('basico', 5)), 'até 5 contas')
    && str_contains(mensagemDoLimiteDeContas(limiteDeContasAtingido('basico', 5)), 'Escola › Plano')
    && !str_contains(mensagemDoLimiteDeContas(limiteDeContasAtingido('pro', 15)), 'mude para o Pro')
    && str_contains(mensagemDoLimiteDeContas(limiteDeContasAtingido('pro', 15)), 'Nenhuma conta foi desativada'));
afirmar('anoSeguinte/periodoSeguinte: o ciclo anual cobre um ano (29/02 -> 28/02); o mensal, um mês',
    anoSeguinte('2027-03-13') === '2028-03-13' && anoSeguinte('2028-02-29') === '2029-02-28'
    && periodoSeguinte('2027-03-13', 'anual') === '2028-03-13' && periodoSeguinte('2027-03-13', 'mensal') === '2027-04-13');
afirmar('desktop: o cabeçalho X-BioFrequencia-Cliente: desktop identifica o software', requisicaoDoDesktop(['HTTP_X_BIOFREQUENCIA_CLIENTE' => 'desktop'])
    && requisicaoDoDesktop(['HTTP_X_BIOFREQUENCIA_CLIENTE' => ' Desktop ']) && !requisicaoDoDesktop([]) && !requisicaoDoDesktop(['HTTP_X_BIOFREQUENCIA_CLIENTE' => 'site']));
afirmar('precoBr: R$ 300,00 e R$ 1.234,50', precoBr(300.0) === 'R$ 300,00' && precoBr(1234.5) === 'R$ 1.234,50');
afirmar('mesSeguinte: mesmo dia do mês seguinte, sem pular fevereiro', mesSeguinte('2026-12-15') === '2027-01-15'
    && mesSeguinte('2027-01-31') === '2027-02-28' && mesSeguinte('2028-01-31') === '2028-02-29' && mesSeguinte('2027-03-31') === '2027-04-30');
afirmar('planoPeloValor: a partir do preço do Pro no ciclo é Pro', planoPeloValor(450.0) === 'pro' && planoPeloValor(520.0) === 'pro'
    && planoPeloValor(300.0) === 'basico' && planoPeloValor(449.0) === 'basico'
    && planoPeloValor(4500.0, 'anual') === 'pro' && planoPeloValor(3000.0, 'anual') === 'basico' && planoPeloValor(450.0, 'anual') === 'basico');
$planosTela = array_column(planosParaTela(), null, 'plano');
afirmar('planos para a tela: os dois, com os preços mensal e anual, os textos, o limite de contas e o assistente com IA no Pro',
    array_column(planosParaTela(), 'preco_texto', 'plano') === ['basico' => 'R$ 300,00/mês', 'pro' => 'R$ 450,00/mês']
    && $planosTela['pro']['preco_anual'] === 4500.0 && $planosTela['basico']['preco_anual_texto'] === 'R$ 3.000,00/ano'
    && $planosTela['basico']['limite_contas'] === 5 && $planosTela['pro']['limite_contas'] === 15
    && in_array('Assistente com IA para relatórios', $planosTela['pro']['textos'], true) && $planosTela['pro']['recursos']['software_desktop'] === true
    && $planosTela['pro']['recursos']['assistente_ia'] === true && $planosTela['basico']['recursos']['assistente_ia'] === false
    && !in_array('Assistente com IA (em breve)', $planosTela['pro']['textos'], true));
afirmar('planos para a tela: preço anual cheio (12 mensalidades), economia e o anual por mês, calculados',
    $planosTela['basico']['preco_anual_cheio'] === 3600.0 && $planosTela['basico']['economia_anual'] === 600.0
    && $planosTela['basico']['preco_anual_por_mes'] === 250.0 && $planosTela['pro']['preco_anual_cheio'] === 5400.0
    && $planosTela['pro']['economia_anual'] === 900.0 && $planosTela['pro']['preco_anual_por_mes'] === 375.0);

$hojePlano = '2027-03-10';
$direitos = fn(?array $a, bool $cobranca = true) => direitosDaEscola($a, $cobranca, $hojePlano);
$assinaturaTeste = fn(array $campos) => $campos + ['plano' => 'pro', 'plano_pendente' => null, 'situacao' => 'ativa', 'pago_ate' => null];
$efetivo = fn(?array $a, bool $cobranca = true) => $direitos($a, $cobranca)['plano_efetivo'];
afirmar('direitos: cobrança desligada = tudo liberado, como antes (mesmo sem assinatura)', $direitos(null, false) === [
    'plano_efetivo' => 'pro', 'recursos' => ['envio_automatico' => true, 'software_desktop' => true, 'assistente_ia' => true], 'em_carencia' => false, 'carencia_ate' => null, 'motivo_envio_manual' => null]);
afirmar('direitos: cobrança desligada ignora atraso e cancelamento', $efetivo($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2026-01-01']), false) === 'pro'
    && $efetivo($assinaturaTeste(['situacao' => 'cancelada']), false) === 'pro');
afirmar('direitos: cobrança ligada e sem assinatura = Básico, "plano Básico: envio manual"', $direitos(null)['plano_efetivo'] === 'basico'
    && $direitos(null)['recursos']['envio_automatico'] === false
    && $direitos(null)['motivo_envio_manual'] === ['codigo' => 'plano_basico', 'texto' => 'Plano Básico: envio manual.']);
afirmar('direitos: Pro aguardando o primeiro pagamento ainda é Básico', $efetivo($assinaturaTeste(['situacao' => 'aguardando_pagamento'])) === 'basico');
afirmar('direitos: cortesia é Pro sem cobrança (qualquer plano gravado)', $efetivo($assinaturaTeste(['situacao' => 'cortesia', 'plano' => 'basico'])) === 'pro');
afirmar('direitos: Básico pago continua Básico', $efetivo($assinaturaTeste(['plano' => 'basico', 'pago_ate' => '2027-04-01'])) === 'basico');
afirmar('direitos: Pro pago até o futuro ou até hoje = Pro, sem carência', $direitos($assinaturaTeste(['pago_ate' => '2027-04-01']))['em_carencia'] === false
    && $efetivo($assinaturaTeste(['pago_ate' => '2027-04-01'])) === 'pro' && $efetivo($assinaturaTeste(['pago_ate' => $hojePlano])) === 'pro');
$emCarencia = $direitos($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-05']));
afirmar('direitos: em atraso há 5 dias = Pro na carência (até 7 dias)', $emCarencia['plano_efetivo'] === 'pro' && $emCarencia['em_carencia'] === true
    && $emCarencia['carencia_ate'] === '2027-03-12' && $emCarencia['motivo_envio_manual'] === null && CARENCIA_DIAS === 7);
afirmar('direitos: o último dia da carência ainda é Pro', $efetivo($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-03'])) === 'pro');
$vencida = $direitos($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-02']));
afirmar('direitos: passou da carência = Básico, com o motivo do atraso', $vencida['plano_efetivo'] === 'basico'
    && ($vencida['motivo_envio_manual']['codigo'] ?? '') === 'pagamento_em_atraso' && $vencida['recursos']['envio_automatico'] === false);
afirmar('direitos: "ativa" com o período pago vencido há mais que a carência (aviso de atraso perdido) = Básico',
    $efetivo($assinaturaTeste(['pago_ate' => '2027-02-01'])) === 'basico');
afirmar('direitos: em atraso sem nunca ter pago não tem carência', $efetivo($assinaturaTeste(['situacao' => 'em_atraso'])) === 'basico');
afirmar('direitos: "ativa" marcada à mão sem data = Pro', $efetivo($assinaturaTeste([])) === 'pro');
afirmar('direitos: Pro cancelado vale até o fim do período pago, sem carência', $efetivo($assinaturaTeste(['situacao' => 'cancelada', 'pago_ate' => '2027-03-20'])) === 'pro'
    && $efetivo($assinaturaTeste(['situacao' => 'cancelada', 'pago_ate' => '2027-03-09'])) === 'basico');
afirmar('direitos: troca do Pro para o Básico vale no fim do período pago', $efetivo($assinaturaTeste(['plano_pendente' => 'basico', 'pago_ate' => '2027-03-20'])) === 'pro'
    && $direitos($assinaturaTeste(['plano_pendente' => 'basico', 'pago_ate' => '2027-03-09']))['motivo_envio_manual']['codigo'] === 'plano_basico');
afirmar('direitos: troca do Básico para o Pro só depois de pagar', $efetivo($assinaturaTeste(['plano' => 'basico', 'plano_pendente' => 'pro', 'pago_ate' => '2027-04-01'])) === 'basico');
$resumoSemPagador = resumoDaAssinatura($assinaturaTeste(['pagador_nome' => 'APM', 'pagador_cpf_cnpj' => '11222333000181', 'pagador_email' => 'apm@escola.test']), true, $hojePlano);
$resumoComPagador = resumoDaAssinatura($assinaturaTeste(['pagador_nome' => 'APM', 'pagador_cpf_cnpj' => '11222333000181', 'pagador_email' => 'apm@escola.test']), true, $hojePlano, true);
afirmar('resumo: quem paga só vai para a gestão; o documento sai formatado', !array_key_exists('pagador', $resumoSemPagador)
    && ($resumoComPagador['pagador']['cpf_cnpj'] ?? '') === '11.222.333/0001-81' && documentoMascarado('52998224725') === '***.982.247-**');
afirmar('resumo: sem assinatura', resumoDaAssinatura(null, true, $hojePlano)['situacao'] === 'sem_assinatura'
    && resumoDaAssinatura(null, true, $hojePlano)['plano'] === null && resumoDaAssinatura(null, false, $hojePlano)['cobranca_ativa'] === false);

// Acesso: os dois planos são pagos; sem plano em dia (nem teste), a escola fica bloqueada.
$acesso = fn(?array $a, bool $cobranca = true, ?string $inicio = null, int $dias = 0) => acessoDaEscola($a, $cobranca, $hojePlano, $inicio, $dias);
$liberado = fn(?array $a, ?string $inicio = null, int $dias = 0) => $acesso($a, true, $inicio, $dias)['acesso'] === 'liberado';
$motivoAcesso = fn(?array $a, ?string $inicio = null, int $dias = 0) => $acesso($a, true, $inicio, $dias)['motivo_acesso'];
afirmar('acesso: cobrança desligada = liberado, como antes (mesmo sem assinatura ou cancelada)', $acesso(null, false) === [
    'acesso' => 'liberado', 'motivo_acesso' => 'cobranca_desligada', 'acesso_ate' => null, 'em_teste' => false, 'teste_ate' => null,
    'dias_restantes_teste' => null, 'acesso_em_carencia' => false]
    && $acesso($assinaturaTeste(['situacao' => 'cancelada']), false)['acesso'] === 'liberado');
afirmar('acesso: sem assinatura e sem teste = bloqueado (sem_assinatura)', !$liberado(null) && $motivoAcesso(null) === 'sem_assinatura'
    && $acesso(null)['acesso_ate'] === null);
afirmar('acesso: a linha "sem_assinatura" (assinar que falhou no Asaas) é como não ter assinatura',
    $motivoAcesso($assinaturaTeste(['situacao' => 'sem_assinatura', 'plano' => 'basico'])) === 'sem_assinatura');
afirmar('acesso: cortesia = liberado sem data', $acesso($assinaturaTeste(['situacao' => 'cortesia']))['motivo_acesso'] === 'cortesia'
    && $acesso($assinaturaTeste(['situacao' => 'cortesia']))['acesso_ate'] === null);
afirmar('acesso: Básico pago = liberado (o Básico também é pago e também libera o sistema)',
    $liberado($assinaturaTeste(['plano' => 'basico', 'pago_ate' => '2027-04-01'])) && $motivoAcesso($assinaturaTeste(['plano' => 'basico', 'pago_ate' => '2027-04-01'])) === 'em_dia'
    && $acesso($assinaturaTeste(['plano' => 'basico', 'pago_ate' => '2027-04-01']))['acesso_ate'] === '2027-04-08');
afirmar('acesso: "ativa" marcada à mão sem data = liberado', $motivoAcesso($assinaturaTeste([])) === 'em_dia');
afirmar('acesso: ativa com o período pago vencido, dentro da carência = liberado em carência (aviso de atraso perdido)',
    $acesso($assinaturaTeste(['pago_ate' => '2027-03-05']))['motivo_acesso'] === 'carencia' && $acesso($assinaturaTeste(['pago_ate' => '2027-03-05']))['acesso_em_carencia'] === true);
afirmar('acesso: ativa vencida há mais que a carência = bloqueado (pagamento_em_atraso)', $motivoAcesso($assinaturaTeste(['pago_ate' => '2027-03-02'])) === 'pagamento_em_atraso');
afirmar('acesso: primeira mensalidade aguardando, antes do vencimento = liberado até o vencimento + 7',
    $acesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-12']))['motivo_acesso'] === 'aguardando_pagamento'
    && $acesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-12']))['acesso_ate'] === '2027-03-19'
    && $acesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-12']))['acesso_em_carencia'] === false);
afirmar('acesso: primeira mensalidade vencida: liberado até o último dia da carência, bloqueado no dia seguinte',
    $motivoAcesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-03'])) === 'carencia'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-02'])) === 'pagamento_em_atraso');
afirmar('acesso: aguardando sem vencimento (cobrança removida no Asaas) = bloqueado', !$liberado($assinaturaTeste(['situacao' => 'aguardando_pagamento'])));
afirmar('acesso: em atraso, o último dia da carência ainda libera; o seguinte bloqueia',
    $liberado($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-03']))
    && $acesso($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-03']))['acesso_ate'] === '2027-03-10'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-02'])) === 'pagamento_em_atraso');
afirmar('acesso: primeira mensalidade em atraso (nunca pagou) conta a carência do vencimento',
    $motivoAcesso($assinaturaTeste(['situacao' => 'em_atraso', 'em_atraso_desde' => '2027-03-05'])) === 'carencia'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'em_atraso', 'vencimento' => '2027-03-01'])) === 'pagamento_em_atraso'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'em_atraso'])) === 'pagamento_em_atraso');
afirmar('acesso: cancelada vale até o fim do período pago, sem carência',
    $motivoAcesso($assinaturaTeste(['situacao' => 'cancelada', 'pago_ate' => '2027-03-10'])) === 'cancelada_ate_fim_do_periodo'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'cancelada', 'pago_ate' => '2027-03-09'])) === 'assinatura_cancelada'
    && $motivoAcesso($assinaturaTeste(['situacao' => 'cancelada'])) === 'assinatura_cancelada');
$emTeste = $acesso(null, true, '2027-03-01', 14);
afirmar('teste: 14 dias a partir da primeira conta (01/03 a 14/03), faltam 5 com hoje 10/03', $emTeste['acesso'] === 'liberado'
    && $emTeste['motivo_acesso'] === 'periodo_de_teste' && $emTeste['em_teste'] === true && $emTeste['teste_ate'] === '2027-03-14'
    && $emTeste['dias_restantes_teste'] === 5 && $emTeste['acesso_ate'] === '2027-03-14');
afirmar('teste: o último dia ainda libera (1 dia restante); o seguinte é "teste_encerrado"', $acesso(null, true, '2027-02-25', 14)['dias_restantes_teste'] === 1
    && $motivoAcesso(null, '2027-02-24', 14) === 'teste_encerrado' && $acesso(null, true, '2027-02-24', 14)['em_teste'] === false
    && $acesso(null, true, '2027-02-24', 14)['teste_ate'] === '2027-03-09' && $acesso(null, true, '2027-02-24', 14)['dias_restantes_teste'] === null);
afirmar('teste: DIAS_DE_TESTE 0 (padrão) = sem teste', $motivoAcesso(null, '2027-03-09', 0) === 'sem_assinatura');
afirmar('teste: escola sem conta (sem início) não tem teste', $motivoAcesso(null, null, 30) === 'sem_assinatura');
afirmar('teste: assinar durante o teste não o encurta (aguardando dentro do teste continua liberado)',
    $motivoAcesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-02-20']), '2027-03-01', 14) === 'periodo_de_teste');
afirmar('teste: pago em dia prevalece sobre o teste, que continua informado', $motivoAcesso($assinaturaTeste(['pago_ate' => '2027-04-01']), '2027-03-01', 14) === 'em_dia'
    && $acesso($assinaturaTeste(['pago_ate' => '2027-04-01']), true, '2027-03-01', 14)['dias_restantes_teste'] === 5);
afirmar('teste: acabou o teste com a mensalidade sem pagar = pagamento_em_atraso (não "teste_encerrado")',
    $motivoAcesso($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-02-01']), '2027-01-01', 14) === 'pagamento_em_atraso');
afirmar('DIAS_DE_TESTE: número de dias; vazio, negativo ou texto = 0; teto de 365', diasDeTesteDoValor('14') === 14
    && diasDeTesteDoValor(' 30 ') === 30 && diasDeTesteDoValor('') === 0 && diasDeTesteDoValor(false) === 0 && diasDeTesteDoValor('-5') === 0
    && diasDeTesteDoValor('dez') === 0 && diasDeTesteDoValor('9999') === 365);

// Bloqueada nunca manda sozinha: o Pro (envio automático) só existe com o acesso liberado.
$situacoesAcesso = [];
foreach (['basico', 'pro'] as $planoGravado) {
    foreach (SITUACOES_ASSINATURA as $situacaoGravada) {
        foreach ([null, '2027-02-01', '2027-03-05', '2027-03-10', '2027-04-01'] as $pagoGravado) {
            foreach ([null, '2027-02-20', '2027-03-08'] as $vencimentoGravado) {
                $linhaGravada = ['plano' => $planoGravado, 'plano_pendente' => null, 'situacao' => $situacaoGravada, 'pago_ate' => $pagoGravado,
                    'vencimento' => $vencimentoGravado, 'em_atraso_desde' => $vencimentoGravado];
                if (acessoDaEscola($linhaGravada, true, $hojePlano)['acesso'] === 'bloqueado'
                    && direitosDaEscola($linhaGravada, true, $hojePlano)['recursos']['envio_automatico']) {
                    $situacoesAcesso[] = "$planoGravado/$situacaoGravada/$pagoGravado/$vencimentoGravado";
                }
            }
        }
    }
}
afirmar('acesso: nenhuma combinação bloqueada tem envio automático', $situacoesAcesso === []);

$resumoBloqueado = resumoDaAssinatura($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-02-01']), true, $hojePlano, false, [null, 0], true);
afirmar('resumo: traz o acesso, o motivo e a mensagem (sem o campo interno de carência)', $resumoBloqueado['acesso'] === 'bloqueado'
    && $resumoBloqueado['motivo_acesso'] === 'pagamento_em_atraso' && str_contains((string) $resumoBloqueado['mensagem_acesso'], 'Escola › Plano')
    && !array_key_exists('acesso_em_carencia', $resumoBloqueado) && $resumoBloqueado['plano_efetivo'] === 'basico');
$resumoCarenciaBasico = resumoDaAssinatura($assinaturaTeste(['plano' => 'basico', 'situacao' => 'em_atraso', 'pago_ate' => '2027-03-05']), true, $hojePlano);
afirmar('resumo: Básico em atraso na carência mostra a carência do acesso', $resumoCarenciaBasico['em_carencia'] === true
    && $resumoCarenciaBasico['carencia_ate'] === '2027-03-12' && $resumoCarenciaBasico['plano_efetivo'] === 'basico');
$resumoTeste = resumoDaAssinatura(null, true, $hojePlano, false, ['2027-03-01', 14]);
afirmar('resumo: no teste, os dias restantes', $resumoTeste['acesso'] === 'liberado' && $resumoTeste['dias_restantes_teste'] === 5
    && $resumoTeste['plano_efetivo'] === 'basico' && str_contains((string) $resumoTeste['mensagem_acesso'], 'faltam 5 dias'));

afirmar('mensagem de acesso: bloqueado, a gestão recebe o caminho do pagamento', mensagemDoAcesso($acesso(null), true)
    === 'O acesso da escola ao BioFrequência está bloqueado porque a escola ainda não escolheu um plano. Para liberar, escolha um plano e faça o pagamento em Escola › Plano, no site. Nenhum dado foi apagado.');
afirmar('mensagem de acesso: bloqueado, o resto da equipe é mandado à gestão', mensagemDoAcesso($acesso($assinaturaTeste(['situacao' => 'cancelada'])), false)
    === 'O acesso da escola ao BioFrequência está bloqueado porque a assinatura foi cancelada. Peça à gestão da escola para regularizar o plano. Nenhum dado foi apagado.');
afirmar('mensagem de acesso: carência com a data; em dia e cortesia sem mensagem',
    mensagemDoAcesso($acesso($assinaturaTeste(['situacao' => 'em_atraso', 'pago_ate' => '2027-03-05'])), true) === 'A mensalidade está em atraso. O acesso continua até 12/03/2027. Pague em Escola › Plano para não perder o acesso.'
    && mensagemDoAcesso($acesso($assinaturaTeste(['pago_ate' => '2027-04-01'])), true) === null && mensagemDoAcesso($acesso(null, false), true) === null);
afirmar('mensagem de acesso: último dia do teste', mensagemDoAcesso($acesso(null, true, '2027-02-25', 14), false) === 'Período de teste: hoje é o último dia.');
afirmar('mensagem de acesso: primeira mensalidade só para a gestão', mensagemDoAcesso($acesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-12'])), false) === null
    && str_contains((string) mensagemDoAcesso($acesso($assinaturaTeste(['situacao' => 'aguardando_pagamento', 'vencimento' => '2027-03-12'])), true), '19/03/2027'));

// Onde o bloqueio vale (helpers/acesso.php): lista fechada, por arquivo.
afirmar('bloqueio: login, conta, plano/pagamento e suporte continuam abertos', endpointLiberadoSemAssinatura('conta/perfil.php')
    && endpointLiberadoSemAssinatura('conta/sair.php') && endpointLiberadoSemAssinatura('conta/renovarSessao.php')
    && endpointLiberadoSemAssinatura('conta/alterarSenha.php') && endpointLiberadoSemAssinatura('assinatura/situacao.php')
    && endpointLiberadoSemAssinatura('assinatura/assinar.php') && endpointLiberadoSemAssinatura('suporte/abrirChamado.php')
    && endpointLiberadoSemAssinatura('admin/escolas.php'));
afirmar('bloqueio: dados da escola, biometria e endpoints desconhecidos bloqueiam (padrão: bloqueado)', !endpointLiberadoSemAssinatura('user/dashboard.php')
    && !endpointLiberadoSemAssinatura('notificacao/enviar.php') && !endpointLiberadoSemAssinatura('biometria/identificarFacial.php')
    && !endpointLiberadoSemAssinatura('presenca/registrar.php') && !endpointLiberadoSemAssinatura('escola/canais.php')
    && !endpointLiberadoSemAssinatura('conta/novoEndpoint.php') && !endpointLiberadoSemAssinatura('assinatura/../user/dashboard.php')
    && !endpointLiberadoSemAssinatura('') && !endpointLiberadoSemAssinatura(null));
afirmar('bloqueio: o caminho do endpoint vem do arquivo, relativo à raiz da API', caminhoDentroDaRaiz('/var/www/html/conta/perfil.php', '/var/www/html') === 'conta/perfil.php'
    && caminhoDentroDaRaiz('C:\\api\\conta\\perfil.php', 'C:\\api\\') === 'conta/perfil.php'
    && caminhoDentroDaRaiz('/var/www/html2/conta/perfil.php', '/var/www/html') === null && caminhoDentroDaRaiz('', '/var/www/html') === null);
// Todo endpoint com dados passa por autenticar() (e pelo bloqueio); os sem login são só estes.
$raizApi = realpath(__DIR__ . '/..');
$semLogin = [];
$arquivosApi = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($raizApi, FilesystemIterator::SKIP_DOTS));
foreach ($arquivosApi as $arquivoApi) {
    $caminhoApi = caminhoDentroDaRaiz($arquivoApi->getPathname(), $raizApi);
    if ($arquivoApi->getExtension() !== 'php' || $caminhoApi === null
        || preg_match('#^(vendor|helpers|tests|config|database|Authentication|\.)#', $caminhoApi)) {
        continue;
    }
    if (!preg_match('/^\s*(\$\w+\s*=\s*)?(\(int\)\s*)?autenticar\(\)\s*;/m', (string) file_get_contents($arquivoApi->getPathname()))) {
        $semLogin[] = $caminhoApi;
    }
}
sort($semLogin);
afirmar('bloqueio: os únicos endpoints sem autenticar() são os públicos, o do agendador e os do celular do aluno (que tem o próprio bloqueio)', $semLogin === [
    'conta/confirmarEmail.php', 'conta/esqueciSenha.php', 'conta/redefinirSenha.php', 'conta/reenviarConfirmacao.php',
    'digital/checkinBiometrico.php', 'erro.php', 'escola/buscar.php',
    // App da família: autenticação própria (Authentication/familia.php), fora do bloqueio da equipe.
    'familia/avisos.php', 'familia/entrar.php', 'familia/filhos.php', 'familia/perfil.php', 'familia/registros.php',
    'familia/sair.php', 'familia/solicitarCodigo.php',
    'health.php', 'notificacao/resumoPeriodico.php', 'notificacao/whatsappWebhook.php',
    'ocorrencia/enviarOcorrencia.php', 'pagamento/webhook.php', 'publico/contato.php',
    // Descadastro dos e-mails: link assinado (helpers/descadastroEmail.php).
    'publico/descadastrar.php', 'user/addCoord.php', 'user/marcarFalta.php',
    'user/selectCoord.php', 'user/verificarEmail.php',
]);
afirmar('bloqueio: todo endpoint da lista aberta existe (sem erro de digitação)',
    array_filter(ENDPOINTS_LIBERADOS_SEM_ASSINATURA, fn($e) => !is_file($raizApi . '/' . $e)) === []);
afirmar('bloqueio: o 403 traz o código fixo e se a conta pode resolver', dadosDeAssinaturaNecessaria($acesso(null), true) === [
    'codigo' => 'assinatura_necessaria', 'acesso' => 'bloqueado', 'motivo_acesso' => 'sem_assinatura', 'pode_gerenciar' => true]);

// App BioFrequência Família (helpers/familia.php).
$arquivosFamilia = glob($raizApi . '/familia/*.php');
$semAutenticacaoFamilia = [];
$comAutenticacaoDaEquipe = [];
foreach ($arquivosFamilia as $arquivoFamilia) {
    $codigoFamilia = (string) file_get_contents($arquivoFamilia);
    if (!preg_match('/^\s*\$\w+\s*=\s*autenticarFamilia\(\)\s*;/m', $codigoFamilia)) {
        $semAutenticacaoFamilia[] = basename($arquivoFamilia);
    }
    if (preg_match('/\bautenticar\(\)/', $codigoFamilia)) {
        $comAutenticacaoDaEquipe[] = basename($arquivoFamilia);
    }
}
sort($semAutenticacaoFamilia);
afirmar('família: todo endpoint de dados passa por autenticarFamilia(); só o pedido do código e o login ficam abertos',
    count($arquivosFamilia) === 7 && $semAutenticacaoFamilia === ['entrar.php', 'solicitarCodigo.php']);
afirmar('família: nenhum endpoint usa o autenticar() da equipe (nem o bloqueio da escola sem plano)', $comAutenticacaoDaEquipe === []
    && array_filter(ENDPOINTS_LIBERADOS_SEM_ASSINATURA, fn($e) => str_starts_with($e, 'familia/')) === []);
afirmar('família: o token da equipe recusa token com escopo (o da família)',
    str_contains((string) file_get_contents($raizApi . '/Authentication/Authentication.php'), 'isset($decoded->escopo)'));
afirmar('família, cobrança ligada: só o Pro com o acesso liberado', familiaLiberada(true, false, 'liberado', 'pro')
    && !familiaLiberada(true, false, 'liberado', 'basico') && !familiaLiberada(true, false, 'bloqueado', 'pro')
    && !familiaLiberada(true, true, 'liberado', 'basico') && !familiaLiberada(true, false, null, null));
afirmar('família, cobrança desligada: só com FAMILIA_ATIVA', !familiaLiberada(false, false, 'liberado', 'pro')
    && familiaLiberada(false, true, null, null));
putenv('FAMILIA_ATIVA');
$familiaPadrao = familiaAtivaSemCobranca();
putenv('FAMILIA_ATIVA=1');
$familiaLigada = familiaAtivaSemCobranca();
putenv('FAMILIA_ATIVA=0');
$familiaDesligada = familiaAtivaSemCobranca();
putenv('FAMILIA_ATIVA');
afirmar('família: FAMILIA_ATIVA desligada por padrão; "1" liga, "0" desliga', $familiaPadrao === false && $familiaLigada === true && $familiaDesligada === false);
afirmar('família: CPF com ou sem pontuação vira só dígitos; inválido, vazio ou número não', cpfDaFamilia('529.982.247-25') === '52998224725'
    && cpfDaFamilia('52998224725') === '52998224725' && cpfDaFamilia('529.982.247-24') === null && cpfDaFamilia('111.111.111-11') === null
    && cpfDaFamilia('') === null && cpfDaFamilia(null) === null && cpfDaFamilia(52998224725) === null);
afirmar('família: código de 6 números', codigoFamiliaValido('012345') && !codigoFamiliaValido('12345') && !codigoFamiliaValido('1234567')
    && !codigoFamiliaValido('12a456') && !codigoFamiliaValido(123456) && preg_match('/^\d{6}$/', gerarCodigoFamilia()) === 1);
afirmar('família: resposta do pedido de código fixa (não revela se o CPF existe)',
    MENSAGEM_CODIGO_FAMILIA === 'Se o CPF estiver cadastrado, enviamos um código para o e-mail informado à escola.');
$chaveCpfTeste = chaveDoCpfDaFamilia('52998224725', 'segredo');
$chaveEmailTeste = chaveDoEmailDaFamilia('Maria@Familia.test ', 'segredo');
$chaveOutroEmail = chaveDoEmailDaFamilia('outro@familia.test', 'segredo');
afirmar('família: o banco guarda só HMACs (CPF, e-mail e código), que mudam com a chave, o CPF e o e-mail', strlen($chaveCpfTeste) === 64
    && !str_contains($chaveCpfTeste, '52998224725') && $chaveCpfTeste !== chaveDoCpfDaFamilia('52998224725', 'outro')
    && $chaveEmailTeste === chaveDoEmailDaFamilia('maria@familia.test', 'segredo') && $chaveEmailTeste !== $chaveOutroEmail
    && $chaveEmailTeste !== chaveDoEmailDaFamilia('maria@familia.test', 'outro')
    && hashDoCodigoFamilia('123456', $chaveCpfTeste, $chaveEmailTeste, 'segredo') !== hashDoCodigoFamilia('123456', chaveDoCpfDaFamilia('11144477735', 'segredo'), $chaveEmailTeste, 'segredo')
    && hashDoCodigoFamilia('123456', $chaveCpfTeste, $chaveEmailTeste, 'segredo') !== hashDoCodigoFamilia('123456', $chaveCpfTeste, $chaveOutroEmail, 'segredo')
    && hashDoCodigoFamilia('123456', $chaveCpfTeste, $chaveEmailTeste, 'segredo') !== hash('sha256', '123456'));
afirmar('família: espera entre pedidos - nada antes, 1 minuto depois de um pedido', esperaParaNovoCodigo([], []) === null
    && esperaParaNovoCodigo([20], []) === 40 && esperaParaNovoCodigo([60], []) === null && esperaParaNovoCodigo([4000], []) === null);
afirmar('família: 5 pedidos por CPF em 1 hora; espera até o 5º sair da janela', esperaParaNovoCodigo([100, 200, 300, 400], []) === null
    && esperaParaNovoCodigo([100, 200, 300, 400, 500], []) === 3100 && esperaParaNovoCodigo([100, 200, 300, 400, 3700], []) === null);
afirmar('família: 20 pedidos por rede em 1 hora', esperaParaNovoCodigo([], range(100, 1900, 100)) === null
    && esperaParaNovoCodigo([], range(100, 2000, 100)) === 1600);
afirmar('família: mensagens de espera em português', mensagemDeEsperaDoCodigo(40) === 'Acabamos de receber um pedido de código. Espere 1 minuto antes de pedir outro.'
    && mensagemDeEsperaDoCodigo(3100) === 'Muitos pedidos de código. Por segurança, espere 52 minutos e tente de novo.');
$codigoGravado = fn(array $campos = []) => $campos + ['id_codigo' => 1, 'chave_email' => $chaveEmailTeste,
    'codigo_hash' => hashDoCodigoFamilia('123456', $chaveCpfTeste, $chaveEmailTeste, 'segredo'), 'tentativas' => 0, 'vencido' => false];
$outroGravado = fn(array $campos = []) => $campos + ['id_codigo' => 2, 'chave_email' => $chaveOutroEmail,
    'codigo_hash' => hashDoCodigoFamilia('654321', $chaveCpfTeste, $chaveOutroEmail, 'segredo'), 'tentativas' => 0, 'vencido' => false];
$conferir = fn(array $linhas, string $codigo) => resultadoDoCodigoFamilia($linhas, $codigo, $chaveCpfTeste, 'segredo');
afirmar('família: código certo vale; errado conta a tentativa', $conferir([$codigoGravado()], '123456')[0] === 'valido'
    && $conferir([$codigoGravado()], '654321') === ['errado', null]
    && $conferir([$codigoGravado(['tentativas' => 4])], '123456')[0] === 'valido');
afirmar('família: sem código, vencido ou com 5 tentativas é recusado (mesmo o certo)', $conferir([], '123456') === ['recusado', null]
    && $conferir([$codigoGravado(['vencido' => true])], '123456') === ['recusado', null]
    && $conferir([$codigoGravado(['vencido' => 't'])], '123456') === ['recusado', null]
    && $conferir([$codigoGravado(['tentativas' => 5])], '123456') === ['recusado', null]);
afirmar('família: com um código por e-mail, o login fica preso ao e-mail do código digitado',
    ($conferir([$codigoGravado(), $outroGravado()], '123456')[1]['chave_email'] ?? '') === $chaveEmailTeste
    && ($conferir([$codigoGravado(), $outroGravado()], '654321')[1]['chave_email'] ?? '') === $chaveOutroEmail
    && $conferir([$codigoGravado(), $outroGravado(['vencido' => true])], '654321') === ['errado', null]);
afirmar('família: o código de um e-mail não vale gravado para outro', $conferir([$codigoGravado(['chave_email' => $chaveOutroEmail])], '123456') === ['errado', null]);
$codigosPorEmail = codigosPorEmailDaFamilia(['a@familia.test', 'b@familia.test', 'c@familia.test']);
afirmar('família: um código diferente de 6 números para cada e-mail', array_keys($codigosPorEmail) === ['a@familia.test', 'b@familia.test', 'c@familia.test']
    && count(array_unique($codigosPorEmail)) === 3 && count(preg_grep('/^\d{6}$/', $codigosPorEmail)) === 3 && codigosPorEmailDaFamilia([]) === []);
[$assuntoFamilia, $textoFamilia, $htmlFamilia] = mensagemDoCodigoFamilia('MARIA DA SILVA', '042137');
afirmar('família: e-mail do código em português, com o código, a validade e o aviso de não compartilhar',
    $assuntoFamilia === 'Seu código de acesso ao BioFrequência Família' && str_starts_with($textoFamilia, 'Olá, MARIA!')
    && str_contains($textoFamilia, "\n042137\n") && str_contains($textoFamilia, 'vale por 10 minutos')
    && str_contains($textoFamilia, 'Não passe este código para ninguém') && str_contains($htmlFamilia, '042137')
    && str_starts_with(mensagemDoCodigoFamilia('', '1')[1], 'Olá!'));
afirmar('família: período padrão são os últimos 30 dias até hoje', periodoDosRegistrosFamilia(null, '2026-12-12') === ['2026-11-13', '2026-12-12', null]
    && periodoDosRegistrosFamilia(['inicio' => '2026-12-01'], '2026-12-12') === ['2026-12-01', '2026-12-12', null]
    && periodoDosRegistrosFamilia(['fim' => '2026-06-30'], '2026-12-12') === ['2026-06-01', '2026-06-30', null]);
afirmar('família: período inválido, invertido ou maior que 366 dias é recusado', periodoDosRegistrosFamilia('mes', '2026-12-12')[2] !== null
    && periodoDosRegistrosFamilia(['inicio' => '2026-02-30'], '2026-12-12')[2] !== null
    && periodoDosRegistrosFamilia(['inicio' => '2026-12-10', 'fim' => '2026-12-01'], '2026-12-12')[2] === 'A data inicial não pode ser depois da final.'
    && periodoDosRegistrosFamilia(['inicio' => '2025-12-11', 'fim' => '2026-12-12'], '2026-12-12')[2] === 'Escolha um período de até 366 dias.'
    && periodoDosRegistrosFamilia(['inicio' => '2025-12-12', 'fim' => '2026-12-12'], '2026-12-12')[2] === null);
afirmar('família: momento do banco (UTC) vira data e hora da escola e ISO 8601', momentoParaFamilia('2026-03-10 13:05:42.123')
    === ['data' => '2026-03-10', 'hora' => '10:05', 'momento' => '2026-03-10T13:05:42Z']
    && momentoParaFamilia('2026-03-11 02:30:00')['data'] === '2026-03-10');
afirmar('família: aviso guardado como link wa.me mostra o texto; o resto fica igual',
    textoDoAvisoFamilia('https://wa.me/5511999990001?text=Ol%C3%A1%2C%20tudo%20bem%3F') === 'Olá, tudo bem?'
    && textoDoAvisoFamilia('Aviso da escola') === 'Aviso da escola');
afirmar('família: paginação padrão 20, no máximo 100', paginacaoDaFamilia([]) === [1, 20, 0]
    && paginacaoDaFamilia(['pagina' => 3, 'por_pagina' => 500]) === [3, 100, 200] && paginacaoDaFamilia(['pagina' => -2, 'por_pagina' => 0]) === [1, 1, 0]);
afirmar('família: as escolas dos cadastros aparecem uma vez cada', escolasParaFamilia([
    ['id_escola' => 2, 'nome_escola' => 'B', 'municipio' => null], ['id_escola' => 1, 'nome_escola' => 'A', 'municipio' => 'X'],
    ['id_escola' => 2, 'nome_escola' => 'B', 'municipio' => null]]) === [
    ['id_escola' => 2, 'nome_escola' => 'B', 'municipio' => null], ['id_escola' => 1, 'nome_escola' => 'A', 'municipio' => 'X']]);

// O portão do envio automático (entregarMensagem): no Básico nada vai ao provedor sem o "Enviar" da escola.
$respTeste = ['telefone_responsavel' => '(11) 99999-0001', 'email_responsavel' => 'resp@exemplo.test'];
afirmar('canais do BioFrequência: valem em qualquer plano (só o servidor configura)',
    provedoresConfigurados() === ['whatsapp' => whatsappConfigurado(), 'email' => emailConfigurado(true)]);
afirmar('plano Básico: o WhatsApp fica pendente com o texto (sem link wa.me)', entregarMensagem('whatsapp', $respTeste, 'Aviso', 'Olá, tudo bem?', null,
    ['envio_automatico' => false, 'nome' => 'Escola']) === [ENVIO_SEM_PROVEDOR, 'Olá, tudo bem?', null, null]);
afirmar('plano Básico: e-mail fica pendente com o texto (sem remetente)', entregarMensagem('email', $respTeste, 'Aviso', 'Olá.', null,
    ['envio_automatico' => false]) === [ENVIO_SEM_PROVEDOR, 'Olá.', null, null]);
afirmar('plano Básico: sem contato continua erro', entregaManual('email', ['email_responsavel' => ''], 'Olá.')[0] === ENVIO_FALHOU
    && entregaManual('whatsapp', ['telefone_responsavel' => '123'], 'Olá.')[0] === ENVIO_FALHOU);
// O CI define WHATSAPP_* no ambiente do job: aqui o teste parte sem provedor e devolve depois.
$whatsappDoAmbiente = [getenv('WHATSAPP_API_URL'), getenv('WHATSAPP_TOKEN')];
putenv('WHATSAPP_API_URL');
putenv('WHATSAPP_TOKEN');
afirmar('"Enviar" da escola no Básico: vai ao canal do BioFrequência (aqui sem provedor: continua pendente, sem remetente)',
    entregarMensagem('whatsapp', $respTeste, 'Aviso', 'Oi', null, ['envio_automatico' => false, 'nome' => 'Escola'], true) === [ENVIO_SEM_PROVEDOR, 'Oi', null, null]
    && entregarMensagem('whatsapp', ['telefone_responsavel' => '123'], 'Aviso', 'Oi', null, ['envio_automatico' => false], true)[0] === ENVIO_FALHOU);
foreach (['WHATSAPP_API_URL' => $whatsappDoAmbiente[0], 'WHATSAPP_TOKEN' => $whatsappDoAmbiente[1]] as $variavel => $valor) {
    putenv($valor === false ? $variavel : "$variavel=$valor");
}
putenv('COBRANCA_ATIVA=1');
afirmar('cobrança ligada: sem saber a escola, o envio é manual', entregarMensagem('whatsapp', $respTeste, 'Aviso', 'Oi', null, null)[0] === ENVIO_SEM_PROVEDOR);
afirmar('cobrança ligada: a escola que diz ter envio automático, sem como conferir o plano no banco, fica no envio manual',
    entregarMensagem('whatsapp', $respTeste, 'Aviso', 'Oi', null, ['envio_automatico' => true])[0] === ENVIO_SEM_PROVEDOR
    && envioAutomaticoNaEntrega(['id_escola' => 1, 'envio_automatico' => true]) === false && envioAutomaticoNaEntrega(['envio_automatico' => false]) === false);
putenv('COBRANCA_ATIVA');

// Asaas: o corpo dos pedidos.
$corpoAssinatura = corpoDaAssinaturaAsaas('cus_1', 'pro', '2027-03-13', 7, 'carteira-do-socio', 50.0, 'https://site.test/');
afirmar('Asaas: assinatura mensal, forma de pagamento escolhida pela escola, valor do plano', $corpoAssinatura['billingType'] === 'UNDEFINED'
    && $corpoAssinatura['cycle'] === 'MONTHLY' && $corpoAssinatura['value'] === 450.0 && $corpoAssinatura['nextDueDate'] === '2027-03-13'
    && $corpoAssinatura['externalReference'] === 'escola:7' && $corpoAssinatura['customer'] === 'cus_1');
afirmar('Asaas: toda assinatura leva o split do sócio (50%)', count($corpoAssinatura['split']) === 1
    && $corpoAssinatura['split'][0]['walletId'] === 'carteira-do-socio' && $corpoAssinatura['split'][0]['percentualValue'] === 50.0
    && $corpoAssinatura['callback']['successUrl'] === 'https://site.test/escola?aba=plano');
$corpoSemSplit = corpoDaAssinaturaAsaas('cus_1', 'pro', '2027-03-13', 7, null, null, 'https://site.test/');
afirmar('Asaas: sem split (ASAAS_SEM_SPLIT=1) a assinatura vai sem o campo split', !array_key_exists('split', $corpoSemSplit)
    && $corpoSemSplit['value'] === 450.0);
$ambienteSplit = [getenv('ASAAS_SEM_SPLIT'), getenv('ASAAS_CARTEIRA_SOCIO'), getenv('ASAAS_API_URL'), getenv('ASAAS_API_KEY')];
putenv('ASAAS_API_URL=https://api-sandbox.asaas.com/v3');
putenv('ASAAS_API_KEY=chave-de-teste');
putenv('ASAAS_CARTEIRA_SOCIO');
putenv('ASAAS_SEM_SPLIT');
afirmar('Asaas: sem a carteira do sócio e sem ASAAS_SEM_SPLIT, a cobrança fica sem configuração', in_array('ASAAS_CARTEIRA_SOCIO', configuracaoAsaasFaltando(), true));
putenv('ASAAS_SEM_SPLIT=1');
afirmar('Asaas: com ASAAS_SEM_SPLIT=1 a carteira do sócio não é exigida', configuracaoAsaasFaltando() === [] && cobrancaSemSplit());
foreach (['ASAAS_SEM_SPLIT', 'ASAAS_CARTEIRA_SOCIO', 'ASAAS_API_URL', 'ASAAS_API_KEY'] as $i => $nome) {
    putenv($ambienteSplit[$i] === false ? $nome : "$nome={$ambienteSplit[$i]}");
}
$corpoAnual = corpoDaAssinaturaAsaas('cus_1', 'basico', '2027-03-13', 7, 'carteira-do-socio', 50.0, 'https://site.test/', 'anual');
afirmar('Asaas: assinatura anual: YEARLY, o preço anual e o mesmo split do sócio', $corpoAnual['cycle'] === 'YEARLY' && $corpoAnual['value'] === 3000.0
    && $corpoAnual['split'] === $corpoAssinatura['split'] && str_contains($corpoAnual['description'], 'anuidade'));
$corpoCiclo = corpoDaTrocaDeCicloAsaas('basico', 'anual');
afirmar('Asaas: troca para o anual manda YEARLY, o preço anual e updatePendingPayments, sem split', $corpoCiclo['cycle'] === 'YEARLY'
    && $corpoCiclo['value'] === 3000.0 && $corpoCiclo['updatePendingPayments'] === true && !array_key_exists('split', $corpoCiclo)
    && corpoDaTrocaDeCicloAsaas('pro', 'mensal')['cycle'] === 'MONTHLY' && corpoDaTrocaDeCicloAsaas('pro', 'mensal')['value'] === 450.0);
afirmar('Asaas: troca de plano na anual manda o preço anual, sem split', corpoDaTrocaDePlanoAsaas('pro', 'anual')['value'] === 4500.0
    && !array_key_exists('split', corpoDaTrocaDePlanoAsaas('pro', 'anual')));
$corpoTroca = corpoDaTrocaDePlanoAsaas('basico');
afirmar('Asaas: troca de plano sem o campo split (split vazio desligaria o repasse) e atualizando as cobranças em aberto',
    !array_key_exists('split', $corpoTroca) && $corpoTroca['value'] === 300.0 && $corpoTroca['updatePendingPayments'] === true);
afirmar('Asaas: o "$" da chave volta quando some no .env', chaveAsaasNormalizada('aact_hmlg_abc') === '$aact_hmlg_abc'
    && chaveAsaasNormalizada(' $aact_prod_abc ') === '$aact_prod_abc' && chaveAsaasNormalizada('') === null && chaveAsaasNormalizada(null) === null);
afirmar('Asaas: percentual do sócio (padrão 50; vírgula aceita; fora de 0-100 recusado)', percentualDoSocio(null) === 50.0 && percentualDoSocio('50') === 50.0
    && percentualDoSocio('33,5') === 33.5 && percentualDoSocio('0') === null && percentualDoSocio('101') === null && percentualDoSocio('abc') === null);
afirmar('Asaas: a recusa vem em português, com a explicação do Asaas',
    motivoDaFalhaAsaas(400, '{"errors":[{"code":"invalid_cpfCnpj","description":"O CPF/CNPJ informado é inválido."}]}') === 'O Asaas recusou: O CPF/CNPJ informado é inválido.'
    && str_contains(motivoDaFalhaAsaas(0, null), 'não respondeu') && str_contains(motivoDaFalhaAsaas(401, '{}'), 'chave'));
afirmar('Asaas: recusa do callback (conta sem o domínio do site) é reconhecida; outras recusas não',
    recusaPeloCallbackAsaas(400, ['errors' => [['code' => 'invalid_object',
        'description' => 'Não há nenhum domínio configurado em sua conta. Cadastre um site em Minha Conta na aba Informações.']]])
    && !recusaPeloCallbackAsaas(400, ['errors' => [['code' => 'invalid_cpfCnpj', 'description' => 'O CPF/CNPJ informado é inválido.']]])
    && !recusaPeloCallbackAsaas(401, ['errors' => [['description' => 'domínio']]]) && !recusaPeloCallbackAsaas(400, null));
afirmar('Asaas: 400 vira 422 (dado recusado); o resto 502',respostaDaFalhaAsaas(400) === [422, 'asaas_recusou'] && respostaDaFalhaAsaas(503) === [502, 'asaas_indisponivel']);
afirmar('Asaas: a referência da escola', referenciaDaEscola(12) === 'escola:12' && escolaDaReferencia('escola:12') === 12
    && escolaDaReferencia('escola:x') === null && escolaDaReferencia(null) === null);
afirmar('Asaas: a cobrança em aberto mais antiga', (cobrancaMaisAntiga([['id' => 'b', 'dueDate' => '2027-04-10'], ['id' => 'a', 'dueDate' => '2027-03-10', 'invoiceUrl' => 'u']])['id'] ?? '') === 'a'
    && cobrancaMaisAntiga([]) === null);
afirmar('CNPJ: dígitos verificadores', cnpjValido('11.222.333/0001-81') && !cnpjValido('11.222.333/0001-82') && !cnpjValido('00000000000000') && !cnpjValido('123'));
[$pedidoOk] = lerPedidoDeAssinatura(['plano' => 'pro', 'cpf_cnpj' => '11.222.333/0001-81', 'nome' => '  APM da  E.E. Teste ', 'email' => 'APM@Escola.test']);
afirmar('pedido de assinatura: CNPJ só com dígitos, nome e e-mail arrumados', $pedidoOk === ['plano' => 'pro', 'ciclo' => 'mensal', 'cpf_cnpj' => '11222333000181', 'nome' => 'APM da E.E. Teste', 'email' => 'apm@escola.test']);
afirmar('pedido de assinatura: ciclo anual aceito; outro ciclo recusado no campo "ciclo"',
    lerPedidoDeAssinatura(['ciclo' => 'anual'] + ['plano' => 'pro', 'cpf_cnpj' => '11222333000181', 'nome' => 'APM', 'email' => 'a@x.test'])[0]['ciclo'] === 'anual'
    && lerPedidoDeAssinatura(['plano' => 'pro', 'ciclo' => 'semanal'])[2] === 'ciclo');
afirmar('pedido de assinatura: CPF válido também serve', lerPedidoDeAssinatura(['plano' => 'basico', 'cpf_cnpj' => '529.982.247-25', 'nome' => 'Fulana', 'email' => 'f@x.test'])[0] !== null);
afirmar('pedido de assinatura: plano, documento, nome e e-mail conferidos (com o campo do erro)',
    lerPedidoDeAssinatura(['plano' => 'ouro'])[2] === 'plano'
    && lerPedidoDeAssinatura(['plano' => 'pro', 'cpf_cnpj' => '11.222.333/0001-82'])[2] === 'cpf_cnpj'
    && lerPedidoDeAssinatura(['plano' => 'pro', 'cpf_cnpj' => '11222333000181', 'nome' => 'A'])[2] === 'nome'
    && lerPedidoDeAssinatura(['plano' => 'pro', 'cpf_cnpj' => '11222333000181', 'nome' => 'APM', 'email' => 'x'])[2] === 'email');

// Avisos do Asaas (webhook): o que cada evento faz.
afirmar('eventos: cada tipo com a sua ação', acaoDoEventoAsaas('PAYMENT_CREATED') === 'cobranca_aberta' && acaoDoEventoAsaas('PAYMENT_CONFIRMED') === 'pago'
    && acaoDoEventoAsaas('PAYMENT_RECEIVED') === 'pago' && acaoDoEventoAsaas('PAYMENT_OVERDUE') === 'atrasado'
    && acaoDoEventoAsaas('PAYMENT_REFUNDED') === 'estornado' && acaoDoEventoAsaas('PAYMENT_CHARGEBACK_REQUESTED') === 'estornado'
    && acaoDoEventoAsaas('PAYMENT_PARTIALLY_REFUNDED') === 'estorno_parcial' && acaoDoEventoAsaas('SUBSCRIPTION_DELETED') === 'assinatura_encerrada'
    && acaoDoEventoAsaas('SUBSCRIPTION_INACTIVATED') === 'assinatura_encerrada' && acaoDoEventoAsaas('SUBSCRIPTION_SPLIT_DISABLED') === 'alerta_split');
afirmar('eventos: divergência de split (cobrança ou assinatura) alerta a equipe', acaoDoEventoAsaas('PAYMENT_SPLIT_DIVERGENCE_BLOCK') === 'alerta_split'
    && acaoDoEventoAsaas('SUBSCRIPTION_SPLIT_DIVERGENCE_BLOCK') === 'alerta_split' && in_array('alerta_split', ACOES_QUE_ALERTAM, true));
afirmar('eventos: os desconhecidos são ignorados', acaoDoEventoAsaas('PAYMENT_SPLIT_DONE') === 'ignorar' && acaoDoEventoAsaas('QUALQUER_COISA') === 'ignorar');
$eventoPago = ['id' => 'evt_1', 'event' => 'PAYMENT_RECEIVED', 'payment' => ['id' => 'pay_1', 'subscription' => 'sub_1', 'dueDate' => '2027-03-13',
    'value' => 500, 'invoiceUrl' => 'https://asaas.test/i/pay_1', 'status' => 'RECEIVED']];
afirmar('eventos: a cobrança e a assinatura do aviso', cobrancaDoEvento($eventoPago) === ['id' => 'pay_1', 'assinatura' => 'sub_1', 'dueDate' => '2027-03-13',
    'invoiceUrl' => 'https://asaas.test/i/pay_1', 'value' => 500.0, 'status' => 'RECEIVED']
    && assinaturaAsaasDoEvento($eventoPago) === 'sub_1' && assinaturaAsaasDoEvento(['subscription' => ['id' => 'sub_9']]) === 'sub_9'
    && cobrancaDoEvento(['payment' => ['id' => 'p', 'dueDate' => '13/03/2027']]) === ['id' => 'p']);
$inicio = ['plano' => 'pro', 'plano_pendente' => null, 'situacao' => 'aguardando_pagamento', 'cobranca_atual_id' => null,
    'link_pagamento' => null, 'vencimento' => null, 'pago_ate' => null, 'em_atraso_desde' => null];
$criada = assinaturaDepoisDoEvento($inicio, 'cobranca_aberta', ['id' => 'pay_1', 'dueDate' => '2027-03-13', 'invoiceUrl' => 'https://asaas.test/i/pay_1', 'status' => 'PENDING']);
afirmar('evento: cobrança criada guarda o link e o vencimento', $criada['cobranca_atual_id'] === 'pay_1' && $criada['link_pagamento'] === 'https://asaas.test/i/pay_1'
    && $criada['vencimento'] === '2027-03-13' && $criada['situacao'] === 'aguardando_pagamento');
afirmar('evento: a cobrança do mês seguinte não toma o lugar da que está em aberto',
    assinaturaDepoisDoEvento($criada, 'cobranca_aberta', ['id' => 'pay_2', 'dueDate' => '2027-04-13', 'invoiceUrl' => 'x', 'status' => 'PENDING']) === $criada);
afirmar('evento: atualização de cobrança já paga não vira link', assinaturaDepoisDoEvento($inicio, 'cobranca_aberta', ['id' => 'pay_1', 'dueDate' => '2027-03-13', 'status' => 'RECEIVED']) === $inicio);
$paga = assinaturaDepoisDoEvento($criada, 'pago', cobrancaDoEvento($eventoPago));
afirmar('evento: pagamento confirmado = ativa, pago até o mês seguinte, sem link', $paga['situacao'] === 'ativa' && $paga['pago_ate'] === '2027-04-13'
    && $paga['cobranca_atual_id'] === null && $paga['link_pagamento'] === null && $paga['em_atraso_desde'] === null);
afirmar('evento: com o pagamento, a escola vira Pro', direitosDaEscola($paga, true, '2027-03-14')['plano_efetivo'] === 'pro');
afirmar('evento: o pagamento de uma cobrança antiga não encurta o período pago',
    assinaturaDepoisDoEvento($paga, 'pago', ['id' => 'pay_0', 'dueDate' => '2027-02-13', 'value' => 500.0])['pago_ate'] === '2027-04-13');
$atrasada = assinaturaDepoisDoEvento($paga, 'atrasado', ['id' => 'pay_2', 'dueDate' => '2027-04-13', 'invoiceUrl' => 'https://asaas.test/i/pay_2']);
afirmar('evento: mensalidade vencida = em atraso, com o link dela', $atrasada['situacao'] === 'em_atraso' && $atrasada['em_atraso_desde'] === '2027-04-13'
    && $atrasada['link_pagamento'] === 'https://asaas.test/i/pay_2' && $atrasada['pago_ate'] === '2027-04-13');
afirmar('evento: em atraso, o Pro vale na carência e depois vira Básico', direitosDaEscola($atrasada, true, '2027-04-20')['plano_efetivo'] === 'pro'
    && direitosDaEscola($atrasada, true, '2027-04-21')['plano_efetivo'] === 'basico');
afirmar('evento: vencida antes do fim do período pago encurta o período', assinaturaDepoisDoEvento($paga, 'atrasado', ['id' => 'pay_x', 'dueDate' => '2027-03-20'])['pago_ate'] === '2027-03-20');
$regularizada = assinaturaDepoisDoEvento($atrasada, 'pago', ['id' => 'pay_2', 'dueDate' => '2027-04-13', 'value' => 500.0]);
afirmar('evento: pagar a atrasada volta a ativa', $regularizada['situacao'] === 'ativa' && $regularizada['em_atraso_desde'] === null
    && $regularizada['pago_ate'] === '2027-05-13' && $regularizada['cobranca_atual_id'] === null);
$estornada = assinaturaDepoisDoEvento($regularizada, 'estornado', ['id' => 'pay_2', 'dueDate' => '2027-04-13']);
afirmar('evento: estorno tira o mês do período pago e deixa em atraso', $estornada['situacao'] === 'em_atraso' && $estornada['pago_ate'] === '2027-04-13');
$encerrada = assinaturaDepoisDoEvento($criada, 'assinatura_encerrada', []);
afirmar('evento: assinatura removida no Asaas = cancelada, sem link', $encerrada['situacao'] === 'cancelada' && $encerrada['link_pagamento'] === null);
$pagaDepoisDeCancelar = assinaturaDepoisDoEvento(['situacao' => 'cancelada'] + $paga, 'pago', ['id' => 'pay_1', 'dueDate' => '2027-03-13', 'value' => 500.0]);
afirmar('evento: pagamento avisado depois do cancelamento (ex.: PAYMENT_RECEIVED do cartão) não reativa a assinatura',
    $pagaDepoisDeCancelar['situacao'] === 'cancelada' && $pagaDepoisDeCancelar['pago_ate'] === '2027-04-13' && !temAssinaturaViva($pagaDepoisDeCancelar + ['asaas_assinatura_id' => 'sub_1']));
$cortesia = ['situacao' => 'cortesia'] + $inicio;
afirmar('evento: nenhum aviso do Asaas tira a cortesia', assinaturaDepoisDoEvento($cortesia, 'atrasado', ['id' => 'p', 'dueDate' => '2027-03-01'])['situacao'] === 'cortesia'
    && assinaturaDepoisDoEvento($cortesia, 'assinatura_encerrada', [])['situacao'] === 'cortesia'
    && assinaturaDepoisDoEvento($cortesia, 'pago', ['id' => 'p', 'dueDate' => '2027-03-01', 'value' => 500.0])['situacao'] === 'cortesia');
$querPro = ['plano' => 'basico', 'plano_pendente' => 'pro', 'situacao' => 'ativa', 'pago_ate' => '2027-03-13'] + $inicio;
afirmar('evento: troca para o Pro só com o pagamento do valor do Pro',
    assinaturaDepoisDoEvento($querPro, 'pago', ['id' => 'p', 'dueDate' => '2027-03-13', 'value' => 300.0])['plano'] === 'basico'
    && assinaturaDepoisDoEvento($querPro, 'pago', ['id' => 'p', 'dueDate' => '2027-03-13', 'value' => 500.0])['plano'] === 'pro'
    && assinaturaDepoisDoEvento($querPro, 'pago', ['id' => 'p', 'dueDate' => '2027-03-13', 'value' => 500.0])['plano_pendente'] === null);
$anualPaga = assinaturaDepoisDoEvento(['ciclo' => 'anual'] + $inicio, 'pago', ['id' => 'p', 'dueDate' => '2027-03-13', 'value' => 4500.0]);
afirmar('evento anual: o pagamento confirmado cobre um ano', $anualPaga['situacao'] === 'ativa' && $anualPaga['pago_ate'] === '2028-03-13');
$anualQuerPro = ['ciclo' => 'anual', 'plano' => 'basico', 'plano_pendente' => 'pro', 'situacao' => 'ativa', 'pago_ate' => '2028-03-13'] + $inicio;
afirmar('evento anual: a troca pendente só vale com a anuidade do plano novo (a renovação)',
    assinaturaDepoisDoEvento($anualQuerPro, 'pago', ['id' => 'p', 'dueDate' => '2027-04-13', 'value' => 3000.0])['plano'] === 'basico'
    && assinaturaDepoisDoEvento($anualQuerPro, 'pago', ['id' => 'p', 'dueDate' => '2028-03-13', 'value' => 4500.0])['plano'] === 'pro'
    && assinaturaDepoisDoEvento($anualQuerPro, 'pago', ['id' => 'p', 'dueDate' => '2028-03-13', 'value' => 4500.0])['pago_ate'] === '2029-03-13'
    && assinaturaDepoisDoEvento(['plano' => 'pro', 'plano_pendente' => 'basico'] + $anualQuerPro, 'pago', ['id' => 'p', 'dueDate' => '2028-03-13', 'value' => 3000.0])['plano'] === 'basico');
[$assuntoAlerta, $textoAlerta] = alertaDoEventoAsaas(['id' => 'evt_9', 'event' => 'SUBSCRIPTION_SPLIT_DISABLED',
    'subscription' => ['id' => 'sub_1', 'split' => [['disabledReason' => 'Carteira inválida']]]], 'alerta_split', 'E.E. Teste');
afirmar('alerta do split: diz o evento, a escola e o motivo', str_contains($assuntoAlerta, 'SUBSCRIPTION_SPLIT_DISABLED') && str_contains($assuntoAlerta, 'E.E. Teste')
    && str_contains($textoAlerta, 'Motivo: Carteira inválida') && str_contains($textoAlerta, 'Assinatura: sub_1') && str_contains($textoAlerta, 'desligou o split'));

// ---------- assistente com IA ----------
afirmar('assistente: IA desligada ou sem configuração = indisponível, sem perguntas',
    situacaoDoAssistente(false, true, false, 'pro', 0, 50) === ['disponivel' => false, 'motivo' => 'ia_desligada', 'perguntas_restantes_hoje' => 0]
    && situacaoDoAssistente(true, false, true, 'pro', 0, 50)['motivo'] === 'ia_desligada');
afirmar('assistente: cobrança ligada exige o Pro; desligada, qualquer escola usa',
    situacaoDoAssistente(true, true, true, 'basico', 0, 50)['motivo'] === 'recurso_do_plano_pro'
    && situacaoDoAssistente(true, true, true, 'pro', 0, 50) === ['disponivel' => true, 'motivo' => null, 'perguntas_restantes_hoje' => 50]
    && situacaoDoAssistente(true, true, false, 'basico', 0, 50)['disponivel'] === true);
afirmar('assistente: limite do dia', situacaoDoAssistente(true, true, true, 'pro', 49, 50)['perguntas_restantes_hoje'] === 1
    && situacaoDoAssistente(true, true, true, 'pro', 50, 50) === ['disponivel' => false, 'motivo' => 'limite_diario', 'perguntas_restantes_hoje' => 0]
    && situacaoDoAssistente(true, true, true, 'pro', 60, 50)['perguntas_restantes_hoje'] === 0);
afirmar('assistente: mensagens - o Pro aponta Escola › Plano para a gestão e "fale com a gestão" para o resto',
    str_contains(mensagemDoAssistente('recurso_do_plano_pro', true), 'Escola › Plano')
    && str_contains(mensagemDoAssistente('recurso_do_plano_pro', false), 'Fale com a gestão')
    && mensagemDoAssistente('desconhecido', true) === IA_MOTIVOS['ia_desligada']);
afirmar('assistente: IA_LIMITE_DIARIO (padrão 15, máximo 1000), IA_LIMITE_DIARIO_TOTAL (padrão 40) e IA_MODELO (fora do formato, o padrão)',
    limiteDiarioDoValor(null) === 15 && limiteDiarioDoValor('') === 15 && limiteDiarioDoValor('0') === 15 && limiteDiarioDoValor('abc') === 15
    && limiteDiarioDoValor(' 20 ') === 20 && limiteDiarioDoValor('5000') === 1000
    && limiteDiarioDoValor(null, IA_LIMITE_TOTAL_PADRAO) === 40 && limiteDiarioDoValor('8', IA_LIMITE_TOTAL_PADRAO) === 8
    && IA_LIMITE_DIARIO_PADRAO < IA_LIMITE_TOTAL_PADRAO
    && modeloDoValor(null) === IA_MODELO_PADRAO && modeloDoValor('@cf/meta/llama-3.1-8b-instruct') === '@cf/meta/llama-3.1-8b-instruct'
    && modeloDoValor('https://outro.site/x') === IA_MODELO_PADRAO && modeloDoValor('@cf/../../x y') === IA_MODELO_PADRAO);
afirmar('assistente: endereço do Workers AI', urlDoModelo('https://api.cloudflare.com/client/v4/', 'abc123', IA_MODELO_PADRAO)
    === 'https://api.cloudflare.com/client/v4/accounts/abc123/ai/run/@cf/meta/llama-3.3-70b-instruct-fp8-fast');
afirmar('assistente: pergunta - espaços juntados, mínimo 3 e máximo 500 caracteres',
    lerPergunta("  Quais   turmas\n atrasam? ")[0] === 'Quais turmas atrasam?' && lerPergunta('oi')[0] === null
    && lerPergunta(null)[1] !== null && lerPergunta(str_repeat('a', 501))[0] === null && lerPergunta(str_repeat('á', 500))[0] !== null);
afirmar('assistente: período - padrão de 30 dias até hoje; fim no futuro vira hoje; invertido, inválido ou longo demais é recusado',
    lerPeriodoDaPergunta(null, '2027-03-30')[0] === ['inicio' => '2027-03-01', 'fim' => '2027-03-30']
    && lerPeriodoDaPergunta(['inicio' => '2027-03-01', 'fim' => '2027-12-31'], '2027-03-30')[0] === ['inicio' => '2027-03-01', 'fim' => '2027-03-30']
    && lerPeriodoDaPergunta(['inicio' => '2027-03-10', 'fim' => '2027-03-01'], '2027-03-30')[0] === null
    && lerPeriodoDaPergunta(['inicio' => '2027-02-30', 'fim' => '2027-03-01'], '2027-03-30')[0] === null
    && lerPeriodoDaPergunta('março', '2027-03-30')[0] === null
    && lerPeriodoDaPergunta(['inicio' => '2025-01-01', 'fim' => '2027-03-01'], '2027-03-30')[0] === null);
afirmar('assistente: período anterior do mesmo tamanho', periodoAnterior(['inicio' => '2027-03-01', 'fim' => '2027-03-30'])
    === ['inicio' => '2027-01-30', 'fim' => '2027-02-28']);

// Escola com três alunos; o 99 é de outra escola e não pode entrar em nada.
$diasIa = ['2027-03-01', '2027-03-02', '2027-03-03', '2027-03-04', '2027-03-05'];
$dadosIa = [
    'periodo' => ['inicio' => '2027-03-01', 'fim' => '2027-03-05'],
    'anterior' => ['inicio' => '2027-02-24', 'fim' => '2027-02-28'],
    'config' => CONFIGURACAO_PADRAO,
    'turma' => null,
    'turmas' => [['id_sala' => 1, 'nome_sala' => '1A', 'periodo_sala' => 'Matutino'], ['id_sala' => 2, 'nome_sala' => '2B', 'periodo_sala' => 'Vespertino']],
    'alunos' => [
        // Campos que não deveriam estar aqui, de propósito: nada disso pode sair.
        ['id_aluno' => 1, 'nome_aluno' => 'Ana Beatriz Souza', 'id_sala' => 1, 'nome_sala' => '1A', 'cadastrado_em' => null,
         'cpf' => '123.456.789-09', 'telefone' => '(11) 98888-7777', 'email' => 'mae.ana@familia.test', 'responsavel' => 'Maria Souza'],
        ['id_aluno' => 2, 'nome_aluno' => 'Bruno Lima', 'id_sala' => 1, 'nome_sala' => '1A', 'cadastrado_em' => null],
        ['id_aluno' => 3, 'nome_aluno' => 'Carla Dias', 'id_sala' => 2, 'nome_sala' => '2B', 'cadastrado_em' => null],
    ],
    'dias_letivos' => $diasIa,
    'dias_letivos_anterior' => ['2027-02-24', '2027-02-25', '2027-02-26'],
    'atrasos' => [1 => ['2027-03-01', '2027-03-02', '2027-03-03', '2027-02-25'], 2 => ['2027-03-04'], 99 => ['2027-03-01', '2027-03-02']],
    'saidas' => [1 => ['2027-03-05'], 99 => ['2027-03-03']],
    'alertas' => [
        ['id_aluno' => 1, 'nome_aluno' => 'Ana Beatriz Souza', 'id_sala' => 1, 'turma' => '1A', 'tipo' => 'atrasos', 'prioridade' => 'alta', 'ocorrencias' => 3, 'taxa' => 60.0],
        ['id_aluno' => 99, 'nome_aluno' => 'Zeca de Outra Escola', 'id_sala' => 7, 'turma' => '9Z', 'tipo' => 'atrasos', 'prioridade' => 'alta', 'ocorrencias' => 2, 'taxa' => 40.0],
    ],
    'notificacoes' => ['pendentes' => '2', 'com_erro' => 1],
    'citados' => [3],
];
[$contextoIa, $pseudonimosIa] = contextoParaIa($dadosIa);
$alunosIa = array_column($contextoIa['alunos'], null, 'aluno');
afirmar('assistente: pseudônimos na ordem de quem tem mais ocorrências; o citado sem ocorrência entra no fim',
    $pseudonimosIa === [1 => 'Aluno 1', 2 => 'Aluno 2', 3 => 'Aluno 3']
    && $alunosIa['Aluno 1']['entradas_atrasadas'] === 3 && $alunosIa['Aluno 1']['saidas_antecipadas'] === 1
    && $alunosIa['Aluno 1']['entradas_atrasadas_periodo_anterior'] === 1 && $alunosIa['Aluno 1']['taxa_atrasos_percentual'] === 60.0
    && $alunosIa['Aluno 3']['entradas_atrasadas'] === 0 && $alunosIa['Aluno 3']['turma'] === '2B');
afirmar('assistente: totais da escola e por turma só com os alunos da escola (o de outra escola não conta)',
    $contextoIa['escola']['alunos_ativos'] === 3 && $contextoIa['escola']['entradas_atrasadas'] === 4 && $contextoIa['escola']['saidas_antecipadas'] === 1
    && $contextoIa['escola']['entradas_atrasadas_periodo_anterior'] === 1
    && array_column($contextoIa['turmas'], 'entradas_atrasadas', 'turma') === ['1A' => 4, '2B' => 0]
    && count($contextoIa['alertas_atuais']['lista']) === 1 && $contextoIa['alertas_atuais']['lista'][0]['aluno'] === 'Aluno 1'
    && $contextoIa['avisos_as_familias'] === ['pendentes' => 2, 'com_erro' => 1]);
$perguntaIa = perguntaSemDadosPessoais('Como está a ana beatriz souza (CPF 123.456.789-09, mãe no (11) 98888-7777 ou mae.ana@familia.test) '
    . 'perto da Carla Dias e do Pedro Alves em 01/03/2027?', [1 => 'Ana Beatriz Souza', 2 => 'Bruno Lima', 3 => 'Carla Dias', 4 => 'Pedro Alves'], $pseudonimosIa);
afirmar('assistente: a pergunta sai sem nomes (pseudônimo ou "fora destes dados"), CPF, telefone e e-mail; a data fica',
    str_contains($perguntaIa, 'Como está a Aluno 1') && str_contains($perguntaIa, 'perto da Aluno 3') && str_contains($perguntaIa, 'um aluno fora destes dados')
    && str_contains($perguntaIa, 'em 01/03/2027') && !str_contains($perguntaIa, '123.456') && !str_contains($perguntaIa, '98888')
    && !str_contains($perguntaIa, '@familia') && !preg_match('/ana beatriz|carla dias|pedro alves/iu', $perguntaIa));
afirmar('assistente: alunos citados pelo nome completo, sem confundir pedaço de palavra',
    alunosCitadosNaPergunta('e a CARLA DIAS?', [3 => 'Carla Dias', 4 => 'Carla Di']) === [3]
    && alunosCitadosNaPergunta('Bruno Limaverde', [2 => 'Bruno Lima']) === []);
$nomesComAcento = [5 => 'JOÃO PEDRO DA SILVA', 6 => 'MARIA  EDUARDA SOUZA', 7 => 'Lucas Araújo'];
$perguntaSemAcento = perguntaSemDadosPessoais('Como está o joao pedro da silva? E a Maria Eduarda Souza e o LUCAS ARAUJO?',
    $nomesComAcento, [5 => 'Aluno 1', 6 => 'Aluno 2']);
afirmar('assistente: nome escrito sem acento, com espaços diferentes do cadastro ou em maiúsculas também é trocado',
    $perguntaSemAcento === 'Como está o Aluno 1? E a Aluno 2 e o um aluno fora destes dados?'
    && alunosCitadosNaPergunta('e o joão  pedro da silva? e a maria eduarda souza?', $nomesComAcento) === [5, 6]
    && alunosCitadosNaPergunta('Joaopedro da Silva', $nomesComAcento) === []);
afirmar('assistente: intervalo de datas fica inteiro; telefone e CPF ao lado de data saem',
    perguntaSemDadosPessoais('Atrasos entre 01/11/2026 - 30/11/2026 e de 01/11 a 2026-11-30?', [], [])
        === 'Atrasos entre 01/11/2026 - 30/11/2026 e de 01/11 a 2026-11-30?'
    && perguntaSemDadosPessoais('Em 01/11/2026 ligaram de 11 98888-7777 e CPF 12345678909', [], [])
        === 'Em 01/11/2026 ligaram de [número removido] e CPF [número removido]');
$payloadIa = json_encode(mensagensParaIa($contextoIa, $perguntaIa), JSON_UNESCAPED_UNICODE);
afirmar('assistente: nenhum nome, CPF, telefone, e-mail, responsável nem dado da outra escola no que vai ao modelo',
    !preg_match('/Ana Beatriz|Bruno Lima|Carla Dias|Maria Souza|Zeca|9Z|123\.456|98888|familia\.test/u', $payloadIa)
    && str_contains($payloadIa, 'Aluno 1') && str_contains($payloadIa, 'DADOS DA ESCOLA (JSON)')
    && mensagensParaIa($contextoIa, 'x')[0]['role'] === 'system' && str_contains(mensagensParaIa($contextoIa, 'x')[0]['content'], 'Não invente'));
$nomesIa = ['Aluno 1' => 'Ana Beatriz Souza', 'Aluno 2' => 'Bruno Lima', 'Aluno 12' => 'Lia Doze'];
afirmar('assistente: a resposta volta com os nomes (Aluno 12 não vira "Aluno 1" + 2; pseudônimo desconhecido fica)',
    respostaComNomes('Aluno 1 e Aluno 2 atrasam; Aluno 12 saiu cedo; Aluno 7 não existe.', $nomesIa)
    === 'Ana Beatriz Souza e Bruno Lima atrasam; Lia Doze saiu cedo; Aluno 7 não existe.');
afirmar('assistente: contagem com "aluno" não vira nome (só o pseudônimo "Aluno N" sem unidade depois)',
    respostaComNomes('Houve aluno 3 vezes atrasado; Aluno 2 dias seguidos; Aluno 1 50% das aulas; Aluno 1, de novo.', $nomesIa + ['Aluno 3' => 'Ana Clara Lima'])
    === 'Houve aluno 3 vezes atrasado; Aluno 2 dias seguidos; Ana Beatriz Souza 50% das aulas; Ana Beatriz Souza, de novo.'
    && respostaComNomes('Aluno 2 atrasou e Aluno 1 saiu cedo.', $nomesIa) === 'Bruno Lima atrasou e Ana Beatriz Souza saiu cedo.');
afirmar('assistente: ida e volta - o pseudônimo de cada aluno volta ao nome dele',
    respostaComNomes(implode(', ', $pseudonimosIa), array_combine($pseudonimosIa, array_map(fn($id) => array_column($dadosIa['alunos'], 'nome_aluno', 'id_aluno')[$id], array_keys($pseudonimosIa))))
    === 'Ana Beatriz Souza, Bruno Lima, Carla Dias');
afirmar('assistente: texto da resposta do Workers AI (result.response ou formato de chat)',
    textoDaRespostaIa(['result' => ['response' => ' Olá '], 'success' => true]) === 'Olá'
    && textoDaRespostaIa(['result' => ['choices' => [['message' => ['content' => 'Oi']]]]]) === 'Oi'
    && textoDaRespostaIa(['result' => ['response' => '']]) === null && textoDaRespostaIa(null) === null
    && textoDaRespostaIa(['success' => false, 'errors' => [['code' => 10000]]]) === null);
$muitosAlunos = $dadosIa;
$muitosAlunos['alunos'] = array_map(fn($n) => ['id_aluno' => $n, 'nome_aluno' => "Aluno Real $n", 'id_sala' => 1, 'nome_sala' => '1A', 'cadastrado_em' => null], range(1, 50));
$muitosAlunos['atrasos'] = array_fill_keys(range(1, 50), ['2027-03-01']);
$muitosAlunos['citados'] = [50];
[$contextoMuitos] = contextoParaIa($muitosAlunos);
afirmar('assistente: no máximo 40 alunos na lista (mais o citado), com quantos ficaram de fora',
    count($contextoMuitos['alunos']) === 41 && $contextoMuitos['alunos_com_ocorrencia_fora_da_lista'] === 10);

// ---------- migrações automáticas ----------
$migracoesReais = migracoesDoDiretorio(__DIR__ . '/../database/migrations');
afirmar('migrações: lê os arquivos NNN_nome.sql em ordem', array_slice(array_keys($migracoesReais), 0, 3) === [1, 2, 3]
    && array_keys($migracoesReais) === array_values(array_unique(array_keys($migracoesReais))));
afirmar('migrações: a 014 existe e é manual', isset($migracoesReais[14]) && 14 < MIGRACAO_AUTOMATICA_DESDE);
$exemplo = [14 => 'a/014_x.sql', 16 => 'a/016_z.sql', 15 => 'a/015_y.sql'];
afirmar('migrações: só as a partir da 015 que faltam, em ordem',
    array_keys(migracoesParaAplicar($exemplo, [])) === [15, 16]);
afirmar('migrações: as registradas ficam de fora', array_keys(migracoesParaAplicar($exemplo, [15])) === [16]);
afirmar('migrações: registro em texto também vale', migracoesParaAplicar($exemplo, ['15', '16']) === []);
afirmar('migrações: BEGIN no arquivo é recusado', problemaNaMigracaoAutomatica("BEGIN;\nALTER TABLE x ADD COLUMN y INT;\nCOMMIT;") !== null);
afirmar('migrações: BEGIN só em comentário não conta', problemaNaMigracaoAutomatica("-- BEGIN; aqui não\nALTER TABLE x ADD COLUMN y INT;") === null);
afirmar('migrações: BEGIN dentro de DO $$ não conta', problemaNaMigracaoAutomatica("DO \$\$ BEGIN\n  PERFORM 1;\nEND \$\$;") === null);
afirmar('migrações: índice CONCURRENTLY é recusado', problemaNaMigracaoAutomatica('CREATE INDEX CONCURRENTLY ix ON t (c);') !== null);
foreach ($migracoesReais as $numeroMigracao => $arquivoMigracao) {
    if ($numeroMigracao >= MIGRACAO_AUTOMATICA_DESDE) {
        afirmar('migração automática ' . basename($arquivoMigracao) . ' segue as regras',
            problemaNaMigracaoAutomatica((string) file_get_contents($arquivoMigracao)) === null);
    }
}

// ---------- registros feitos sem internet (helpers/registroOffline.php) ----------
afirmar('id_local: UUID v7 do .NET (minúsculas)', problemaNoIdLocal('019b1a2e-7c4d-7f00-8a1b-0123456789ab') === null);
afirmar('id_local: maiúsculas também valem', problemaNoIdLocal('019B1A2E-7C4D-7F00-8A1B-0123456789AB') === null);
afirmar('id_local: sem hífens é recusado', problemaNoIdLocal('019b1a2e7c4d7f008a1b0123456789ab') !== null);
afirmar('id_local: com chaves é recusado', problemaNoIdLocal('{019b1a2e-7c4d-7f00-8a1b-0123456789ab}') !== null);
afirmar('id_local: caractere fora do hexadecimal', problemaNoIdLocal('019b1a2e-7c4d-7f00-8a1b-0123456789ag') !== null);
afirmar('id_local: número não é UUID', problemaNoIdLocal(12345) !== null);
afirmar('id_local: injeção recusada', problemaNoIdLocal("019b1a2e-7c4d-7f00-8a1b-0123456789ab' OR 1=1") !== null);
$agoraOffline = new DateTimeImmutable('2026-12-12 15:00:00', new DateTimeZone('UTC')); // 12h em São Paulo
afirmar('momento offline: obrigatório com id_local', str_contains((string) problemaNoMomentoOffline(null, $agoraOffline), 'AAAA-MM-DD HH:MM'));
afirmar('momento offline: de agora vale', problemaNoMomentoOffline('2026-12-12 15:00:00', $agoraOffline) === null);
afirmar('momento offline: 6 dias atrás vale', problemaNoMomentoOffline('2026-12-06 15:00:00', $agoraOffline) === null);
afirmar('momento offline: exatamente 7 dias vale', problemaNoMomentoOffline('2026-12-05 15:00:00', $agoraOffline) === null);
afirmar('momento offline: 7 dias e 1 minuto é recusado', problemaNoMomentoOffline('2026-12-05 14:59:00', $agoraOffline) !== null);
$foraDaJanela = (string) problemaNoMomentoOffline('2026-12-04 10:40:00', $agoraOffline);
afirmar('momento offline: 8 dias atrás é recusado com a data local e o caminho da planilha',
    str_contains($foraDaJanela, '7 dias') && str_contains($foraDaJanela, '04/12/2026 às 07:40') && str_contains($foraDaJanela, 'planilha'));
afirmar('momento offline: o futuro (até +5 min) fica com lerMomentoDoEvento', problemaNoMomentoOffline('2026-12-12 15:04:00', $agoraOffline) === null);
afirmar('aviso offline: 30 minutos depois ainda não leva o aviso de atraso', avisoOfflineAtrasado('2026-12-12 14:30:00', $agoraOffline) === false);
afirmar('aviso offline: 31 minutos depois leva o aviso de atraso', avisoOfflineAtrasado('2026-12-12 14:29:00', $agoraOffline) === true);
afirmar('aviso offline: na hora não leva', avisoOfflineAtrasado('2026-12-12 15:00:00', $agoraOffline) === false);
afirmar('aviso offline: envio direto (sem guardado_em) nunca leva, mesmo com horário antigo', avisoOfflineAtrasado(null, $agoraOffline) === false);
afirmar('guardado_em: UTC com segundos vale', guardadoEmUtc('2026-12-12 14:10:05', $agoraOffline) === '2026-12-12 14:10:05');
afirmar('guardado_em: no futuro (relógio adiantado) vale agora', guardadoEmUtc('2026-12-12 15:20:00', $agoraOffline) === '2026-12-12 15:00:00');
afirmar('guardado_em: sem os segundos é recusado', guardadoEmUtc('2026-12-12 14:10', $agoraOffline) === null);
afirmar('guardado_em: data impossível é recusada', guardadoEmUtc('2026-02-30 10:00:00', $agoraOffline) === null);
afirmar('guardado_em: número é recusado', guardadoEmUtc(1765548000, $agoraOffline) === null);
$avisoAtrasado = mensagemAvisoRegistro('E.E. Teste', 'Ana', 'atraso', '2026-12-12', '07:40', 'Ônibus', null, true);
afirmar('aviso com atraso: mostra o horário original e explica o atraso no fim',
    str_contains($avisoAtrasado, 'entrada atrasada de Ana em 12/12/2026 às 07:40')
    && str_ends_with($avisoAtrasado, 'Motivo: Ônibus. Aviso enviado com atraso: o registro ficou guardado no computador da escola até a conexão voltar.'));
afirmar('aviso na hora: sem o texto do atraso', !str_contains(mensagemAvisoRegistro('E.E. Teste', 'Ana', 'atraso', '2026-12-12', '07:40', null, null), 'com atraso'));
afirmar('migração 024 registrada para o health.php', (OBJETOS_POR_MIGRACAO['024'] ?? null) === ['tb_registro_offline', 'tb_registro_offline.pos_processado_em']);
afirmar('migração 025 registrada para o health.php', (OBJETOS_POR_MIGRACAO['025'] ?? null) === ['tb_log_acesso_dado']);

// ---------- conversa com o assistente (migração 027) ----------
afirmar('migração 027 registrada para o health.php', (OBJETOS_POR_MIGRACAO['027'] ?? null) === ['tb_conversa_assistente_ia']);
$chaveConversa = chaveDaConversaIa(chaveBiometria(str_repeat('ab', 32)));
afirmar('conversa IA: sem BIOMETRIA_CHAVE não há chave (nada é guardado)', chaveDaConversaIa(null) === null);
afirmar('conversa IA: chave própria de 32 bytes, diferente da chave da biometria',
    is_string($chaveConversa) && strlen($chaveConversa) === 32 && $chaveConversa !== chaveBiometria(str_repeat('ab', 32)));
$cifradaConversa = cifrarDado('Como está a Ana Souza?', $chaveConversa, contextoDaConversaIa(1, 7));
afirmar('conversa IA: abre só para a mesma escola e a mesma conta',
    decifrarDado($cifradaConversa, $chaveConversa, contextoDaConversaIa(1, 7)) === 'Como está a Ana Souza?'
    && decifrarDado($cifradaConversa, $chaveConversa, contextoDaConversaIa(1, 8)) === null
    && decifrarDado($cifradaConversa, $chaveConversa, contextoDaConversaIa(2, 7)) === null
    && !str_contains($cifradaConversa, 'Ana'));
afirmar('conversa IA: 30 dias', IA_CONVERSA_DIAS === 30);
afirmar('conversa IA: ver e apagar a própria conversa vale com a escola bloqueada',
    endpointLiberadoSemAssinatura('ia/conversa.php') && endpointLiberadoSemAssinatura('ia/limparConversa.php')
    && !endpointLiberadoSemAssinatura('ia/perguntar.php'));

// ---------- LGPD: documentos legais e aceites ----------
$hashTexto = hash('sha256', 'texto dos termos');
$versaoTermos = DOCUMENTOS_LEGAIS['termos-de-uso']['versao'];
[$aceiteOk] = lerAceite(['documento' => 'termos-de-uso', 'versao' => $versaoTermos, 'hash_sha256' => strtoupper($hashTexto)], 'coordenador');
afirmar('aceite: documento, versão atual e hash do texto (guardado em minúsculas)', $aceiteOk === ['documento' => 'termos-de-uso', 'versao' => $versaoTermos, 'hash_sha256' => $hashTexto]);
afirmar('aceite: versão antiga pede para recarregar (409)', lerAceite(['documento' => 'termos-de-uso', 'versao' => '2020-01', 'hash_sha256' => $hashTexto], 'gestor')[2] === 409);
afirmar('aceite: hash inválido e documento desconhecido (422)', lerAceite(['documento' => 'termos-de-uso', 'versao' => $versaoTermos, 'hash_sha256' => 'abc'], 'gestor')[2] === 422
    && lerAceite(['documento' => 'contrato', 'versao' => 'x', 'hash_sha256' => $hashTexto], 'gestor')[2] === 422 && lerAceite('x', 'gestor')[0] === null);
afirmar('aceite: o acordo de tratamento de dados é só da gestão',
    lerAceite(['documento' => 'acordo-tratamento-dados', 'versao' => DOCUMENTOS_LEGAIS['acordo-tratamento-dados']['versao'], 'hash_sha256' => $hashTexto], 'coordenador')[2] === 422
    && lerAceite(['documento' => 'acordo-tratamento-dados', 'versao' => DOCUMENTOS_LEGAIS['acordo-tratamento-dados']['versao'], 'hash_sha256' => $hashTexto], 'gestor')[0] !== null);
afirmar('aceites pendentes: coordenação tem 2 documentos, gestão 3', count(aceitesPendentes('coordenador', [])) === 2 && count(aceitesPendentes('gestor', [])) === 3);
$pendentesVersaoNova = aceitesPendentes('coordenador', ['termos-de-uso' => ['2020-01' => true], 'politica-de-privacidade' => [DOCUMENTOS_LEGAIS['politica-de-privacidade']['versao'] => true]]);
afirmar('aceites pendentes: versão nova pede novo aceite com o resumo; a atual já aceita sai da lista',
    count($pendentesVersaoNova) === 1 && $pendentesVersaoNova[0]['documento'] === 'termos-de-uso' && $pendentesVersaoNova[0]['novo_aceite'] === true
    && $pendentesVersaoNova[0]['resumo'] !== '');
putenv('TERMOS_ATIVOS');
$desligado = !termosAtivos();
putenv('TERMOS_ATIVOS=1');
afirmar('TERMOS_ATIVOS: desligado por padrão, "1" liga', $desligado && termosAtivos());
putenv('TERMOS_ATIVOS');
afirmar('aceitar e ver os aceites e os direitos dos titulares valem com a escola bloqueada',
    endpointLiberadoSemAssinatura('conta/aceitar.php') && endpointLiberadoSemAssinatura('conta/aceites.php')
    && endpointLiberadoSemAssinatura('lgpd/exportarAluno.php') && !endpointLiberadoSemAssinatura('lgpdx/a.php'));

// ---------- LGPD: descadastro do e-mail ----------
$tokenD = tokenDeDescadastro(7, ' Mae@Exemplo.test ', 'segredo-teste');
afirmar('descadastro: o token traz a escola e só o hash do e-mail (minúsculo, sem espaços)',
    lerTokenDeDescadastro($tokenD, 'segredo-teste') === ['id_escola' => 7, 'email_hash' => hash('sha256', 'mae@exemplo.test')]
    && !str_contains($tokenD, 'exemplo'));
$alterado = '8' . substr($tokenD, 1);
afirmar('descadastro: token alterado, de outro segredo, truncado ou vazio não vale',
    lerTokenDeDescadastro($alterado, 'segredo-teste') === null && lerTokenDeDescadastro($tokenD, 'outro') === null
    && lerTokenDeDescadastro(substr($tokenD, 0, -1), 'segredo-teste') === null && lerTokenDeDescadastro(null, 'segredo-teste') === null
    && lerTokenDeDescadastro($tokenD, '') === null);
afirmar('descadastro: List-Unsubscribe de um clique (RFC 8058)',
    cabecalhosDeDescadastro('https://api.x/publico/descadastrar.php?t=a') === ['List-Unsubscribe' => '<https://api.x/publico/descadastrar.php?t=a>', 'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click']);
putenv('API_URL_PUBLICA');
putenv('RENDER_EXTERNAL_URL');
$semEndereco = urlPublicaDaApi() === null && linkDeDescadastro(1, 'a@b.test') === null;
putenv('RENDER_EXTERNAL_URL=https://bio-api.onrender.com/');
$doRender = urlPublicaDaApi() === 'https://bio-api.onrender.com';
putenv('API_URL_PUBLICA=https://api.bio.example');
putenv('JWT_SECRET_KEY=chave-dos-testes-unitarios-com-32-chars');
$linkD = (string) linkDeDescadastro(3, 'a@b.test');
afirmar('descadastro: link na API_URL_PUBLICA (ou no RENDER_EXTERNAL_URL); sem endereço, sem link', $semEndereco && $doRender
    && str_starts_with($linkD, 'https://api.bio.example/publico/descadastrar.php?t=3.')
    && lerTokenDeDescadastro(substr($linkD, strpos($linkD, 't=') + 2), (string) segredoDoDescadastro())['id_escola'] === 3);
putenv('API_URL_PUBLICA');
putenv('RENDER_EXTERNAL_URL');
putenv('JWT_SECRET_KEY');
$emailComLink = emailDoAviso('E.E. Teste', 'Oi', false, null, 'https://api.bio.example/publico/descadastrar.php?t=1.a.b');
afirmar('descadastro: o rodapé traz o link (clicável no HTML)',
    str_ends_with($emailComLink['texto'], 'Para não receber mais e-mails da escola por aqui: https://api.bio.example/publico/descadastrar.php?t=1.a.b')
    && str_contains($emailComLink['html'], '<a href="https://api.bio.example/publico/descadastrar.php?t=1.a.b"'));
$pedidoResend = pedidoDeEmail('resend', 't', 'A <a@b.test>', 'c@d.test', 'Assunto', 'Texto', null, null, null, ['List-Unsubscribe' => '<https://x>']);
$pedidoBrevo = pedidoDeEmail('brevo', 't', 'A <a@b.test>', 'c@d.test', 'Assunto', 'Texto', null, null, null, ['List-Unsubscribe' => '<https://x>']);
afirmar('e-mail: cabeçalhos da mensagem vão em "headers" no Resend e no Brevo (e não vão quando não há)',
    ($pedidoResend['corpo']['headers'] ?? null) === ['List-Unsubscribe' => '<https://x>'] && ($pedidoBrevo['corpo']['headers'] ?? null) === ['List-Unsubscribe' => '<https://x>']
    && !isset(pedidoDeEmail('resend', 't', 'a@b.test', 'c@d.test', 'A', 'T')['corpo']['headers']));
$pagina = paginaDoDescadastro('Título <x>', "Linha 1\nLinha 2", 'Não receber mais', 'https://site.x/politica-de-privacidade');
afirmar('descadastro: página em pt-BR, escapada, com o botão que confirma (POST) e a política',
    str_contains($pagina, 'lang="pt-BR"') && str_contains($pagina, 'Título &lt;x&gt;') && str_contains($pagina, '<form method="post"><button type="submit">Não receber mais</button>')
    && str_contains($pagina, 'Linha 1<br>') && str_contains($pagina, 'href="https://site.x/politica-de-privacidade"')
    && !str_contains(paginaDoDescadastro('T', 'x'), '<form'));

// ---------- LGPD: consentimento da biometria ----------
afirmar('consentimento: detalhes opcionais (método, versão do termo, evidência)',
    lerDetalhesDoConsentimento([])[0] === ['metodo' => null, 'versao_termo' => null, 'evidencia' => null]
    && lerDetalhesDoConsentimento(['metodo' => 'termo_assinado', 'versao_termo' => ' v1 ', 'evidencia' => 'Pasta 3'])[0]
        === ['metodo' => 'termo_assinado', 'versao_termo' => 'v1', 'evidencia' => 'Pasta 3']
    && lerDetalhesDoConsentimento(['metodo' => 'whatsapp'])[0] === null
    && lerDetalhesDoConsentimento(['evidencia' => str_repeat('a', 301)])[0] === null);

// ---------- LGPD: pedidos dos titulares, exportação e retenção ----------
afirmar('pedido: prazo de 15 dias (vira o ano)', prazoDoPedido('2026-12-20') === '2027-01-04');
afirmar('pedido: no prazo, vence hoje, atrasado, encerrado', situacaoDoPrazo('2026-12-10', 'aberto', '2026-12-09') === 'no_prazo'
    && situacaoDoPrazo('2026-12-10', 'aberto', '2026-12-10') === 'vence_hoje' && situacaoDoPrazo('2026-12-10', 'aberto', '2026-12-11') === 'atrasado'
    && situacaoDoPrazo('2026-12-10', 'concluido', '2026-12-30') === 'encerrado');
[$pedidoOk] = lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => 5, 'solicitante' => ' Mãe ', 'recebido_em' => '2026-12-01'], '2026-12-14');
afirmar('pedido: lido com o prazo', $pedidoOk === ['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => 5, 'id_responsavel' => null,
    'solicitante' => 'Mãe', 'descricao' => null, 'recebido_em' => '2026-12-01', 'prazo_em' => '2026-12-16']);
afirmar('pedido: tipo, titular, cadastro, solicitante e data (não futura) são conferidos',
    lerPedidoDoTitular(['tipo' => 'x', 'titular' => 'aluno', 'id_aluno' => 5, 'solicitante' => 'M'], '2026-12-14')[0] === null
    && lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'professor', 'id_aluno' => 5, 'solicitante' => 'M'], '2026-12-14')[0] === null
    && lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'responsavel', 'id_aluno' => 5, 'solicitante' => 'M'], '2026-12-14')[0] === null
    && lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => 5, 'solicitante' => ' '], '2026-12-14')[0] === null
    && lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => 5, 'solicitante' => 'M', 'recebido_em' => '2026-12-15'], '2026-12-14')[0] === null
    && lerPedidoDoTitular(['tipo' => 'acesso', 'titular' => 'aluno', 'id_aluno' => 5, 'solicitante' => 'M'], '2026-12-14')[0]['prazo_em'] === '2026-12-29');
$csv = csvDaExportacao(['aluno' => ['nome_aluno' => 'ANA', 'genero_aluno' => null], 'atrasos' => [['motivo' => '=HYPERLINK("x")', 'justificado' => true], ['motivo' => '-5', 'justificado' => false]], 'vazio' => []]);
afirmar('exportação CSV: BOM, uma linha por campo, fórmulas neutralizadas, sim/não',
    str_starts_with($csv, "\xEF\xBB\xBFsecao,item,campo,valor\n") && str_contains($csv, "aluno,1,nome_aluno,ANA\n") && str_contains($csv, "aluno,1,genero_aluno,\n")
    && str_contains($csv, "atrasos,1,motivo,\"'=HYPERLINK(\"\"x\"\")\"\n") && str_contains($csv, "atrasos,1,justificado,sim\n")
    && str_contains($csv, "atrasos,2,motivo,-5\n") && str_contains($csv, "atrasos,2,justificado,não\n") && !str_contains($csv, 'vazio'));
afirmar('exportação: formato json (padrão) ou csv; pedido opcional', lerOpcoesDaExportacao([])[0] === ['formato' => 'json', 'id_pedido' => null]
    && lerOpcoesDaExportacao(['formato' => 'csv', 'id_pedido' => 4])[0] === ['formato' => 'csv', 'id_pedido' => 4]
    && lerOpcoesDaExportacao(['formato' => 'xml'])[0] === null && lerOpcoesDaExportacao(['id_pedido' => '4'])[0] === null);
afirmar('retenção: o texto diz o prazo e que nada é apagado automaticamente', str_contains(textoDaRetencao(1), 'por 1 mês')
    && str_contains(textoDaRetencao(12), 'por 12 meses') && str_contains(textoDaRetencao(12), 'não apaga nada automaticamente'));
afirmar('migração 028 registrada no que o código espera do banco', in_array('tb_aceite_documento', OBJETOS_POR_MIGRACAO['028'], true)
    && in_array('tb_aluno.genero_aluno:nulo', OBJETOS_POR_MIGRACAO['028'], true));

// ---------- resultado ----------
$passou = $totalTestes - count($falhas);
echo "Resultado: $passou/$totalTestes testes passaram.\n";
if (!empty($falhas)) {
    echo "\nFALHARAM:\n";
    foreach ($falhas as $f) {
        echo "  - $f\n";
    }
    exit(1);
}
exit(0);
