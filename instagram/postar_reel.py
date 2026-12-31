"""Publica no Instagram um Reel já aprovado, pela API oficial, com o mesmo token dos carrosséis.

Lê a pasta reels/<slug>/ do próprio checkout: video.mp4 (H.264, até 1920 px, menos de 100 MB), legenda.txt e, opcionais,
capa.jpg (capa do Reel, buscada pela Meta por URL pública temporária, midia.py) e colaboradores.txt (um usuário
por linha, convite de collab). O vídeo sobe direto do runner (envio retomável); se a Meta recusar, tenta por URL pública.
Grava publicado.json na pasta. O token nunca é impresso.

Uso: python instagram/postar_reel.py <slug> [--ensaio]     (variável REF = branch onde a pasta está)
--ensaio monta o Reel na Meta e para antes de publicar, sem convidar colaboradores e sem gravar nada.
"""
from __future__ import annotations

import json
import os
import re
import sys
import time
import urllib.error
import urllib.request

sys.path.insert(0, os.path.dirname(__file__))
from midia import hospedar  # noqa: E402
from postar import chamar  # noqa: E402


def esperar(container: str, minutos: int = 15) -> None:
    for _ in range(minutos * 6):
        r = chamar("GET", container, {"fields": "status_code,status"})
        st = r.get("status_code")
        if st == "FINISHED":
            return
        if st in ("ERROR", "EXPIRED"):
            raise SystemExit(f"o Instagram não processou o vídeo: {st} {r.get('status', '')}")
        time.sleep(10)
    raise SystemExit(f"o vídeo não ficou pronto em {minutos} minutos")


def enviar(container: str, caminho: str) -> None:
    token = os.environ["IG_ACCESS_TOKEN"]
    versao = os.environ.get("IG_API_VERSION") or "v27.0"
    dados = open(caminho, "rb").read()
    req = urllib.request.Request(f"https://rupload.facebook.com/ig-api-upload/{versao}/{container}", data=dados, method="POST",
                                 headers={"Authorization": f"OAuth {token}", "offset": "0", "file_size": str(len(dados))})
    try:
        with urllib.request.urlopen(req, timeout=600) as r:
            r.read()
    except urllib.error.HTTPError as e:
        raise RuntimeError(f"envio recusado ({e.code}): {e.read().decode(errors='replace')[:300]}") from None


def main() -> None:
    ensaio = "--ensaio" in sys.argv[2:]
    slug = sys.argv[1].strip().strip("/")
    if not re.fullmatch(r"[a-z0-9-]{3,60}", slug):
        raise SystemExit(f"slug inválido: {slug!r}")
    local = os.path.join("reels", slug)
    if not ensaio and os.path.exists(os.path.join(local, "publicado.json")):
        raise SystemExit(f"{slug} já foi publicado (publicado.json existe); nada a fazer")
    video = os.path.join(local, "video.mp4")
    legenda = open(os.path.join(local, "legenda.txt"), encoding="utf-8").read().strip()
    if len(legenda) > 2200 or legenda.count("#") > 30:
        raise SystemExit("legenda fora do limite do Instagram")
    uid = os.environ["IG_USER_ID"]
    base = "" if ensaio else f"https://raw.githubusercontent.com/{os.environ['REPO']}/{os.environ['REF']}/reels/{slug}/"
    p = {"media_type": "REELS", "caption": legenda, "share_to_feed": "true"}
    capa = os.path.join(local, "capa.jpg")
    if os.path.exists(capa):
        p["cover_url"] = hospedar([capa], base) + "capa.jpg"
    col = os.path.join(local, "colaboradores.txt")
    if os.path.exists(col) and not ensaio:
        nomes = [l.strip().lstrip("@") for l in open(col, encoding="utf-8") if l.strip()]
        if nomes:
            p["collaborators"] = json.dumps(nomes)
    try:
        cid = chamar("POST", f"{uid}/media", {**p, "upload_type": "resumable"})["id"]
        enviar(cid, video)
        modo = "envio direto"
    except (RuntimeError, SystemExit) as e:
        print(f"envio direto falhou ({e}); tentando por URL pública")
        cid = chamar("POST", f"{uid}/media", {**p, "video_url": hospedar([video], base) + "video.mp4"})["id"]
        modo = "URL pública"
    esperar(cid)
    if ensaio:
        print(f"ensaio ok: {slug}, vídeo por {modo}; nada foi publicado")
        return
    mid = chamar("POST", f"{uid}/media_publish", {"creation_id": cid})["id"]
    link = chamar("GET", mid, {"fields": "permalink"}).get("permalink")
    json.dump({"media_id": mid, "permalink": link, "modo": modo, "publicado_em": time.strftime("%Y-%m-%dT%H:%M:%SZ", time.gmtime())},
              open(os.path.join(local, "publicado.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(f"publicado: {slug} -> {link}")


if __name__ == "__main__":
    main()
