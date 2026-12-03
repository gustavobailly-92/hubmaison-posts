# Posts do Instagram · Maison Invest

Publicação automática no @maison.invest pela API oficial da Meta. Saiu do `hubmaison-comparador-ativos` em 03/12/2026
(importado com todo o histórico), para o comparador poder ficar privado. Este repositório é público de propósito: a API da
Meta busca as imagens pelo endereço `raw.githubusercontent.com` da branch `posts`, e repositório público não gasta minutos
de Actions.

## Workflows

| Workflow | Quando roda | O que faz |
| --- | --- | --- |
| `postar-datas.yml` | todo dia às 07h40, 11h40, 16h40 e 19h40 (Brasília) e quando `aprovados.json` muda | data comemorativa aprovada do dia (`datas-comemorativas/`) |
| `postar-focus.yml` | segunda a quarta, 08h40, 09h40 e 11h10 | Focus da semana (`focus/`) |
| `postar-ipca.yml` | dias úteis, 09h30 e 12h00 (o `ipca-mensal/hoje.py` decide se há IPCA a publicar) | IPCA do mês (`ipca-mensal/`) |
| `gerar-posts.yml` | terça a sábado, 10h52 e 12h52, ou por disparo | posts de resultados das empresas; publica sozinho o que a regra do `instagram/auto.py` permite |
| `postar-instagram.yml` | por disparo | publica uma pasta da branch `posts` |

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

## Segredos

`IG_USER_ID` e `IG_ACCESS_TOKEN` em Settings, Secrets and variables, Actions. Variável opcional `IG_API_VERSION` (sem ela, `v27.0`).
