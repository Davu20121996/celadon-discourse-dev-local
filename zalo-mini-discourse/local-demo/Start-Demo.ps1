#Requires -Version 5.1
param([switch] $GlpiZaloOnly)

$ErrorActionPreference = 'Stop'
$envFile = Join-Path $PSScriptRoot 'env.docker'
$composeFile = Join-Path $PSScriptRoot 'compose.yaml'
$bridgeEnvFile = Join-Path (Split-Path -Parent $PSScriptRoot) 'env.docker'
$glpiZaloOverlay = Join-Path $PSScriptRoot 'compose.glpi-zalo.yaml'
$glpiZaloConfigured = (Test-Path -LiteralPath $bridgeEnvFile -PathType Leaf) -and
    (Select-String -LiteralPath $bridgeEnvFile -Pattern '^\s*GLPI_ZALO_LOGIN_URL\s*=\s*["'']?https://' -Quiet)
$composeArgs = @('compose', '-p', 'a6a-zalo-local-demo')
if ($glpiZaloConfigured) {
    $composeArgs += @('--env-file', $bridgeEnvFile, '--env-file', $envFile, '-f', $composeFile, '-f', $glpiZaloOverlay)
} else {
    $composeArgs += @('--env-file', $envFile, '-f', $composeFile)
}

if ($GlpiZaloOnly -and !$glpiZaloConfigured) {
    throw 'Set the HTTPS GLPI_ZALO_LOGIN_URL in the bridge env.docker before enabling GLPI Zalo login.'
}

if (!(Test-Path -LiteralPath $envFile)) {
    $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
    try {
        $settings = @('DEMO_AUTHENTIK_PORT=19000', 'DEMO_DISCOURSE_PORT=18090', 'DEMO_GLPI_PORT=18081')
        foreach ($name in @('AUTHENTIK_SECRET_KEY', 'AUTHENTIK_DB_PASSWORD', 'AUTHENTIK_ADMIN_PASSWORD',
            'DISCOURSE_DB_PASSWORD', 'DISCOURSE_ADMIN_PASSWORD', 'GLPI_DB_PASSWORD',
            'GLPI_DB_ROOT_PASSWORD', 'GLPI_ADMIN_PASSWORD')) {
            $bytes = New-Object byte[] 36
            $rng.GetBytes($bytes)
            $password = [Convert]::ToBase64String($bytes).Replace('+', '-').Replace('/', '_') + '!aA7'
            $settings += "$name=$password"
        }
        [IO.File]::WriteAllLines($envFile, [string[]] $settings)
        Write-Host 'Created env.docker with new local credentials.'
    } finally {
        $rng.Dispose()
    }
}

& docker @composeArgs config --quiet
if ($LASTEXITCODE -ne 0) { throw 'Docker Compose configuration is invalid.' }

if ($GlpiZaloOnly) {
    & docker @composeArgs up -d --no-deps --wait --wait-timeout 180 glpi
    if ($LASTEXITCODE -ne 0) { throw 'GLPI Zalo login did not start. Check the Docker error above.' }
    Write-Host 'GLPI is serving /a6a-zalo.php.'
    return
}

& docker @composeArgs up -d --wait --wait-timeout 600
if ($LASTEXITCODE -ne 0) { throw 'The demo did not start. Run docker compose --env-file env.docker ps and logs from the demo directory.' }

$discourseInit = @'
email = "admin@a6a-demo.test"
admin = User.find_by_email(email)
if admin.nil?
  admin = User.create!(
    email: email,
    username: UserNameSuggester.suggest(email),
    name: "A6A Demo Admin",
    password: ENV.fetch("DEMO_DISCOURSE_ADMIN_PASSWORD"),
    active: true,
    approved: true
  )
end
admin.grant_admin! unless admin.admin?
admin.email_tokens.update_all(confirmed: true)
admin.activate unless admin.active?
SiteSetting.wizard_enabled = false
puts "Discourse demo administrator: #{admin.username} (#{email})"
'@

$discourseInit | & docker @composeArgs exec -T --user discourse --workdir /var/www/discourse discourse bundle exec rails runner -
if ($LASTEXITCODE -ne 0) { throw 'Discourse administrator setup failed. Inspect the discourse service logs.' }

$glpiInit = @'
set -eu
marker=/var/glpi/config/.a6a-demo-admin-initialized
if [ ! -f "$marker" ]; then
    php /var/www/glpi/bin/console user:reset_password --no-interaction --password="$DEMO_GLPI_ADMIN_PASSWORD" glpi
    touch "$marker"
fi
'@

# Normalize the final CRLF added by the Windows PowerShell pipeline.
$glpiInit | & docker @composeArgs exec -T --user www-data glpi sh -ec "tr -d '\015' | sh -s"
if ($LASTEXITCODE -ne 0) { throw 'GLPI administrator password setup failed. Inspect the glpi service logs.' }

& docker @composeArgs ps
Write-Host "Use the corresponding admin passwords in $envFile."
