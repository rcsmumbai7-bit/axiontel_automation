# .\ship.cmd "what changed"   Commits, opens a pull request, waits for the tests and merges. Merging to main starts the deployment.
param([Parameter(Mandatory = $true)][string]$Message)
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$repo = 'rcsmumbai7-bit/axiontel_automation'
function Run { param([string]$What, [scriptblock]$Do) & $Do; if ($LASTEXITCODE -ne 0) { throw "$What failed" } }
$perm = gh repo view $repo --json viewerPermission --jq .viewerPermission
if ($perm -notin 'WRITE', 'MAINTAIN', 'ADMIN') { throw "The signed-in GitHub account cannot write to $repo. Run: gh auth login" }
Run 'Fetch' { git fetch -q origin main }
$branch = 'change/' + (Get-Date -Format 'yyyyMMdd-HHmmss')
if ((git branch --show-current) -eq 'main') { Run 'Branch' { git switch -q -c $branch } } else { $branch = git branch --show-current }
Run 'Stage' { git add -A }
Run 'Secret check' { node deploy/check-secrets.mjs }
git diff --cached --quiet
if ($LASTEXITCODE -ne 0) { Run 'Commit' { git commit -q -m $Message } }
elseif ((git rev-list --count origin/main..HEAD) -eq '0') { git switch -q main; throw 'Nothing has changed' }
Run 'Push' { git push -q -u origin $branch }
$open = gh pr list --repo $repo --head $branch --state open --json number --jq '.[0].number'
if (-not $open) { Run 'Pull request' { gh pr create --repo $repo --base main --head $branch --title $Message --body 'Opened by ship.cmd. Merged only when every check passes.' } }
Write-Host 'Waiting for the tests...'
for ($i = 0; $i -lt 24; $i++) { # checks take a moment to register
    $n = gh pr view $branch --repo $repo --json statusCheckRollup --jq '.statusCheckRollup | length'
    if ([int]$n -gt 0) { break }
    Start-Sleep 5
}
if ([int]$n -eq 0) { throw 'No checks started, so nothing was merged' }
gh pr checks $branch --repo $repo --watch --fail-fast --interval 10
if ($LASTEXITCODE -ne 0) { throw 'A check failed, so nothing was merged. Fix it and run ship.cmd again on this branch.' }
$sha = git rev-parse HEAD
Run 'Merge' { gh pr merge $branch --repo $repo --squash --delete-branch --match-head-commit $sha }
git switch -q main 2>$null
Run 'Update main' { git pull -q --ff-only origin main }
Write-Host 'Merged. Deployment progress: gh run watch' -ForegroundColor Green
