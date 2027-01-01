"""Read NUL-delimited added or modified paths. Never open the files themselves."""
import sys
from pathlib import PurePosixPath


def runtime_path(name):
    path = PurePosixPath(name)
    return (
        (path.name == ".env" or path.name.startswith(".env.") and path.name != ".env.example")
        or "node_modules" in path.parts
        or name.startswith(("storage/workspaces/", "storage/ide-releases/", "public/build/"))
        or path.suffix.lower() in {".sqlite", ".pem", ".vsix"}
    )


paths = sys.stdin.buffer.read().decode("utf-8", "surrogateescape").split("\0")
if any(runtime_path(path) for path in paths if path):
    sys.exit("Runtime state, secrets or downloaded artifacts changed. Review locally before releasing.")
