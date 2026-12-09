#!/usr/bin/env python3
"""Build and package Task 13 from the current checkout using a local Docker daemon."""

import argparse
import gzip
import hashlib
import shutil
import subprocess
from pathlib import Path
from tempfile import TemporaryDirectory
from uuid import uuid4


ROOT = Path(__file__).resolve().parents[2]
TASK12 = "c6f00d3ddd5c07e6a1cfbddae0e13eaf7c1d347c"
PRE_PAYMENT = "f9c56a92602e9c9d1017630aa840bd0a2f32a3e6"
REQUIRED_SOURCE = (
    "app/app/Modules/Order/Infrastructure/Payments/YooKassaPaymentSnapshot.php",
    "app/database/migrations/2026_12_05_000000_allow_confirmed_missing_payment_closure.php",
)
DEPLOY_FILES = (
    ".env.yookassa.example",
    "docker-compose.yookassa.yml",
    "docker/yookassa/compose.vps.yml",
    "docker/yookassa/init.sql",
    "docker/yookassa/DELIVERY.md",
)


def output(*command):
    return subprocess.check_output(command, cwd=ROOT).decode()


def sha256(path):
    with path.open("rb") as stream:
        return hashlib.file_digest(stream, "sha256").hexdigest()


def runtime_source(path):
    if path in {
        ".dockerignore", "app/artisan", "app/composer.json", "app/composer.lock",
        "frontend/.dockerignore", "frontend/Dockerfile", "frontend/index.html",
        "frontend/laravel-api.conf", "frontend/nginx.conf", "frontend/package.json",
        "frontend/package-lock.json", "frontend/vite.config.js",
    }:
        return True
    if path.startswith("app/storage/") and Path(path).name == ".gitignore":
        return True
    return path.startswith((
        "app/app/", "app/bootstrap/", "app/config/", "app/database/migrations/",
        "app/database/seeders/", "app/lang/", "app/public/", "app/resources/",
        "app/routes/", "docker/php/", "frontend/src/",
    ))


def copy_public_file(path, destination):
    source = ROOT / path
    if not source.is_file() or source.resolve() != source:
        raise SystemExit(f"Expected a regular file inside the checkout: {path}")
    target = destination / path
    target.parent.mkdir(parents=True, exist_ok=True)
    shutil.copy2(source, target)


def verify_local_docker():
    # Use the named local socket explicitly so shell overrides cannot select a remote daemon.
    endpoint = output("docker", "context", "inspect", "default",
                      "--format", "{{.Endpoints.docker.Host}}").strip()
    if endpoint != "unix:///var/run/docker.sock":
        raise SystemExit("This delivery requires the local default Docker socket.")
    return ("docker", "--host", endpoint)


def build_delivery(destination):
    docker = verify_local_docker()
    tracked = set(output("git", "ls-files", "-z").rstrip("\0").split("\0"))
    untracked = set(output("git", "ls-files", "--others", "--exclude-standard", "-z").rstrip("\0").split("\0"))
    extra_runtime = {path for path in untracked if runtime_source(path)} - set(REQUIRED_SOURCE)
    if extra_runtime:
        raise SystemExit(f"Review additional untracked runtime files before building: {sorted(extra_runtime)}")

    sources = sorted({path for path in tracked if runtime_source(path)} | set(REQUIRED_SOURCE))
    local_names = {"auth.json", "credentials.json", "id_rsa", "id_ed25519"}
    for path in sources:
        parts = Path(path).parts
        if any(part.startswith(".env") for part in parts) or Path(path).name in local_names or Path(path).suffix in {
            ".key", ".pem", ".p12", ".pfx", ".sqlite", ".sql", ".dump", ".bak",
        }:
            raise SystemExit(f"Review a possible local configuration or credential file: {path}")

    destination.mkdir(mode=0o700)
    for path in DEPLOY_FILES:
        copy_public_file(path, destination)
    template = (destination / ".env.yookassa.example").read_text()
    if any(line.partition("=")[2].strip() for line in template.splitlines()
           if line.strip() and not line.lstrip().startswith("#")):
        raise SystemExit("The acceptance env template must have empty values.")

    revision = output("git", "rev-parse", "HEAD").strip()
    tag = f"{revision[:12]}-{uuid4().hex[:12]}"
    refs = {
        "STAND_PHP_IMAGE": f"pizza-task13-acceptance-php:{tag}",
        "STAND_NGINX_IMAGE": f"pizza-task13-acceptance-nginx:{tag}",
    }
    for filename, base in (("task13-files.txt", TASK12), ("task13-full-files.txt", PRE_PAYMENT)):
        diff = output("git", "diff", "--name-status", "--no-renames", base, "--")
        (destination / filename).write_text(
            f"Base: {base}\nHEAD: {revision}\n\n"
            f"{diff}\nCurrent untracked files:\n" +
            "".join(f"?\t{path}\n" for path in sorted(untracked - {""})),
        )

    with TemporaryDirectory(prefix="pizza-task13-build-") as working:
        staged = Path(working)
        for path in sources:
            if (ROOT / path).exists():
                copy_public_file(path, staged)
            elif path in REQUIRED_SOURCE:
                raise SystemExit(f"Missing required source: {path}")
        (destination / "build-sources.sha256").write_text("".join(
            f"{sha256(staged / path)}  {path}\n" for path in sources if (staged / path).is_file()
        ))

        build = (*docker, "buildx", "build", "--builder", "default", "--platform", "linux/amd64",
                 "--load", "--provenance=false", "--target", "prod")
        subprocess.run((*build, "-t", refs["STAND_PHP_IMAGE"], "-f", "docker/php/Dockerfile", "."),
                       cwd=staged, check=True)
        subprocess.run((*build, "-t", refs["STAND_NGINX_IMAGE"], "--build-arg", "VITE_API_BASE_URL=/api",
                        "-f", "frontend/Dockerfile", "frontend"), cwd=staged, check=True)

    (destination / "images.env").write_text("".join(f"{key}={ref}\n" for key, ref in refs.items()))
    (destination / "image-ids.txt").write_text("".join(
        f"{ref} {output(*docker, 'image', 'inspect', '--format', '{{.Id}}', ref).strip()}\n"
        for ref in refs.values()
    ))
    with subprocess.Popen((*docker, "image", "save", *refs.values()), stdout=subprocess.PIPE) as archive:
        with gzip.open(destination / "images.tar.gz", "xb", compresslevel=3) as compressed:
            shutil.copyfileobj(archive.stdout, compressed)
        if archive.wait():
            raise SystemExit("docker image save failed.")

    (destination / "SHA256SUMS").write_text("".join(
        f"{sha256(path)}  {path.relative_to(destination)}\n"
        for path in sorted(destination.rglob("*")) if path.is_file()
    ))
    print(f"Acceptance delivery: {destination}")


if __name__ == "__main__":
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("destination", type=Path, help="New local directory for the acceptance delivery")
    build_delivery(parser.parse_args().destination.resolve())
