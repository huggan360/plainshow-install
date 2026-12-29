#!/usr/bin/env bash
# Installs PlainShow in a fresh systemd container: tests/docker/run.sh debian
# With PLAINSHOW_TEST_DRIVE=1 the machine has a data drive at /mnt/data (needs sudo for the mount).
# The installer comes from this checkout (PLAINSHOW_INSTALL_DIR); the apps from GitHub.
set -euo pipefail
DISTRO=${1:?distro, for example debian}
HERE=$(cd "$(dirname "$0")" && pwd)
ROOT=$(cd "$HERE/../.." && pwd)
NAME=plainshow-test-$DISTRO
docker build -q -t "$NAME" -f "$HERE/$DISTRO.Dockerfile" "$HERE" >/dev/null
docker rm -f "$NAME" >/dev/null 2>&1 || true
DRIVE=()
if [ "${PLAINSHOW_TEST_DRIVE:-}" = 1 ]; then
    IMAGE=$(mktemp /var/tmp/plainshow-drive-XXXXXX)
    MOUNT=$(mktemp -d /var/tmp/plainshow-mount-XXXXXX)
    truncate -s 300G "$IMAGE" # Sparse: takes only what is written.
    mkfs.ext4 -q -E lazy_itable_init=1 "$IMAGE"
    sudo mount -o loop "$IMAGE" "$MOUNT"
    DRIVE=(-v "$MOUNT:/mnt/data")
fi
docker run -d --name "$NAME" --hostname "$NAME" --privileged --cgroupns=host -v /sys/fs/cgroup:/sys/fs/cgroup:rw \
    --tmpfs /run --tmpfs /run/lock ${DRIVE[@]+"${DRIVE[@]}"} -v "$ROOT:/opt/plainshow-install-src:ro" "$NAME" >/dev/null
sleep 3
if [ ${#DRIVE[@]} -gt 0 ]; then
    docker exec "$NAME" sh -c 'echo "$(findmnt -no SOURCE /mnt/data | sed "s/\[.*//") /mnt/data ext4 defaults,nofail 0 2" >> /etc/fstab; cat /etc/fstab'
fi
docker exec "$NAME" sh -c 'rm -rf /opt/installer && cp -r /opt/plainshow-install-src /opt/installer && rm -rf /opt/installer/vendor'
docker exec -e PLAINSHOW_INSTALL_DIR=/opt/installer "$NAME" bash /opt/installer/install.sh --answers=/opt/installer/tests/docker/answers.json
