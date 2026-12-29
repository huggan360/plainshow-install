#!/usr/bin/env bash
# Checks that a test install keeps its files on the data drive: tests/docker/drive.sh debian
set -euo pipefail
docker exec -i "plainshow-test-${1:?distro}" bash -s <<'SCRIPT'
set -euo pipefail
data=/mnt/data/plainshow
fail() { echo "FAIL $1"; exit 1; }
[ -f "$data/cloud-data/.ncdata" ] || [ -f "$data/cloud-data/.ocdata" ] || fail "Cloud's files are not on the drive"
[ -d "$data/blog-uploads/assets" ] || fail "the blog's uploads are not on the drive"
[ "$(readlink /srv/plainshow/latex/temp)" = "$data/latex-projects" ] || fail "LaTeX projects are not on the drive"
ls "$data"/assistant/models/*.gguf >/dev/null || fail "the Assistant's model is not on the drive"
[ ! -e /srv/plainshow/cloud-data ] && [ ! -e /srv/plainshow/blog-uploads ] || fail "files on the system disk too"
grep -q "$data/blog-uploads" /etc/plainshow/platform.json || fail "the platform file does not know the drive"
user=$(stat -c %U "$data/cloud-data")
for dir in cloud-data blog-uploads latex-projects; do
    setpriv --reuid "$user" --regid "$(id -g "$user")" --clear-groups sh -c "touch $data/$dir/.try && rm $data/$dir/.try" || fail "$user cannot write to $dir"
done
echo "files are on the drive:"; du -sh "$data"/*
SCRIPT
