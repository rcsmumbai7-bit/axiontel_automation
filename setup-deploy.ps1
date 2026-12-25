# One-time setup of BigRock deployment. Does NOT switch deployment on and changes nothing on the server.
#   1. creates a key used only for deployment (.local/axiontel_deploy, never committed)
#   2. creates the GitHub environment "production", usable from main only
#   3. stores the private key and the server's identity there as secrets
#   4. stores the server address, user and folder as variables
$ErrorActionPreference = 'Stop'
Set-Location $PSScriptRoot
$repo = 'rcsmumbai7-bit/axiontel_automation'
$server = '66.116.229.254'
$expected = 'SHA256:QHjrfQQu0WMfPUqiGiBrfIQUpaUdISUtV+XfbZ223sk' # seen on 30 November 2026; compare with BigRock if you can
function Ok($what) { if ($LASTEXITCODE -ne 0) { throw "$what failed" } }
if ((gh api user --jq .login) -ne 'rcsmumbai7-bit') { throw 'Sign in to GitHub CLI as rcsmumbai7-bit first' }
$user = (Read-Host 'cPanel username').Trim()
if ($user -notmatch '^[a-z0-9_]+$') { throw 'That does not look like a cPanel username' }
$docroot = (Read-Host "Full path of the automation.axiontel.co folder (cPanel > Domains, e.g. /home/$user/automation.axiontel.co)").Trim().TrimEnd('/')
if ($docroot -notmatch '^/home\d*/[a-z0-9_]+/[\w./-]+$' -or $docroot -match '\.\.' -or $docroot -match '/public_html$') { throw 'Give the subdomain''s own folder. The main public_html folder is refused.' }
$key = '.local/axiontel_deploy'
if (-not (Test-Path $key)) { cmd /c "ssh-keygen -q -t ed25519 -N """" -C axiontel-deploy -f .local\axiontel_deploy"; Ok 'Key creation' }
$known = @(ssh-keyscan -t ed25519 $server 2>$null | Where-Object { $_ -notmatch '^#' })
if ($known.Count -ne 1) { throw 'The server did not answer' }
$sha = [Security.Cryptography.SHA256]::Create().ComputeHash([Convert]::FromBase64String(($known[0] -split ' ')[2]))
if ("SHA256:$([Convert]::ToBase64String($sha).TrimEnd('='))" -ne $expected) { throw 'The server identity has changed. Stop and ask BigRock.' }
cmd /c "echo {""deployment_branch_policy"":{""protected_branches"":false,""custom_branch_policies"":true}}| gh api -X PUT repos/$repo/environments/production --input - >nul"; Ok 'Environment'
if ((gh api "repos/$repo/environments/production/deployment-branch-policies" --jq '.branch_policies[].name') -notcontains 'main') {
    gh api -X POST "repos/$repo/environments/production/deployment-branch-policies" -f name=main | Out-Null; Ok 'Branch rule'
}
cmd /c "gh secret set BIGROCK_SSH_KEY --repo $repo --env production < .local\axiontel_deploy"; Ok 'Key secret'
gh secret set BIGROCK_KNOWN_HOSTS --repo $repo --env production --body $known[0]; Ok 'Server identity'
foreach ($v in @(@('BIGROCK_HOST', $server), @('BIGROCK_PORT', '22'), @('BIGROCK_USER', $user), @('BIGROCK_DOCROOT', $docroot))) { gh variable set $v[0] --repo $repo --body $v[1]; Ok $v[0] }
Write-Host "`nNow in cPanel > SSH Access > Manage SSH Keys > Import Key, paste this PUBLIC key, then Manage > Authorize:`n" -ForegroundColor Green
Get-Content "$key.pub"
