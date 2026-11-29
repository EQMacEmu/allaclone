# Windows wrapper: sync C:\TAKP\allaclone into the WSL checkout Docker serves, then update-allaclone.
# Usage (from PowerShell):  .\container\sync-from-takp.ps1
$ErrorActionPreference = 'Stop'
$wslScript = '/home/brossdh/allaclone/container/sync-from-takp.sh'
$takpScript = 'C:\TAKP\allaclone\container\sync-from-takp.sh'

# Seed/update the helper into WSL before running (container/ is not rsynced by the script itself first run).
wsl -e bash -lc "mkdir -p /home/brossdh/allaclone/container && cp -f /mnt/c/TAKP/allaclone/container/sync-from-takp.sh $wslScript && chmod +x $wslScript"
wsl -e bash $wslScript
if ($LASTEXITCODE -ne 0) {
	throw "sync-from-takp.sh failed with exit $LASTEXITCODE"
}
