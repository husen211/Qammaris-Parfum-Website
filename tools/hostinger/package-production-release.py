"""Package tracked application code and built dependencies; never runtime data."""
import os
from pathlib import Path
import re
import subprocess
import tarfile

revision = os.environ.get("RELEASE_REVISION", "")
if not re.fullmatch(r"[a-f0-9]{40}", revision):
    raise SystemExit("Invalid release revision")
if subprocess.check_output(["git", "rev-parse", "HEAD"], text=True).strip() != revision:
    raise SystemExit("Revision does not match checkout")
tracked = subprocess.check_output(["git", "ls-files", "-z"]).decode().split("\0")
# database/data/ holds committed reference files a migration loads (ORD-30 kelurahan list), never runtime data.
prefixes = ("app/", "bootstrap/", "config/", "database/migrations/", "database/data/", "resources/", "routes/", "public/", "tools/hostinger/")
roots = {"artisan", "composer.json", "composer.lock"}
# bootstrap/cache ships only its .gitignore: the folder must exist for artisan run from the package (OPS-DEPLOY-01),
# but no cache file from the build machine may travel with the release.
files = {Path(name) for name in tracked if name and (name in roots or name.startswith(prefixes))
         and (name == "bootstrap/cache/.gitignore" or not name.startswith(("bootstrap/cache/", "public/storage/", "public/build/")))}
for required in [Path("vendor/autoload.php"), Path("public/build/manifest.json")]:
    if not required.is_file():
        raise SystemExit("Missing runtime dependencies or built assets")
for root in [Path("vendor"), Path("public/build")]:
    files.update(path for path in root.rglob("*") if path.is_file())
if any(path.is_symlink() or ".env" in path.parts or ".git" in path.parts for path in files):
    raise SystemExit("Unexpected link or secret file in release")
Path("release-revision.txt").write_text(revision + "\n")
files.add(Path("release-revision.txt"))
with tarfile.open("production-release.tar.gz", "w:gz") as archive:
    # Include directory modes: implicit tar parents would inherit the private deploy umask,
    # making public assets unreadable by the hosting web server.
    directories = {parent for path in files for parent in path.parents if parent != Path(".")}
    for directory in sorted(directories, key=lambda path: (len(path.parts), path.as_posix())):
        info = tarfile.TarInfo(directory.as_posix())
        info.type = tarfile.DIRTYPE
        info.mode = 0o755
        archive.addfile(info)
    for path in sorted(files):
        archive.add(path, arcname=path.as_posix(), recursive=False)
print(f"Release packaged: {len(files)} files; no env, media, sessions, database or accounts")
