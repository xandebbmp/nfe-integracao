#!/usr/bin/env bash
# ==========================================================================
# Carimbo em Docker - HOMOLOGACAO, num servidor que ja tem Docker, nginx e
# outros sistemas. Nao mexe nos outros sites nem nas portas 80/443.
#
#   sudo bash deploy/docker/carimbo.sh instalar ENDERECO [PORTA]
#   sudo bash deploy/docker/carimbo.sh atualizar    baixa a main e atualiza
#   sudo bash deploy/docker/carimbo.sh backup       banco + senhas
#   sudo bash deploy/docker/carimbo.sh verificar    confere a instalacao
#
# ENDERECO = IP ou dominio que ja tem certificado HTTPS no servidor.
# PORTA    = porta do Carimbo (padrao 8443).
# Certificado em outro lugar: CERTIFICADO=/x/fullchain.pem CHAVE=/x/privkey.pem
#
# "instalar" pode rodar de novo: mantem as senhas e os dados que ja existem.
# Manual: docs/manual-docker-homologacao.md
# ==========================================================================
set -euo pipefail

parar() { echo "ERRO: $*" >&2; exit 1; }

compose() { docker compose -f "$PASTA/deploy/docker/docker-compose.yml" "$@"; }

porta_ocupada() { ss -Hltn "sport = :$1" | grep -q .; }

# Gera config/*.local.php e a senha do banco. O que ja existe e mantido.
# As senhas nunca aparecem na tela.
criar_configuracao() {
  umask 077
  mkdir -p deploy/docker/segredos
  if [ ! -s deploy/docker/segredos/banco_senha.txt ]; then
    # Senha nova com banco antigo nao abre: melhor parar do que confundir.
    if docker volume inspect carimbo-hml_dados-banco >/dev/null 2>&1; then
      parar "o banco ja existe, mas deploy/docker/segredos/banco_senha.txt sumiu. Recupere do backup (/var/backups/carimbo-hml)."
    fi
    openssl rand -hex 24 | tr -d '\n' > deploy/docker/segredos/banco_senha.txt
  fi
  if [ ! -f config/database.local.php ]; then
    cat > config/database.local.php <<PHP
<?php
// Gerado por deploy/docker/carimbo.sh.
return [
    'driver' => 'pgsql',
    'host' => 'banco',
    'port' => 5432,
    'database' => 'carimbo',
    'username' => 'carimbo',
    'password' => '$(cat deploy/docker/segredos/banco_senha.txt)',
    'charset' => 'utf8',
];
PHP
  fi
  if [ ! -f config/nfe.local.php ]; then
    cat > config/nfe.local.php <<PHP
<?php
// Gerado por deploy/docker/carimbo.sh.
return [
    'tpAmb' => 2, // homologacao
    // Sem este token, as rotas antigas da NF-e ficariam abertas na internet.
    'apiToken' => '$(openssl rand -hex 32)',
];
PHP
  fi
  if [ ! -f config/nfse.local.php ]; then
    cat > config/nfse.local.php <<PHP
<?php
declare(strict_types=1);

// Gerado por deploy/docker/carimbo.sh.
return [
    'tpAmb' => 2, // homologacao
    'monitor_token' => '$(openssl rand -hex 32)',
    // Chave de emergencia do painel: cadastra a primeira pessoa.
    'admin_token' => '$(openssl rand -hex 32)',
    // Protege os certificados enviados pelo painel. Sem ela, reenviar todos.
    'chave_certificados' => '$(openssl rand -base64 32)',
    'armazenamento' => ['tipo' => 'local'],
    'email' => ['url_portal' => 'https://${ENDERECO}:${PORTA}/portal/'],
];
PHP
  fi
  umask 022
  # 33 = www-data dentro da imagem.
  chown root:33 config/database.local.php config/nfe.local.php config/nfse.local.php
  chmod 640 config/database.local.php config/nfe.local.php config/nfse.local.php
}

# Refaz as imagens, atualiza o banco e so entao troca o que esta no ar.
subir() {
  local antigas
  antigas="$(docker image ls -q carimbo-hml-app; docker image ls -q carimbo-hml-web)"
  echo ">> Montando as imagens (a primeira vez demora alguns minutos)..."
  compose build --pull
  compose up -d --wait banco
  echo ">> Banco de dados..."
  compose run --rm -T app bash deploy/aplicar_banco.sh --sim
  echo ">> Ligando..."
  compose up -d --remove-orphans
  # Apaga so as versoes antigas do proprio Carimbo (o -f nao e usado: imagem
  # em uso fica).
  local id
  for id in $antigas; do
    case "$(docker image ls -q carimbo-hml-app; docker image ls -q carimbo-hml-web)" in
      *"$id"*) ;;
      *) docker image rm "$id" >/dev/null 2>&1 || true ;;
    esac
  done
}

ligar_nginx() {
  local site=/etc/nginx/sites-available/carimbo-hml ativo=/etc/nginx/sites-enabled/carimbo-hml anterior=""
  if [ -f "$site" ]; then
    anterior="$(mktemp)"
    cp "$site" "$anterior"
  fi
  sed -e "s#@PORTA@#${PORTA}#g" -e "s#@ENDERECO@#${ENDERECO}#g" \
      -e "s#@PORTA_INTERNA@#${CARIMBO_PORTA_INTERNA}#g" \
      -e "s#@CERTIFICADO@#${CERTIFICADO}#g" -e "s#@CHAVE@#${CHAVE}#g" \
      deploy/docker/nginx/servidor.conf.modelo > "$site"
  ln -sfn "$site" "$ativo"
  if ! nginx -t 2>/tmp/carimbo-nginx.$$; then
    cat /tmp/carimbo-nginx.$$ >&2
    # Volta como estava: os outros sites do servidor nao podem ser afetados.
    if [ -n "$anterior" ]; then cp "$anterior" "$site"; else rm -f "$ativo" "$site"; fi
    rm -f /tmp/carimbo-nginx.$$ ${anterior:+"$anterior"}
    parar "o nginx recusou a configuracao. Desfiz a mudanca; os outros sites continuam como estavam."
  fi
  rm -f /tmp/carimbo-nginx.$$ ${anterior:+"$anterior"}
  systemctl reload nginx
}

backup() {
  local destino=/var/backups/carimbo-hml quando arquivo
  quando="$(date +%Y%m%d-%H%M%S)"
  arquivo="$destino/banco-$quando.dump"
  mkdir -p "$destino"
  chmod 700 "$destino"
  # Grava com outro nome e renomeia no fim: backup pela metade nao fica com
  # cara de backup bom.
  ( umask 077
    compose exec -T banco pg_dump -Fc -U carimbo carimbo > "$arquivo.parcial"
    tar -czf "$destino/senhas-$quando.tgz" config/*.local.php deploy/docker/.env deploy/docker/segredos )
  mv "$arquivo.parcial" "$arquivo"
  find "$destino" -maxdepth 1 \( -name 'banco-*.dump' -o -name 'senhas-*.tgz' \) -mtime +30 -delete
  echo "Backup criado: $arquivo ($(du -h "$arquivo" | cut -f1)) e senhas-$quando.tgz"
}

verificar() {
  echo ">> Verificacao..."
  compose ps --format 'table {{.Service}}\t{{.Status}}'
  # "systemctl indisponivel" e esperado: no Docker quem liga tudo e o compose.
  compose exec -T app php bin/nfse_verificar.php --rede || true
  local codigo tentativa
  for tentativa in 1 2 3 4 5 6 7 8 9 10; do
    codigo="$(curl -ks -o /dev/null -m 10 -w '%{http_code}' --connect-to "::127.0.0.1:" \
      "https://${ENDERECO}:${PORTA}/v1/admin/entrar.php?situacao=1" || true)"
    [ "$codigo" = 200 ] && break
    sleep 1
  done
  [ "$codigo" = 200 ] || parar "o site nao respondeu em https://${ENDERECO}:${PORTA}/ (codigo ${codigo}). Veja: sudo docker compose -f $PASTA/deploy/docker/docker-compose.yml logs --tail 50"
  echo "Site respondendo em https://${ENDERECO}:${PORTA}/"
}

instalar() {
  ENDERECO="${1:-${ENDERECO:-}}"
  PORTA="${2:-${PORTA:-8443}}"
  [[ "$ENDERECO" =~ ^[A-Za-z0-9.-]+$ ]] || parar "diga o endereco: sudo bash deploy/docker/carimbo.sh instalar 203.0.113.10"
  [[ "$PORTA" =~ ^[0-9]+$ ]] || parar "porta invalida: $PORTA"
  CERTIFICADO="${CERTIFICADO:-/etc/letsencrypt/live/$ENDERECO/fullchain.pem}"
  CHAVE="${CHAVE:-/etc/letsencrypt/live/$ENDERECO/privkey.pem}"
  CARIMBO_PORTA_INTERNA="${CARIMBO_PORTA_INTERNA:-8091}"
  command -v nginx >/dev/null || parar "nginx nao encontrado no servidor."
  [ -f "$CERTIFICADO" ] && [ -f "$CHAVE" ] || parar "nao achei o certificado HTTPS em $CERTIFICADO"
  if [ ! -f deploy/docker/.env ]; then
    local p
    for p in "$PORTA" "$CARIMBO_PORTA_INTERNA"; do
      porta_ocupada "$p" && parar "a porta $p ja esta em uso por outro programa."
    done
  fi
  nginx -t 2>/dev/null || parar "o nginx do servidor ja esta com erro antes da instalacao (veja: sudo nginx -t). Nada foi mudado."

  criar_configuracao
  cat > deploy/docker/.env <<ENV
ENDERECO=$ENDERECO
PORTA=$PORTA
CARIMBO_PORTA_INTERNA=$CARIMBO_PORTA_INTERNA
CERTIFICADO=$CERTIFICADO
CHAVE=$CHAVE
ENV
  subir
  ligar_nginx
  verificar

  echo
  echo "Pronto (HOMOLOGACAO)."
  echo "  Painel: https://${ENDERECO}:${PORTA}/admin/"
  echo "  Portal: https://${ENDERECO}:${PORTA}/portal/"
  echo "  Chave para o primeiro acesso ao painel (nao mande para ninguem):"
  echo "    sudo grep admin_token $PASTA/config/nfse.local.php"
  if command -v ufw >/dev/null && ufw status | grep -q 'Status: active' && ! ufw status | grep -q "^${PORTA}[/ ]"; then
    echo "  O firewall esta ligado e a porta ${PORTA} nao esta liberada. Para liberar:"
    echo "    sudo ufw allow ${PORTA}/tcp"
  fi
}

atualizar() {
  [ -d .git ] || parar "esta pasta nao veio do Git; nao da para baixar a versao nova."
  # O Git roda como o dono da pasta.
  local dono
  dono="$(stat -c %U .git)"
  git() { sudo -u "$dono" git -C "$PASTA" "$@"; }
  [ "$(git branch --show-current)" = main ] || parar "a pasta nao esta na branch main."
  [ -z "$(git status --porcelain --untracked-files=no)" ] || parar "ha arquivos do sistema alterados a mao: $(git status --short --untracked-files=no)"
  backup
  echo ">> Baixando a versao nova..."
  git pull --ff-only origin main
  # Continua com o script que acabou de chegar.
  exec bash "$PASTA/deploy/docker/carimbo.sh" instalar
}

# Tudo em main(): o bash le o arquivo inteiro antes de executar, porque o
# "git pull" troca este arquivo enquanto ele roda.
main() {
  [ "$(id -u)" -eq 0 ] || parar "rode com sudo: sudo bash deploy/docker/carimbo.sh $*"
  cd "$(dirname "$0")/../.."
  PASTA="$(pwd)"
  docker compose version >/dev/null 2>&1 || parar "'docker compose' nao encontrado no servidor."
  local acao="${1:-}"
  shift || true
  if [ -f deploy/docker/.env ]; then
    # shellcheck disable=SC1091
    . deploy/docker/.env
  elif [ "$acao" != instalar ]; then
    parar "o Carimbo ainda nao foi instalado aqui. Use: sudo bash deploy/docker/carimbo.sh instalar ENDERECO"
  fi
  case "$acao" in
    instalar) instalar "$@" ;;
    atualizar) atualizar ;;
    backup) backup ;;
    verificar) verificar ;;
    *) sed -n '2,18p' "$0"; exit 1 ;;
  esac
}

main "$@"
exit
