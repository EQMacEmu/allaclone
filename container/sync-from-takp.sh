#!/bin/bash
# Sync Cursor checkout (C:\TAKP\allaclone via /mnt/c) into this WSL tree, then deploy to /app/www.
# Run from WSL:  cd ~/allaclone/container && ./sync-from-takp.sh
# Or from Windows:  .\container\sync-from-takp.ps1
set -euo pipefail

cd -- "$(dirname -- "${BASH_SOURCE[0]}")"
container_dir=$PWD
wsl_root=$(cd .. && pwd)

takp_src=${TAKP_ALLACLONE:-/mnt/c/TAKP/allaclone}
if [[ ! -d $takp_src ]]; then
	echo "TAKP allaclone not found at: $takp_src" >&2
	echo "Set TAKP_ALLACLONE to the /mnt/c/... path if needed." >&2
	exit 1
fi

# Windows checkouts often ship CRLF; bash rejects "pipefail\r" and shebang "#!/bin/bash\r".
strip_crlf() {
	local f
	for f in "$@"; do
		[[ -f $f ]] || continue
		sed -i 's/\r$//' "$f"
	done
}

if [[ $(readlink -f "$takp_src") == $(readlink -f "$wsl_root") ]]; then
	echo "Source and destination are the same tree; skipping rsync."
else
	echo "Syncing $takp_src -> $wsl_root"
	# Application files only; keep WSL container/, .git/, and local runtime state.
	rsync -a \
		--exclude '.git/' \
		--exclude 'container/' \
		--exclude 'host_quests/' \
		--exclude 'NUL' \
		--exclude '*.swp' \
		--exclude '*~' \
		"$takp_src/" "$wsl_root/"
fi

# Keep this helper current without rsyncing the whole container/ tree.
if [[ -f $takp_src/container/sync-from-takp.sh ]]; then
	cp -f "$takp_src/container/sync-from-takp.sh" "$container_dir/sync-from-takp.sh"
	chmod +x "$container_dir/sync-from-takp.sh"
fi
if [[ -f $takp_src/container/sync-from-takp.ps1 ]]; then
	cp -f "$takp_src/container/sync-from-takp.ps1" "$container_dir/sync-from-takp.ps1"
fi

strip_crlf \
	"$container_dir/sync-from-takp.sh" \
	"$container_dir/maintenance" \
	"$container_dir"/ops/*.sh

chmod +x "$container_dir/maintenance" "$container_dir/sync-from-takp.sh"

# Prior deploys chown www to root; host-side rsync in update-allaclone needs write access.
if command -v docker >/dev/null && [[ -f compose.yaml ]]; then
	docker compose exec -T --user root allaclone chown -R 1000:1000 /app/www >/dev/null 2>&1 || true
fi

echo "Deploying with ./maintenance update-allaclone"
./maintenance update-allaclone

cat <<EOF

Deployed. Hard-refresh:
  https://localhost:8443/spawngroup.php?id=225731
  https://localhost:8443/npc.php?id=217009
  https://localhost:8443/zone.php?name=pofire
EOF
