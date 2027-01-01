"""Offline application snapshot. Never restore over a populated host."""
import argparse
import hashlib
import json
import os
from pathlib import Path
import re
import subprocess as sp
import tempfile
import time


def require(condition, message):
    if not condition:
        raise SystemExit(message)


def run(*args, **options):
    return sp.run(args, check=True, **options)


def output(*args):
    return run(*args, stdout=sp.PIPE, text=True).stdout.strip()


def identifiers():
    return set(output("docker", "volume", "ls", "-q").splitlines())


def mysql(command, *args):
    # Use the compose service's own environment. No password in argv or dumps.
    return ["docker", "exec", "-i", db, "sh", "-ec",
            'export MYSQL_PWD="$MYSQL_PASSWORD"; exec '+command+' -u "$MYSQL_USER" "$@" "$MYSQL_DATABASE"',
            "db", *args]


def query(sql):
    return output(*mysql("mysql", "-BN", "-e", sql))


def volumes():
    return set(re.findall(r"^vl_ws_\d+_data$", "\n".join(identifiers()), re.M))


def target(label):
    if label == "storage":
        return args.project + "_visionlab-storage"
    if label == "extensions":
        return args.extensions
    require(re.fullmatch(r"vl_ws_\d+_data", label), "Unexpected volume name")
    return args.lab_prefix + label


def tar_command(name, reading):
    return ["docker", "run", "--rm", "-i", "--network", "none", "--read-only",
            "--mount", "type=volume,source="+name+",target=/data"+(",readonly" if reading else ""),
            "alpine", "tar", *(["-czf", "-", "-C", "/data", "."] if reading else ["-xzf", "-", "-C", "/data"])]


def digest(path):
    sha = hashlib.sha256()
    with path.open("rb") as stream:
        for chunk in iter(lambda: stream.read(1024*1024), b""):
            sha.update(chunk)
    return sha.hexdigest()


def crypt(src, dst, decrypt=False):
    run("gpg", "--batch", "--no-symkey-cache", "--pinentry-mode", "loopback",
        "--passphrase-file", str(args.key_file), "--output", str(dst),
        *(["--decrypt"] if decrypt else ["--symmetric", "--cipher-algo", "AES256"]),
        str(src))


def backup(tmp):
    require(not args.archive.exists(), "Choose a new backup directory")
    labs = volumes()
    existing = identifiers()
    require(target("storage") in existing and target("extensions") in existing, "Missing application volume")
    missing = [i for i in query("SELECT id FROM workspaces WHERE status='running'").splitlines()
               if f"vl_ws_{i}_data" not in labs]
    require(not missing, "Running workspaces missing storage")
    labels = ["storage", "extensions", *sorted(labs)]
    for label in labels:
        require(not output("docker", "ps", "-q", "--filter", "volume="+target(label)), "Stop writers for "+label)
    args.archive.mkdir(mode=0o700)
    manifest = {"format": 1, "project": args.project, "snapshot": int(time.time()),
                "revision": output("git", "-C", str(Path(__file__).resolve().parent), "rev-parse", "HEAD"),
                "migrations": query("SELECT migration FROM migrations ORDER BY migration").splitlines(),
                "files": {}}
    for label in ["mysql", *labels]:
        path = tmp / label
        with path.open("wb") as stream:
            if label == "mysql":
                run(*mysql("mysqldump", "--single-transaction", "--quick", "--no-tablespaces",
                           "--hex-blob", "--set-gtid-purged=OFF"), stdout=stream)
            else:
                run(*tar_command(target(label), True), stdout=stream)
        require(path.stat().st_size > 0, "Empty snapshot")
        manifest["files"][label] = digest(path)
        crypt(path, args.archive / (label+".gpg"))
        path.unlink()
    require(volumes() == labs, "Volume inventory changed. Discard this incomplete snapshot.")
    meta = tmp / "manifest"
    meta.write_text(json.dumps(manifest))
    # Written last so an interrupted backup cannot pass restore preflight.
    crypt(meta, args.archive / "manifest.gpg")
    print("Snapshot complete.", len(labs), "lab volumes.")


def restore(tmp):
    require(not query("SHOW TABLES"), "Restore requires an empty database")
    crypt(args.archive / "manifest.gpg", tmp / "manifest", True)
    manifest = json.loads((tmp / "manifest").read_text())
    files = manifest["files"]
    require(manifest["format"] == 1 and {"mysql", "storage", "extensions"} <= files.keys(),
            "Unsupported or incomplete backup")
    labels = [label for label in files if label != "mysql"]
    names = {target(label) for label in labels}
    require(len(names) == len(labels) and not names.intersection(identifiers()), "Destination volume already exists")
    # Validate every encrypted component before making any database or volume changes.
    for label, expected in files.items():
        path = tmp / label
        crypt(args.archive / (label+".gpg"), path, True)
        require(digest(path) == expected, "Snapshot digest mismatch")
        if label != "mysql":
            run("tar", "-tzf", str(path), stdout=sp.DEVNULL)
    for label in labels:
        name = target(label)
        require(name not in identifiers(), "Volume appeared during restore")
        run("docker", "volume", "create", name, stdout=sp.DEVNULL)
        with (tmp / label).open("rb") as stream:
            run(*tar_command(name, False), stdin=stream)
    with (tmp / "mysql").open("rb") as stream:
        run(*mysql("mysql"), stdin=stream)
    require(query("SELECT migration FROM migrations ORDER BY migration").splitlines() == manifest["migrations"],
            "Migration history mismatch")
    print("Restored", manifest["revision"], "into", args.project, "with", len(labels), "volumes.")


if __name__ == "__main__":
    os.umask(0o077)
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("action", choices=["backup", "restore"])
    parser.add_argument("archive", type=Path)
    parser.add_argument("--project", required=True)
    parser.add_argument("--extensions", default="visionlab-extensions")
    parser.add_argument("--lab-prefix", default="", help="For isolated restore rehearsals only")
    parser.add_argument("--key-file", required=True, type=Path)
    args = parser.parse_args()
    for value in [args.project, args.extensions, args.lab_prefix or "default"]:
        require(re.fullmatch(r"[a-z0-9][a-z0-9_-]*", value), "Invalid project or volume name")
    require(args.action == "restore" or not args.lab_prefix, "Prefix only allowed for restore drills")
    require(args.key_file.is_file() and not args.key_file.stat().st_mode & 0o077, "Protect the passphrase file with mode 600")
    require(len(args.key_file.open("rb").readline().strip()) >= 32, "Supply a long random passphrase")
    require(not args.key_file.resolve().is_relative_to(args.archive.resolve()), "Store the key separately")
    containers = output("docker", "ps", "--filter", "label=com.docker.compose.project="+args.project,
                        "--format", '{{.ID}} {{.Label "com.docker.compose.service"}}').splitlines()
    require(len(containers) == 1 and containers[0].endswith(" visionlab-mysql"),
            "Stop all project services except visionlab-mysql")
    db = containers[0].split()[0]
    with tempfile.TemporaryDirectory(prefix="vl-recovery-") as folder:
        (backup if args.action == "backup" else restore)(Path(folder))
