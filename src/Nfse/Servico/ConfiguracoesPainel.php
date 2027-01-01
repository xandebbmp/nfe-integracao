<?php
declare(strict_types=1);

namespace Xande\NfeIntegracao\Nfse\Servico;

use PDO;
use Xande\NfeIntegracao\Nfse\Nacional\DpsXmlBuilder;
use Throwable;
use Xande\NfeIntegracao\Nfse\Dominio\AjustesPainel;
use Xande\NfeIntegracao\Nfse\Infra\CofreCertificado;
use Xande\NfeIntegracao\Nfse\Repositorio\ClienteRepositorio;
use Xande\NfeIntegracao\Nfse\Repositorio\SistemaRepositorio;

/**
 * Secao "Configuracoes" da tela Sistema do painel admin.
 *
 *   listar()  cada configuracao liberada (Dominio/AjustesPainel.php) com o
 *             valor em uso, o valor do arquivo e se foi mudada no painel
 *   salvar()  confere e grava. Valor igual ao do arquivo apaga o ajuste
 *             (volta a valer o arquivo).
 *
 *   ambiente() / trocarAmbiente()  homologacao ou PRODUCAO, para o sistema
 *             todo (NF-e e NFS-e; API, portal e worker). So o painel admin
 *             troca (Api::exigirAdmin); producao exige digitar PRODUCAO.
 *   salvarSenhaEmail()  senha do SMTP digitada no painel: vai CRIPTOGRAFADA
 *             para sistema_ajustes ('email.senha_cifrada'), com a mesma chave
 *             dos certificados. Nunca volta para a tela.
 *   gerarSenhaMonitor()  senha do Monitor (/monitor/), gerada pelo painel
 *             como o token das empresas: aparece UMA vez e o banco guarda so
 *             o sha256 ('monitor.senha'). Substitui o monitor_token do arquivo.
 *
 * Os valores passam a valer na proxima requisicao da API/portal. O worker
 * rele a cada minuto.
 */
final class ConfiguracoesPainel
{
    public const CHAVE_SENHA_EMAIL = 'email.senha_cifrada';
    /** Senha do Monitor gerada no painel: ['hash' => sha256, 'gerada_em' => data]. */
    public const CHAVE_SENHA_MONITOR = 'monitor.senha';
    /** Ambiente de emissao escolhido no painel (1 = producao, 2 = homologacao). */
    public const CHAVE_AMBIENTE = 'sistema.tpAmb';

    /**
     * Versao do leiaute da NFS-e Nacional na PRODUCAO: '1.01' ou '1.02'
     * (NT 009, endereco /v2). Sem ajuste vale o arquivo
     * (nacional.leiaute_por_ambiente). A homologacao ja usa a 1.02.
     */
    public const CHAVE_VERSAO_PRODUCAO = 'nacional.producao_versao_leiaute';
    /**
     * Ajuste anterior a 1.02 (true = 1.01 com finNFSe). So e lido, para quem
     * ja tinha trocado: ligar a 1.02 tem de ser uma escolha nova.
     */
    public const CHAVE_MODELO_PRODUCAO = 'nacional.producao_modelo_novo';
    private const LEIAUTE_101_FINNFSE = ['versao' => '1.01', 'xsd' => '1.01', 'finNFSe' => true];

    private SistemaRepositorio $sistema;

    /** @param array $cfgArquivo config SO dos arquivos (NfseConfig::carregar()), sem os ajustes */
    public function __construct(private PDO $pdo, private array $cfgArquivo)
    {
        $this->sistema = new SistemaRepositorio($pdo);
    }

    public function instalado(): bool
    {
        return $this->sistema->tabelaExiste('sistema_ajustes');
    }

    public function listar(): array
    {
        $ajustes = $this->sistema->ajustes();
        $campos = [];
        foreach (AjustesPainel::CAMPOS as $chave => $campo) {
            $doArquivo = AjustesPainel::ler($this->cfgArquivo, $chave);
            $alterado = array_key_exists($chave, $ajustes) && AjustesPainel::validar($chave, $ajustes[$chave])[1] === null;
            $campos[] = $campo + [
                'chave' => $chave,
                'valor' => $alterado ? $ajustes[$chave] : $doArquivo,
                'padrao' => $doArquivo,
                'alterado' => $alterado,
            ];
        }
        return [
            'campos' => $campos,
            'ambiente' => $this->ambiente()['atual'] === 1 ? 'PRODUCAO' : 'HOMOLOGACAO',
        ];
    }

    /** @param array<string, mixed> $valores chave => valor (so as que a tela mandou) */
    public function salvar(array $valores, ?string $ip): array
    {
        $erros = [];
        $convertidos = [];
        foreach ($valores as $chave => $valor) {
            [$convertido, $erro] = AjustesPainel::validar((string)$chave, $valor);
            if ($erro !== null) {
                $erros[] = ['campo' => (string)$chave, 'mensagem' => $erro];
            } else {
                $convertidos[(string)$chave] = $convertido;
            }
        }
        if ($erros !== []) {
            return ['ok' => false, 'http' => 422, 'codigo' => 'DADOS_INVALIDOS', 'mensagem' => 'Confira os campos marcados.', 'erros' => $erros];
        }

        $atual = [];
        foreach ($this->listar()['campos'] as $c) {
            $atual[$c['chave']] = $c;
        }
        $mudancas = [];
        foreach ($convertidos as $chave => $valor) {
            if ($valor === $atual[$chave]['valor']) {
                continue;
            }
            if ($valor === $atual[$chave]['padrao']) {
                $this->sistema->removerAjuste($chave);
            } else {
                $this->sistema->salvarAjuste($chave, $valor);
            }
            $mudancas[$chave] = ['de' => $atual[$chave]['valor'], 'para' => $valor];
        }
        if ($mudancas !== []) {
            (new ClienteRepositorio($this->pdo))->registrarLog(null, 'CONFIG_ALTERADA', $mudancas, $ip);
        }
        return [
            'ok' => true,
            'mensagem' => $mudancas === [] ? 'Nada mudou.' : count($mudancas) . ' configuração(ões) salva(s). Já valem para o portal e a API; o worker passa a usar em até 1 minuto.',
            'alteradas' => array_keys($mudancas),
            'configuracoes' => $this->listar(),
        ];
    }

    /** Senha do e-mail salva pelo painel? */
    public function senhaEmailNoPainel(): bool
    {
        return array_key_exists(self::CHAVE_SENHA_EMAIL, $this->sistema->ajustes());
    }

    /** Grava (criptografada) ou apaga (texto vazio) a senha do e-mail. */
    public function salvarSenhaEmail(string $senha, ?string $ip): array
    {
        if (strlen($senha) > 200 || preg_match('/[\x00-\x1F]/', $senha)) {
            return ['ok' => false, 'http' => 422, 'codigo' => 'SENHA_INVALIDA', 'mensagem' => 'Senha com mais de 200 letras ou com quebra de linha.'];
        }
        $log = new ClienteRepositorio($this->pdo);
        if ($senha === '') {
            $this->sistema->removerAjuste(self::CHAVE_SENHA_EMAIL);
            $log->registrarLog(null, 'CONFIG_ALTERADA', ['email.senha' => 'apagada no painel'], $ip);
            return ['ok' => true, 'mensagem' => 'Senha do e-mail apagada do painel.'];
        }
        try {
            $cofre = new CofreCertificado((string)($this->cfgArquivo['chave_certificados'] ?? ''));
        } catch (Throwable) {
            return ['ok' => false, 'http' => 503, 'codigo' => 'CHAVE_AUSENTE',
                'mensagem' => 'Falta a chave de segurança do servidor (a mesma dos certificados). Rode o Diagnóstico para ver como resolver.'];
        }
        $this->sistema->salvarAjuste(self::CHAVE_SENHA_EMAIL, $cofre->cifrarTexto($senha));
        // Nunca grava a senha no historico, so que mudou.
        $log->registrarLog(null, 'CONFIG_ALTERADA', ['email.senha' => 'alterada no painel'], $ip);
        return ['ok' => true, 'mensagem' => 'Senha do e-mail salva (guardada criptografada).'];
    }

    /** Usa na config a senha do e-mail salva pelo painel (se abrir com a chave). */
    public static function aplicarSenhaEmail(array $cfg, array $ajustes): array
    {
        $cifrada = $ajustes[self::CHAVE_SENHA_EMAIL] ?? null;
        if (!is_string($cifrada) || $cifrada === '') {
            return $cfg;
        }
        try {
            $cfg['email']['senha'] = (new CofreCertificado((string)($cfg['chave_certificados'] ?? '')))->decifrarTexto($cifrada);
        } catch (Throwable) {
            // Chave mudou ou sumiu: vale a senha do arquivo (se houver).
        }
        return $cfg;
    }

    // =====================================================================
    // Senha do Monitor
    // =====================================================================

    /** @return array{definida: bool, no_painel: bool, gerada_em: ?string} */
    public function senhaMonitor(): array
    {
        $salva = $this->sistema->ajustes()[self::CHAVE_SENHA_MONITOR] ?? null;
        $noPainel = is_array($salva) && !empty($salva['hash']);
        return [
            'definida' => $noPainel || self::monitorTokenForte((string)($this->cfgArquivo['monitor_token'] ?? '')),
            'no_painel' => $noPainel,
            'gerada_em' => $noPainel ? (string)($salva['gerada_em'] ?? '') : null,
        ];
    }

    /** Gera uma senha nova para o Monitor. A anterior para de funcionar na hora. */
    public function gerarSenhaMonitor(?string $ip): array
    {
        $senha = bin2hex(random_bytes(24));
        $this->sistema->salvarAjuste(self::CHAVE_SENHA_MONITOR, ['hash' => hash('sha256', $senha), 'gerada_em' => date('c')]);
        (new ClienteRepositorio($this->pdo))->registrarLog(null, 'CONFIG_ALTERADA', ['monitor.senha' => 'gerada no painel'], $ip);
        return [
            'ok' => true,
            'senha' => $senha,
            'mensagem' => 'Senha do Monitor gerada. Copie agora: ela não será mostrada de novo. A senha anterior parou de funcionar.',
            'situacao' => $this->senhaMonitor(),
        ];
    }

    /** Usa na config a senha do Monitor gerada no painel (so o hash). */
    public static function aplicarSenhaMonitor(array $cfg, array $ajustes): array
    {
        $salva = $ajustes[self::CHAVE_SENHA_MONITOR] ?? null;
        if (is_array($salva) && is_string($salva['hash'] ?? null) && strlen($salva['hash']) === 64) {
            $cfg['monitor_token_hash'] = $salva['hash'];
        }
        return $cfg;
    }

    /** Senha do monitor do arquivo serve? (vazia, curta ou de exemplo nao) */
    public static function monitorTokenForte(string $token): bool
    {
        return strlen($token) >= 24 && !str_contains(strtoupper($token), 'TOKEN');
    }

    // =====================================================================
    // Ambiente de emissao (homologacao / producao)
    // =====================================================================

    /** @return array{atual: int, arquivo: int, no_painel: bool} */
    public function ambiente(): array
    {
        $arquivo = (int)$this->cfgArquivo['tpAmb'];
        $ajustes = $this->sistema->ajustes();
        $painel = self::aplicarAmbiente(['tpAmb' => $arquivo] + $this->cfgArquivo, $ajustes);
        $producao = DpsXmlBuilder::leiaute(['tpAmb' => 1] + $painel);
        return [
            'atual' => (int)$painel['tpAmb'], 'arquivo' => $arquivo, 'no_painel' => $painel['tpAmb'] !== $arquivo,
            // A producao da NFS-e Nacional usa o modelo novo (1.02)?
            'producao_modelo_novo' => $producao['versao'] === '1.02',
        ];
    }

    /** Passa a producao da NFS-e Nacional para o leiaute 1.02 (true) ou volta para o 1.01. */
    public function trocarModeloProducao(bool $novo, ?string $ip): array
    {
        $antes = $this->ambiente();
        if ($antes['producao_modelo_novo'] === $novo) {
            return ['ok' => true, 'mensagem' => 'Nada mudou.', 'ambiente' => $antes];
        }
        $this->sistema->salvarAjuste(self::CHAVE_VERSAO_PRODUCAO, $novo ? '1.02' : '1.01');
        (new ClienteRepositorio($this->pdo))->registrarLog(null, 'AMBIENTE_MODELO_ALTERADO', ['producao' => $novo ? 'NOVO' : 'ANTIGO'], $ip);
        return [
            'ok' => true,
            'mensagem' => ($novo ? 'Produção agora usa o modelo NOVO da Receita (versão 1.02).' : 'Produção voltou para o modelo ANTERIOR da Receita (versão 1.01).')
                . ' O worker passa a usar em até 1 minuto.',
            'ambiente' => $this->ambiente(),
        ];
    }

    /**
     * Troca o ambiente do sistema todo. Producao ($tpAmb = 1) so com a
     * palavra PRODUCAO digitada em $confirmacao (com ou sem acento).
     */
    public function trocarAmbiente(int $tpAmb, string $confirmacao, ?string $ip): array
    {
        if (!in_array($tpAmb, [1, 2], true)) {
            return ['ok' => false, 'http' => 422, 'codigo' => 'AMBIENTE_INVALIDO', 'mensagem' => 'Use 1 (produção) ou 2 (homologação).'];
        }
        $palavra = strtr(mb_strtoupper(trim($confirmacao)), ['Ç' => 'C', 'Ã' => 'A']);
        if ($tpAmb === 1 && $palavra !== 'PRODUCAO') {
            return ['ok' => false, 'http' => 422, 'codigo' => 'CONFIRMACAO_FALTANDO', 'mensagem' => 'Para ligar a produção, digite a palavra PRODUÇÃO no campo de confirmação.'];
        }
        $antes = $this->ambiente();
        if ($antes['atual'] === $tpAmb) {
            return ['ok' => true, 'mensagem' => 'Nada mudou.', 'ambiente' => $antes];
        }
        if ($tpAmb === $antes['arquivo']) {
            $this->sistema->removerAjuste(self::CHAVE_AMBIENTE);
        } else {
            $this->sistema->salvarAjuste(self::CHAVE_AMBIENTE, $tpAmb);
        }
        $nome = static fn(int $t): string => $t === 1 ? 'PRODUCAO' : 'HOMOLOGACAO';
        (new ClienteRepositorio($this->pdo))->registrarLog(null, 'AMBIENTE_ALTERADO', ['de' => $nome($antes['atual']), 'para' => $nome($tpAmb)], $ip);
        return [
            'ok' => true,
            'mensagem' => $tpAmb === 1
                ? 'PRODUÇÃO ligada: as próximas notas têm valor fiscal. O worker passa a usar em até 1 minuto.'
                : 'Voltou para homologação (testes, sem valor fiscal). O worker passa a usar em até 1 minuto.',
            'ambiente' => $this->ambiente(),
        ];
    }

    /** Usa na config o ambiente escolhido no painel (vale mais que o arquivo). */
    public static function aplicarAmbiente(array $cfg, array $ajustes): array
    {
        $tpAmb = $ajustes[self::CHAVE_AMBIENTE] ?? null;
        if ($tpAmb === 1 || $tpAmb === 2) {
            $cfg['tpAmb'] = $tpAmb;
        }
        $versao = $ajustes[self::CHAVE_VERSAO_PRODUCAO] ?? null;
        $modeloNovo = $ajustes[self::CHAVE_MODELO_PRODUCAO] ?? null;
        if (is_string($versao) && isset(DpsXmlBuilder::LEIAUTES_PRODUCAO[$versao])) {
            $cfg['nacional']['leiaute_por_ambiente'][1] = DpsXmlBuilder::LEIAUTES_PRODUCAO[$versao];
        } elseif (is_bool($modeloNovo)) {
            $cfg['nacional']['leiaute_por_ambiente'][1] = $modeloNovo ? self::LEIAUTE_101_FINNFSE : DpsXmlBuilder::LEIAUTES_PRODUCAO['1.01'];
        }
        return $cfg;
    }
}
