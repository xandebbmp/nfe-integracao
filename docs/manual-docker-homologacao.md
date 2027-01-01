# Carimbo em Docker (homologação)

Para instalar o Carimbo **em homologação** num servidor que já roda outros
sistemas. Ele fica com PHP 8.3 e banco próprios e não usa as portas 80 e 443.
Para um servidor só do Carimbo, siga o [manual de implantação](manual-implantacao.md).

## O que o servidor precisa ter

- Docker com `docker compose`, nginx e Git.
- Um certificado HTTPS para o endereço (IP ou domínio). O padrão é
  `/etc/letsencrypt/live/ENDERECO/`. Em outro lugar, informe `CERTIFICADO=` e
  `CHAVE=` antes do comando de instalar (depois do `sudo`).
- A porta 8443 livre e liberada no firewall. Pode ser outra.

## Instalar

Troque `ENDERECO` pelo IP ou domínio do servidor:

```bash
sudo git clone https://github.com/xandebbmp/nfe-integracao.git /opt/carimbo-hml
```

```bash
sudo bash /opt/carimbo-hml/deploy/docker/carimbo.sh instalar ENDERECO
```

O instalador gera as senhas, cria o banco, liga tudo e confere. No fim ele mostra
os endereços. Nesta hora é normal a verificação mostrar:

- **certificado não abriu:** falta enviar o certificado A1 da empresa pelo painel;
- **systemctl indisponível:** no Docker, quem liga os serviços é o compose;
- **SEFAZ BA (NF-e) não respondeu, "SSL peer certificate":** o diagnóstico não
  reconhece o certificado do site da SEFAZ. Não afeta a NFS-e.

## Primeiro acesso

1. Veja a chave de emergência (não mande para ninguém):

   ```bash
   sudo grep admin_token /opt/carimbo-hml/config/nfse.local.php
   ```

2. Abra `https://ENDERECO:8443/admin/`, entre com a chave e cadastre a primeira pessoa.
3. Cadastre a empresa e envie o certificado A1.

> O sistema nasce em homologação, mas o painel permite trocar para produção
> (**Sistema > Ambiente de emissão**). Neste servidor, não troque.

## Dia a dia

| O quê | Comando |
|---|---|
| Atualizar para a `main` (faz backup antes) | `sudo bash /opt/carimbo-hml/deploy/docker/carimbo.sh atualizar` |
| Backup do banco e das senhas | `sudo bash /opt/carimbo-hml/deploy/docker/carimbo.sh backup` |
| Conferir a instalação | `sudo bash /opt/carimbo-hml/deploy/docker/carimbo.sh verificar` |
| Ver o que os workers fizeram | `sudo docker compose -f /opt/carimbo-hml/deploy/docker/docker-compose.yml logs --tail 100 worker` |
| Desligar (os dados ficam) | `sudo docker compose -f /opt/carimbo-hml/deploy/docker/docker-compose.yml down` |

Nunca use `down -v`: o `-v` apaga o banco e os certificados enviados.

Os backups ficam em `/var/backups/carimbo-hml` por 30 dias, no mesmo servidor.
Não há backup automático diário: ele roda ao atualizar ou pelo comando acima.
A cópia dos XMLs (volume `arquivos`) não entra nele; os XMLs também estão no banco.

Para restaurar um backup num banco novo e conferir antes de usar:

```bash
sudo docker exec carimbo-hml-banco-1 createdb -U carimbo conferencia
```

```bash
sudo sh -c 'docker exec -i carimbo-hml-banco-1 pg_restore -U carimbo -d conferencia --exit-on-error < /var/backups/carimbo-hml/ARQUIVO.dump'
```

## Como funciona

| Parte | Papel |
|---|---|
| nginx do servidor | Recebe o HTTPS na 8443 e repassa para `127.0.0.1:8091` |
| `web` | nginx com a pasta `public/` |
| `app` | PHP 8.3: painel, portal e API |
| `worker` (2) | Enviam as notas |
| `banco` | PostgreSQL 16, sem porta aberta |

As senhas ficam em `config/*.local.php` e `deploy/docker/segredos/`, fora do Git e
fora das imagens. Guarde o arquivo `senhas-*.tgz` do backup em local seguro: sem a
`chave_certificados`, os certificados precisam ser enviados de novo.
