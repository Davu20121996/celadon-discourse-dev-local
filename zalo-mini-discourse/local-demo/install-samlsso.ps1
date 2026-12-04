$ErrorActionPreference = 'Stop'

$composeArguments = @(
    'compose', '--project-name', 'a6a-zalo-local-demo'
    '--env-file', (Join-Path $PSScriptRoot 'env.docker')
    '--file', (Join-Path $PSScriptRoot 'compose.yaml')
)
$container = docker @composeArguments ps -q glpi
if ($LASTEXITCODE -ne 0 -or -not $container) {
    throw 'Docker không truy cập được container GLPI đang chạy.'
}

$glpiRoot = '/var/www/glpi'
$version = docker exec $container php "$glpiRoot/bin/console" --version
if ($LASTEXITCODE -ne 0 -or ($version -join ' ') -notmatch '\b(11|12)\.\d+\.\d+\b') {
    throw 'Cần GLPI 11 hoặc 12 để cài bản samlSSO này.'
}

$marketplace = '/var/glpi/marketplace'
$plugin = "$marketplace/samlsso"
& docker exec $container test -d $marketplace
if ($LASTEXITCODE -ne 0) {
    throw 'Không tìm thấy thư mục marketplace trong volume GLPI của local-demo.'
}
& docker exec $container test -e $plugin
$pluginExists = $LASTEXITCODE
if ($pluginExists -eq 0) {
    Write-Output 'Local-demo đã có thư mục samlsso. Kiểm tra trạng thái trong GLPI > Setup > Plugins.'
    return
}
if ($pluginExists -ne 1) {
    throw 'Không kiểm tra được thư mục samlsso trong container local-demo.'
}

$release = 'https://github.com/DonutsNL/samlsso/releases/download/v1.4.0/samlsso.zip'
$expectedHash = 'ebed3929773c877c22644bdac367fbe9caba2ce6eba1a5f21c449c0dc416ea15'
$stagingId = [guid]::NewGuid().ToString('N')
$tempRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$work = Join-Path $tempRoot "glpi-samlsso-$stagingId"
$staging = "$marketplace/.samlsso-$stagingId"
New-Item -ItemType Directory -Path $work | Out-Null

try {
    $archive = Join-Path $work 'samlsso.zip'
    Invoke-WebRequest -UseBasicParsing -Uri $release -OutFile $archive -TimeoutSec 60
    if ((Get-FileHash -LiteralPath $archive -Algorithm SHA256).Hash -ne $expectedHash) {
        throw 'Mã SHA-256 của bản tải xuống không khớp.'
    }

    $extracted = Join-Path $work 'extracted'
    Expand-Archive -LiteralPath $archive -DestinationPath $extracted
    $source = Join-Path $extracted 'samlsso'
    if (Test-Path -LiteralPath (Join-Path $extracted 'setup.php') -PathType Leaf) {
        $source = $extracted
    }
    if (!(Test-Path -LiteralPath (Join-Path $source 'setup.php') -PathType Leaf) -or
        !(Test-Path -LiteralPath (Join-Path $source 'vendor/autoload.php') -PathType Leaf)) {
        throw 'Gói tải xuống không có đủ tệp của plugin.'
    }

    docker cp $source "${container}:$staging"
    if ($LASTEXITCODE -ne 0) {
        throw 'Không chép được plugin vào container GLPI.'
    }

    & docker exec $container test -r "$staging/setup.php"
    if ($LASTEXITCODE -ne 0) { throw 'Container không đọc được gói samlSSO.' }

    & docker exec $container mv -T -n $staging $plugin
    if ($LASTEXITCODE -ne 0) { throw 'Không đưa được samlSSO vào thư mục marketplace.' }

    & docker exec $container test ! -e $staging
    if ($LASTEXITCODE -ne 0) { throw 'Thư mục samlSSO đã được tạo bởi một tiến trình khác.' }

    & docker exec --user www-data $container php "$glpiRoot/bin/console" plugin:install --no-interaction --username=glpi samlsso
    if ($LASTEXITCODE -ne 0) { throw 'GLPI chưa cài được samlSSO. Kiểm tra trong Setup > Plugins.' }

    & docker exec --user www-data $container php "$glpiRoot/bin/console" plugin:activate --no-interaction samlsso
    if ($LASTEXITCODE -ne 0) { throw 'GLPI đã cài samlSSO nhưng chưa bật. Kiểm tra trong Setup > Plugins.' }

    Write-Output 'Đã cài và bật samlSSO trong GLPI local-demo.'
} finally {
    $resolvedWork = (Resolve-Path -LiteralPath $work).Path
    if ((Split-Path -Parent $resolvedWork) -eq $tempRoot.TrimEnd([IO.Path]::DirectorySeparatorChar) -and
        (Split-Path -Leaf $resolvedWork) -eq "glpi-samlsso-$stagingId") {
        Remove-Item -LiteralPath $resolvedWork -Recurse -Force
    }
}
