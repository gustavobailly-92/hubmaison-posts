"""Põe as imagens de um post num endereço público temporário, de onde a Meta as busca (hubmaison.com/posts-midia/).

A Meta só aceita imagem de carrossel e capa de Reel por URL pública, e repositório privado não serve arquivo por URL. O envio
vai para hostinger/receber-midia.php, que apaga a pasta depois de 48 horas. A prova de origem é o token OIDC da execução
(o workflow precisa de "id-token: write"); não há segredo guardado.

Se a Hostinger falhar e o repositório ainda for público, usa o raw.githubusercontent.com, como antes.
"""
from __future__ import annotations

import io
import json
import os
import time
import urllib.error
import urllib.request
import zipfile

PUBLICO = "https://hubmaison.com/posts-midia"
RECEPTOR = f"{PUBLICO}/receber-midia.php"
AGENTE = {"User-Agent": "hubmaison-posts/1.0"}


def _token() -> str:
    pedido = urllib.request.Request(f"{os.environ['ACTIONS_ID_TOKEN_REQUEST_URL']}&audience={PUBLICO}",
                                    headers={"Authorization": f"bearer {os.environ['ACTIONS_ID_TOKEN_REQUEST_TOKEN']}"})
    with urllib.request.urlopen(pedido, timeout=30) as r:
        token = json.loads(r.read())["value"]
    print(f"::add-mask::{token}")
    return token


def _enviar(arquivos: list[str]) -> str:
    buf = io.BytesIO()
    with zipfile.ZipFile(buf, "w", zipfile.ZIP_STORED) as z:
        for a in arquivos:
            z.write(a, os.path.basename(a))
    token = _token()   # um por tentativa: o receptor não aceita o mesmo duas vezes
    pedido = urllib.request.Request(RECEPTOR, data=buf.getvalue(), method="POST", headers={
        **AGENTE, "Content-Type": "application/zip", "Authorization": f"Bearer {token}", "X-Token-Github": token})
    try:
        with urllib.request.urlopen(pedido, timeout=300) as r:
            return json.loads(r.read())["base"]
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"{e.code}: {e.read().decode(errors='replace')[:300]}") from None


def _no_ar(base: str, arquivos: list[str]) -> None:
    """Confere, sem credencial nenhuma, que cada arquivo abre e chega idêntico ao original
    (a CDN da Hostinger recomprime imagem quando o .htaccess não manda no-transform)."""
    for a in arquivos:
        with urllib.request.urlopen(urllib.request.Request(base + os.path.basename(a), headers=AGENTE), timeout=120) as r:
            if r.read() != open(a, "rb").read():
                raise RuntimeError(f"{os.path.basename(a)} chegou diferente do original")


def hospedar(arquivos: list[str], reserva: str) -> str:
    """Devolve o endereço público (com / no fim) onde estão os arquivos. reserva: o endereço no raw.githubusercontent.com
    (vazio: sem reserva, para o ensaio só passar se a Hostinger funcionar)."""
    erro = None
    for espera in (0, 15, 45):
        time.sleep(espera)
        try:
            base = _enviar(arquivos)
            _no_ar(base, arquivos)
            print(f"imagens na Hostinger: {len(arquivos)} arquivo(s)")
            return base
        except Exception as e:  # noqa: BLE001
            erro = e
            print(f"::warning::Hostinger não recebeu as imagens ({e})")
    try:
        if not reserva:
            raise RuntimeError("sem reserva")
        _no_ar(reserva, arquivos)
    except Exception:  # noqa: BLE001
        raise SystemExit(f"sem endereço público para as imagens: a Hostinger falhou ({erro}) e não há reserva no GitHub") from None
    print("::warning::Usando o endereço do GitHub como reserva; ele deixa de existir quando o repositório for privado")
    return reserva
