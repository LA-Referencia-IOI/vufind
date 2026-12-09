#!/usr/bin/env python3
"""Download the pinned text-only browser model and runtime. Requires Python 3.11+."""

import argparse
import configparser
import hashlib
import os
import re
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from tempfile import NamedTemporaryFile
from urllib.request import urlopen


CDN = "https://cdn.jsdelivr.net/npm"
ORT = f"{CDN}/onnxruntime-web@1.31.0-dev.20260914-8d85527a0/dist"
TRANSFORMERS = f"{CDN}/@huggingface/transformers@4.3.1/dist"
MODEL_FILES = (
    "config.json",
    "tokenizer_config.json",
    "tokenizer.json",
    "onnx/model_quantized.onnx",
    "onnx/model_quantized.onnx_data",
)
RUNTIME_FILES = {
    "transformers.min.js": (TRANSFORMERS, "8d6716d9086f57c30a4bf367dba61b887593573c770c454465e8019b2703e743"),
    "ort-wasm-simd-threaded.asyncify.mjs": (ORT, "0966b6105cd936744498aa60df7a22cbd47af3374dbc64a9ab561c08a71e3611"),
    "ort-wasm-simd-threaded.asyncify.wasm": (ORT, "49871f5a4409519797e127440868a6d1923339d9185907f301a5b2a1d90af082"),
    "ort-wasm-simd-threaded.mjs": (ORT, "c57ca56328877353a575e51bbca6f18450027d6c9bf2307a2cb2c41363b4de9f"),
    "ort-wasm-simd-threaded.wasm": (ORT, "06ba057753da3847e4c24f02d91ab133455b0817c69a44993a9a53a2146df9e3"),
}


def fetch(asset):
    dest, url, expected = asset
    if dest.exists():
        with dest.open("rb") as source:
            if hashlib.file_digest(source, "sha256").hexdigest() == expected:
                print("Verified", dest.name, flush=True)
                return

    dest.parent.mkdir(parents=True, exist_ok=True)
    with NamedTemporaryFile(dir=dest.parent, delete=False) as out:
        temp = Path(out.name)
    try:
        sha = hashlib.sha256()
        with urlopen(url, timeout=180) as source, temp.open("wb") as out:
            while chunk := source.read(1024 * 1024):
                sha.update(chunk)
                out.write(chunk)
        if sha.hexdigest() != expected:
            raise ValueError(f"Unexpected SHA-256 for {url}")
        temp.chmod(0o644)
        os.replace(temp, dest)
        print("Downloaded", dest.name, dest.stat().st_size, flush=True)
    finally:
        temp.unlink(missing_ok=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("assets_dir", type=Path)
    parser.add_argument("--config", type=Path, help="embedding.ini override (defaults to local configuration)")
    args = parser.parse_args()
    root = Path(__file__).resolve().parents[2]
    config = configparser.ConfigParser(interpolation=None, strict=False)
    config.read(root / "config/vufind/embedding.ini")
    override = args.config or root / "local/config/vufind/embedding.ini"
    if args.config and not override.is_file():
        parser.error(f"Configuration file not found: {override}")
    config.read(override)
    model_id = config.get("Embedding", "browser_model_id", fallback="").strip('"')
    revision = config.get("Embedding", "browser_revision", fallback="").strip('"')
    if not re.fullmatch(r"[A-Za-z0-9][A-Za-z0-9._-]*/[A-Za-z0-9][A-Za-z0-9._-]*", model_id):
        parser.error("Invalid browser_model_id in embedding.ini")
    if not re.fullmatch(r"[a-f0-9]{40}", revision):
        parser.error("Invalid browser_revision in embedding.ini")
    model_url = f"https://huggingface.co/{model_id}/resolve/{revision}"
    assets = []
    for name in MODEL_FILES:
        digest = config.get("BrowserAssetHashes", name, fallback="").strip('"')
        if not re.fullmatch(r"[a-f0-9]{64}", digest):
            parser.error(f"Missing or invalid SHA-256 in [BrowserAssetHashes] for {name}")
        assets.append((args.assets_dir / "model" / revision / name, f"{model_url}/{name}", digest))
    assets.extend((args.assets_dir / "runtime" / name, f"{base}/{name}", sha)
                  for name, (base, sha) in RUNTIME_FILES.items())
    with ThreadPoolExecutor(max_workers=4) as pool:
        list(pool.map(fetch, assets))


if __name__ == "__main__":
    main()
