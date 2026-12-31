# Posts do Instagram · Maison Invest

Publicação automática no @maison.invest pela API oficial da Meta. Saiu do `hubmaison-comparador-ativos` em 03/12/2026
(importado com todo o histórico), para o comparador poder ficar privado. As imagens passam por uma pasta temporária em
`hubmaison.com/posts-midia/`, de onde a Meta as busca, então o repositório pode ser privado (aí os minutos de Actions
contam na cota da conta).

## Workflows

| Workflow | Quando roda | O que faz |
| --- | --- | --- |
| `postar-datas.yml` | todo dia às 07h40, 11h40, 16h40 e 19h40 (Brasília) e quando `aprovados.json` muda | data comemorativa aprovada do dia (`datas-comemorativas/`) |
| `postar-focus.yml` | segunda a quarta, 08h40, 09h40 e 11h10 | Focus da semana (`focus/`) |
| `postar-ipca.yml` | dias úteis, 09h30 e 12h00 (o `ipca-mensal/hoje.py` decide se há IPCA a publicar) | IPCA do mês (`ipca-mensal/`) |
| `gerar-posts.yml` | terça a sábado, 10h52 e 12h52, ou por disparo | posts de resultados das empresas; publica sozinho o que a regra do `instagram/auto.py` permite |
| `postar-instagram.yml` | por disparo | publica uma pasta da branch `posts` |
| `postar-reel.yml` | quando `reels/<slug>/` chega numa branch `reel/<slug>` | publica o Reel; crie a branch a partir da `main` |
| `testar-publicacao.yml` | push numa branch `teste-midia/...` ou por disparo | ensaio: monta o carrossel na Meta e não publica |

## Branches

- `main`: workflows e o código de cada tipo de post; `instagram/postar.py` publica (usa o nome deste repositório para
  montar o endereço das imagens).
- `post-template`: código do post de resultados (`post/gerar.sh`).
- `posts`: o que foi gerado, uma pasta por post (`AAAA-MM-DD/...`); `publicado.json` na pasta impede publicar de novo.

## Dados de resultados

O `gerar-posts.yml` baixa `index.json` e os arquivos de cada empresa de
`https://hubmaison.com/comparadordeativos/data/resultados/`, publicados pelo comparador a cada atualização (terça a sábado,
a partir das 10h07). Antes vinham da branch `resultados` do comparador, que disparava este workflow ao terminar; isso não
funciona entre repositórios.

## Imagens (Hostinger)

A Meta só aceita imagem por endereço público. `instagram/midia.py` envia as do post para `hostinger/receber-midia.php`
(no ar em `public_html/posts-midia/`), que as guarda numa pasta de nome sorteado e apaga depois de 48 horas. A autorização é o
token OIDC da execução, então não há senha. Se a Hostinger falhar e o repositório for público, usa o endereço do GitHub.
Mudou o PHP aqui? Ele precisa ser copiado para a Hostinger; não há publicação automática.

## Segredos

`IG_USER_ID` e `IG_ACCESS_TOKEN` em Settings, Secrets and variables, Actions. Variável opcional `IG_API_VERSION` (sem ela, `v27.0`).
