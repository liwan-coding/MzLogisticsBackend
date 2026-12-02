param(
    [string]$BindAddress = '0.0.0.0',
    [int]$Port = 8000
)

$backend = Split-Path -Parent $PSScriptRoot
$public = Join-Path $backend 'public'
$router = Join-Path $backend 'vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php'

Push-Location -LiteralPath $public
try {
    # Apply the limits to the PHP HTTP process. Artisan serve starts a separate PHP process.
    php -d upload_max_filesize=64M -d post_max_size=72M -d display_errors=Off -d display_startup_errors=Off -d log_errors=On -S "${BindAddress}:$Port" $router
} finally {
    Pop-Location
}
